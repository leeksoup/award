<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/** Reserves cancellation/refund intent before any remote side effect. */
final class CancellationManager {

  public function __construct(private Connection $database, private EntitlementManager $entitlements, private PayPalSubscriptionOperations $paypal, private EntityTypeManagerInterface $entityTypeManager, private FinancialTransitionLock $transitions, private TimeInterface $time) {}

  /** Cancels once; uncertain outcomes require staff verification before retry. */
  public function cancel(int $eid, int $purchaser_uid, bool $guarantee): void {
    if ($this->database->inTransaction()) {
      throw new \LogicException('Financial operations require a committed reservation before contacting PayPal.');
    }
    $this->transitions->run($eid, function () use ($eid, $purchaser_uid, $guarantee): void {
      $transaction = $this->database->startTransaction();
      $entitlement = $this->eligiblePurchase($eid, $purchaser_uid, $guarantee);
      $order = $this->entityTypeManager->getStorage('commerce_order')->load($entitlement['order_id']);
      $gateway_id = $order?->get('payment_gateway')->target_id;
      $gateway = $gateway_id ? $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($gateway_id) : NULL;
      if (!$gateway) {
        throw new \RuntimeException('The order payment gateway no longer exists.');
      }
      // Remote preflight is read-only. Do not hold a database transaction
      // across those GET requests or record a guarantee before verification.
      unset($transaction);
      $recurring = $entitlement['purchase_type'] === 'recurring';
      $target = ['id' => (string) ($entitlement['initial_capture_id'] ?? ''), 'type' => 'capture'];
      $remote = NULL;
      if ($guarantee && $recurring) {
        $remote = $this->paypal->fetchSubscription($gateway, (string) $entitlement['paypal_subscription_id']);
        $this->entitlements->validateRemoteSubscription($entitlement, $remote);
        if (!in_array($remote['status'] ?? '', ['ACTIVE', 'SUSPENDED', 'CANCELLED', 'EXPIRED'], TRUE)) {
          throw new \DomainException('PayPal has not confirmed this subscription for a guarantee refund.');
        }
        $target = $this->paypal->resolveSubscriptionRefundTarget($gateway, $remote, $this->time->getCurrentTime(), $target['id']);
      }
      $transaction = $this->database->startTransaction();
      $current = $this->eligiblePurchase($eid, $purchaser_uid, $guarantee);
      foreach (['purchaser_uid', 'source', 'purchase_type', 'offer_id', 'order_id', 'paypal_subscription_id', 'paypal_plan_id', 'subscription_campaign_id', 'initial_capture_id', 'status'] as $field) {
        if ($current[$field] !== $entitlement[$field]) {
          throw new \DomainException('The purchase changed during verification. Please reload before trying again.');
        }
      }
      $entitlement = $current;
      $cancel_remote = $recurring && ($remote !== NULL
        ? !in_array($remote['status'], ['CANCELLED', 'EXPIRED'], TRUE)
        : $entitlement['status'] !== 'cancelled');
      $values = [];
      if ($cancel_remote || ($recurring && $guarantee)) {
        $values['cancellation_requested'] = $this->time->getCurrentTime();
      }
      if ($guarantee) {
        // The legacy column stores the verified original payment ID. Its API
        // resource type is resolved from PayPal, never inferred from the ID.
        $values += ['initial_capture_id' => $target['id'], 'guarantee_requested' => $this->time->getCurrentTime(), 'status' => 'guarantee_refund_pending', 'access_through' => NULL];
      }
      if (!$values) {
        throw new SubscriptionAlreadyCancelledException('This subscription is already cancelled.');
      }
      $this->entitlements->update($eid, $values);
      // Commit the reservation BEFORE any remote cancellation or refund POST.
      // A crash must not erase evidence that a financial request may have run.
      unset($transaction);
      if ($guarantee) {
        $this->entitlements->revokeImmediately($this->entitlements->load($eid));
      }
      if ($cancel_remote) {
        $remote = $this->paypal->cancel($gateway, (string) $entitlement['paypal_subscription_id']);
        if (($remote['id'] ?? '') !== $entitlement['paypal_subscription_id'] || ($remote['status'] ?? '') !== 'CANCELLED') {
          throw new \RuntimeException('PayPal cancellation still requires verification.');
        }
        $this->entitlements->applyRemoteSubscription($entitlement, $remote);
      }
      if ($guarantee) {
        $refund_id = $target['type'] === 'sale'
          ? $this->paypal->refundSale($gateway, $target['id'])
          : $this->paypal->refundCapture($gateway, $target['id']);
        $this->entitlements->update($eid, ['status' => 'guarantee_refunded', 'refund_id' => $refund_id, 'access_through' => NULL]);
      }
    });
  }

  /**
   * Retries reviewed pending recurring refunds without clearing their intent.
   *
   * For trusted operator code after investigating the original failure, not
   * normal form resubmission. The expected ID/type must come from the failed
   * financial request. Only the same verified resource/key can be retried.
   */
  public function retryPendingRecurringRefund(int $eid, int $purchaser_uid, string $payment_id, string $payment_type, string $expected_mode = 'test'): void {
    if ($this->database->inTransaction()) {
      throw new \LogicException('Refund recovery cannot run inside a caller transaction.');
    }
    if (!in_array($payment_type, ['capture', 'sale'], TRUE) || !in_array($expected_mode, ['test', 'live'], TRUE)) {
      throw new \DomainException('The original refund resource type and expected gateway mode must be supplied.');
    }
    $this->transitions->run($eid, function () use ($eid, $purchaser_uid, $payment_id, $payment_type, $expected_mode): void {
      $transaction = $this->database->startTransaction();
      $entitlement = $this->pendingRecurringGuarantee($eid, $purchaser_uid, $payment_id);
      $order = $this->entityTypeManager->getStorage('commerce_order')->load($entitlement['order_id']);
      $gateway_id = $order?->get('payment_gateway')->target_id;
      $gateway = $gateway_id ? $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($gateway_id) : NULL;
      if (!$gateway) {
        throw new \RuntimeException('The original order payment gateway no longer exists.');
      }
      if (($gateway->getPluginConfiguration()['mode'] ?? '') !== $expected_mode) {
        throw new \DomainException('The original gateway does not match the expected recovery environment.');
      }
      unset($transaction);
      $remote = $this->paypal->fetchSubscription($gateway, (string) $entitlement['paypal_subscription_id']);
      $this->entitlements->validateRemoteSubscription($entitlement, $remote);
      if (!in_array($remote['status'], ['CANCELLED', 'EXPIRED'], TRUE)) {
        throw new \DomainException('Refund recovery requires verified remote cancellation.');
      }
      $target = $this->paypal->resolveSubscriptionRefundTarget($gateway, $remote, $this->time->getCurrentTime(), $payment_id);
      if ($target['type'] !== $payment_type) {
        throw new \DomainException('The verified payment type differs from the original refund request.');
      }
      $transaction = $this->database->startTransaction();
      $current = $this->pendingRecurringGuarantee($eid, $purchaser_uid, $payment_id);
      foreach (['order_id', 'offer_id', 'paypal_subscription_id', 'paypal_plan_id', 'subscription_campaign_id', 'guarantee_requested', 'cancellation_requested'] as $field) {
        if ($current[$field] !== $entitlement[$field]) {
          throw new \DomainException('The purchase changed during recovery verification.');
        }
      }
      unset($transaction);
      $this->entitlements->revokeImmediately($current);
      // Preserve the original target/key while using the corrected JSON body.
      // No second cancellation, new payment target, or flag reset is allowed.
      $refund_id = $payment_type === 'sale'
        ? $this->paypal->refundSale($gateway, $payment_id)
        : $this->paypal->refundCapture($gateway, $payment_id);
      $this->entitlements->update($eid, ['status' => 'guarantee_refunded', 'refund_id' => $refund_id, 'access_through' => NULL]);
    });
  }

  /** Validates a reserved refund under the caller's entitlement row lock. */
  private function pendingRecurringGuarantee(int $eid, int $purchaser_uid, string $payment_id): array {
    $row = $this->database->select('commerce_lms_entitlement', 'e')->fields('e')->condition('eid', $eid)->forUpdate()->execute()->fetchAssoc();
    if (!$row || (int) $row['purchaser_uid'] !== $purchaser_uid || $row['source'] !== 'commerce_paypal'
      || $row['purchase_type'] !== 'recurring' || $row['status'] !== 'guarantee_refund_pending'
      || empty($row['guarantee_requested']) || empty($row['cancellation_requested'])
      || !empty($row['refund_id']) || empty($row['paypal_subscription_id'])
      || $payment_id === '' || $row['initial_capture_id'] !== $payment_id) {
      throw new \DomainException('The purchase does not match the pending refund selected for recovery.');
    }
    // A conservative shared window covers legacy sale request-ID retention
    // too. Older reservations need manual PayPal review rather than replay.
    $age = $this->time->getCurrentTime() - (int) $row['guarantee_requested'];
    if ($age < 0 || $age >= 30 * 86400) {
      throw new \DomainException('This refund is outside the safe request-ID replay window.');
    }
    return $row;
  }

  /** Reloads and checks ownership/eligibility under the caller's row lock. */
  private function eligiblePurchase(int $eid, int $purchaser_uid, bool $guarantee): array {
    $entitlement = $this->database->select('commerce_lms_entitlement', 'e')->fields('e')->condition('eid', $eid)->forUpdate()->execute()->fetchAssoc();
    if (!$entitlement || (int) $entitlement['purchaser_uid'] !== $purchaser_uid
      || ($entitlement['source'] ?? 'commerce_paypal') !== 'commerce_paypal') {
      throw new \DomainException('You do not own this subscription.');
    }
    if ($entitlement['purchase_type'] === 'recurring' && $entitlement['status'] === 'cancelled' && !$guarantee) {
      throw new SubscriptionAlreadyCancelledException('This subscription is already cancelled.');
    }
    if (!empty($entitlement['guarantee_requested']) || !empty($entitlement['refund_id'])
      || !in_array($entitlement['status'], ['active', 'suspended', 'cancelled'], TRUE)) {
      throw new \DomainException('This cancellation or refund has already been requested or is unavailable.');
    }
    if ($guarantee && !$this->entitlements->isGuaranteeEligible($entitlement)) {
      throw new \DomainException('This purchase is outside its guarantee period.');
    }
    $recurring = $entitlement['purchase_type'] === 'recurring';
    if ((!$recurring && (!$guarantee || $entitlement['purchase_type'] !== 'lifetime'))
      || ($recurring && empty($entitlement['paypal_subscription_id']))
      || ($guarantee && !$recurring && empty($entitlement['initial_capture_id']))) {
      throw new \DomainException('The purchase is not available for this cancellation or refund.');
    }
    if (!empty($entitlement['cancellation_requested']) && ($entitlement['status'] !== 'cancelled' || !$guarantee)) {
      throw new \DomainException('Cancellation has already been requested. Please contact support if it is unresolved.');
    }
    return $entitlement;
  }

}
