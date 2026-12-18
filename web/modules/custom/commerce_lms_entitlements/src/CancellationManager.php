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
        || ($guarantee && empty($entitlement['initial_capture_id']))) {
        throw new \DomainException('The purchase is not available for this cancellation or refund.');
      }
      $cancel_remote = $recurring && $entitlement['status'] !== 'cancelled';
      if (!empty($entitlement['cancellation_requested']) && ($cancel_remote || !$guarantee)) {
        throw new \DomainException('Cancellation has already been requested. Please contact support if it is unresolved.');
      }
      $order = $this->entityTypeManager->getStorage('commerce_order')->load($entitlement['order_id']);
      $gateway_id = $order?->get('payment_gateway')->target_id;
      $gateway = $gateway_id ? $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($gateway_id) : NULL;
      if (!$gateway) {
        throw new \RuntimeException('The order payment gateway no longer exists.');
      }
      $values = [];
      if ($cancel_remote) {
        $values['cancellation_requested'] = $this->time->getCurrentTime();
      }
      if ($guarantee) {
        $values += ['guarantee_requested' => $this->time->getCurrentTime(), 'status' => 'guarantee_refund_pending', 'access_through' => NULL];
      }
      if (!$values) {
        throw new \DomainException('This subscription is already cancelled.');
      }
      $this->entitlements->update($eid, $values);
      // Commit the reservation BEFORE contacting PayPal. A process crash or
      // timeout must never erase evidence that a remote request may have run.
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
        $refund_id = $this->paypal->refundCapture($gateway, (string) $entitlement['initial_capture_id']);
        $this->entitlements->update($eid, ['status' => 'guarantee_refunded', 'refund_id' => $refund_id, 'access_through' => NULL]);
      }
    });
  }

}
