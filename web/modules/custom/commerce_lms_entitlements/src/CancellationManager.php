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
