<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;

/** Coordinates PayPal revision approval without changing access prematurely. */
final class PlanChangeManager {

  public function __construct(private Connection $database, private EntityTypeManagerInterface $entityTypeManager, private TimeInterface $time, private EntitlementManager $entitlements, private PayPalSubscriptionOperations $operations, private FinancialTransitionLock $transitions) {}

  /** Starts a base/VIP revision and returns the PayPal approval URL. */
  public function request(int $eid, int $purchaser_uid): string {
    if ($this->database->inTransaction()) {
      throw new \LogicException('Financial operations require a committed reservation before contacting PayPal.');
    }
    return $this->transitions->run($eid, fn (): string => $this->requestLocked($eid, $purchaser_uid));
  }

  private function requestLocked(int $eid, int $purchaser_uid): string {
    $entitlement = $this->entitlements->load($eid);
    if (!$entitlement || (int) $entitlement['purchaser_uid'] !== $purchaser_uid) {
      throw new \DomainException('You do not own this subscription.');
    }
    if (!empty($entitlement['guarantee_requested']) || !empty($entitlement['cancellation_requested'])) {
      throw new \DomainException('Cancellation or refund recovery must be resolved before changing tiers.');
    }
    if ($entitlement['purchase_type'] !== 'recurring' || $entitlement['status'] !== 'active' || empty($entitlement['paypal_subscription_id'])) {
      throw new \DomainException('Only an active recurring subscription can change VIP tier.');
    }
    if ($this->entitlements->pendingPlanChange($eid)) {
      throw new \DomainException('This subscription already has a pending tier change.');
    }
    $offer = $this->entityTypeManager->getStorage('commerce_lms_offer')->load($entitlement['offer_id']);
    if (!$offer || !$offer->isVipEnabled()) {
      throw new \DomainException('VIP tier changes are not configured for this offer.');
    }
    [$gateway, $remote] = $this->gatewayAndRemote($entitlement);
    $this->entitlements->validateRemoteSubscription($entitlement, $remote);
    if ($remote['status'] !== 'ACTIVE') {
      throw new \DomainException('PayPal must report an active subscription before changing tiers.');
    }
    if (!empty($entitlement['subscription_campaign_id'])) {
      $trial_execution = NULL;
      foreach (($remote['billing_info']['cycle_executions'] ?? []) as $execution) {
        if (($execution['tenure_type'] ?? '') === 'TRIAL') {
          $trial_execution = $execution;
          break;
        }
      }
      if (!is_array($trial_execution) || !array_key_exists('cycles_remaining', $trial_execution)) {
        $remote_plan_id = (string) ($remote['plan_id'] ?? '');
        $standard_plan_ids = (string) $gateway->id() === $offer->getPayPalSandboxGatewayId()
          ? [$offer->getPayPalSandboxPlanId(), $offer->getPayPalSandboxVipPlanId()]
          : [$offer->getPayPalLivePlanId(), $offer->getPayPalLiveVipPlanId()];
        if (!in_array($remote_plan_id, array_filter($standard_plan_ids), TRUE)) {
          throw new \DomainException('The introductory billing period could not be verified with PayPal. Tier changes remain unavailable for safety.');
        }
      }
      elseif ((int) $trial_execution['cycles_remaining'] > 0) {
        throw new \DomainException('VIP tier changes are unavailable until the introductory billing period ends.');
      }
    }
    $to_tier = !empty($entitlement['vip_active']) ? 'base' : 'vip';
    if ((string) $gateway->id() === $offer->getPayPalSandboxGatewayId()) {
      $target_plan = $to_tier === 'vip' ? $offer->getPayPalSandboxVipPlanId() : $offer->getPayPalSandboxPlanId();
    }
    elseif ((string) $gateway->id() === $offer->getPayPalLiveGatewayId()) {
      $target_plan = $to_tier === 'vip' ? $offer->getPayPalLiveVipPlanId() : $offer->getPayPalLivePlanId();
    }
    else {
      throw new \DomainException('The subscription order gateway no longer matches this offer.');
    }
    if ($target_plan === '') {
      throw new \DomainException('The target PayPal plan is not configured.');
    }
    $source_plan = $this->operations->fetchPlan($gateway, (string) $remote['plan_id']);
    $target_details = $this->operations->fetchPlan($gateway, $target_plan);
    $product_id = (string) ($source_plan['product_id'] ?? '');
    $configured_product = (string) $gateway->id() === $offer->getPayPalSandboxGatewayId()
      ? $offer->getPayPalSandboxProductId()
      : $offer->getPayPalLiveProductId();
    if (($target_details['status'] ?? '') !== 'ACTIVE' || $product_id === ''
      || $product_id !== ($target_details['product_id'] ?? '')
      || ($configured_product !== '' && $product_id !== $configured_product)) {
      throw new \DomainException('The target plan must be active and belong to the subscription’s current PayPal product.');
    }
    $source_cycle = $this->regularCycle($source_plan);
    $target_cycle = $this->regularCycle($target_details);
    if (($source_cycle['frequency'] ?? []) !== ($target_cycle['frequency'] ?? [])) {
      throw new \DomainException('The current and target PayPal plans must use the same billing cadence.');
    }
    $effective = !empty($remote['billing_info']['next_billing_time']) ? strtotime((string) $remote['billing_info']['next_billing_time']) : FALSE;
    if (!$effective) {
      throw new \RuntimeException('PayPal did not provide the next billing time for this subscription.');
    }
    $token = bin2hex(random_bytes(32));
    $now = $this->time->getRequestTime();
    // Reconciliation locks the same row. Recheck after preflight GET requests.
    $transaction = $this->database->startTransaction();
    $current = $this->database->select('commerce_lms_entitlement', 'e')->fields('e')->condition('eid', $eid)->forUpdate()->execute()->fetchAssoc();
    if (!$current || (int) $current['purchaser_uid'] !== $purchaser_uid
      || $current['status'] !== 'active' || !empty($current['guarantee_requested'])
      || !empty($current['cancellation_requested'])
      || (int) $current['vip_active'] !== (int) $entitlement['vip_active']
      || $this->entitlements->pendingPlanChange($eid)) {
      throw new \DomainException('The subscription changed while preparing this request. Please reload.');
    }
    foreach (['offer_id', 'order_id', 'paypal_subscription_id', 'paypal_plan_id', 'purchase_type', 'subscription_campaign_id'] as $field) {
      if ($current[$field] !== $entitlement[$field]) {
        throw new \DomainException('The subscription changed while preparing this request. Please reload.');
      }
    }
    $id = $this->database->insert('commerce_lms_plan_change')->fields([
      'eid' => $eid,
      'from_tier' => !empty($entitlement['vip_active']) ? 'vip' : 'base',
      'to_tier' => $to_tier,
      'from_plan_id' => (string) ($remote['plan_id'] ?? $entitlement['paypal_plan_id']),
      'target_plan_id' => $target_plan,
      'state_hash' => hash('sha256', $token),
      'status' => 'approval_pending',
      'requested' => $now,
      'effective' => $effective,
      'changed' => $now,
    ])->execute();
    unset($transaction);
    try {
      $return = Url::fromRoute('commerce_lms_entitlements.plan_change_return', ['token' => $token], ['absolute' => TRUE])->toString();
      $cancel = Url::fromRoute('commerce_lms_entitlements.plan_change_cancel', ['token' => $token], ['absolute' => TRUE])->toString();
      return $this->operations->revise($gateway, $entitlement['paypal_subscription_id'], $target_plan, $return, $cancel, 'commerce-lms-tier-' . $id);
    }
    catch (\Throwable $e) {
      // A timeout can follow a successful remote revision. Retain the
      // unresolved reservation until authoritative recovery, blocking retries.
      $this->mark((int) $id, 'approval_pending', 'PayPal revision requires staff verification.');
      throw $e;
    }
  }

  /** Verifies a PayPal return and records approval; billing activates later. */
  public function complete(string $token, int $purchaser_uid, bool $cancelled): array {
    $change = $this->loadByToken($token);
    if (!$change) {
      throw new \DomainException('This tier-change link is invalid.');
    }
    return $this->transitions->run((int) $change['eid'], fn (): array => $this->completeLocked($token, $purchaser_uid, $cancelled));
  }

  private function completeLocked(string $token, int $purchaser_uid, bool $cancelled): array {
    $transaction = $this->database->startTransaction();
    $change = $this->loadByToken($token);
    if (!$change || $change['status'] !== 'approval_pending') {
      throw new \DomainException('This tier-change link is invalid or has already been used.');
    }
    $entitlement = $this->database->select('commerce_lms_entitlement', 'e')->fields('e')->condition('eid', (int) $change['eid'])->forUpdate()->execute()->fetchAssoc();
    // Reload after acquiring the row lock: a webhook may have resolved it.
    $change = $this->loadByToken($token, TRUE);
    if (!$change || $change['status'] !== 'approval_pending') {
      throw new \DomainException('This tier change has already been resolved.');
    }
    if (!$entitlement || (int) $entitlement['purchaser_uid'] !== $purchaser_uid) {
      throw new \DomainException('You do not own this subscription.');
    }
    if ($entitlement['status'] !== 'active' || !empty($entitlement['guarantee_requested']) || !empty($entitlement['cancellation_requested'])) {
      throw new \DomainException('This subscription can no longer change tiers.');
    }
    if ($cancelled) {
      [, $remote] = $this->gatewayAndRemote($entitlement);
      if (($remote['plan_id'] ?? '') !== $change['from_plan_id']) {
        throw new \DomainException('PayPal may already have approved this change. Please contact support before abandoning it.');
      }
      $this->entitlements->validateRemoteSubscription($entitlement, $remote);
      $this->mark((int) $change['id'], 'abandoned');
      return $change;
    }
    [, $remote] = $this->gatewayAndRemote($entitlement);
    if ((string) ($remote['id'] ?? '') !== (string) $entitlement['paypal_subscription_id'] || (string) ($remote['plan_id'] ?? '') !== (string) $change['target_plan_id']) {
      // PayPal's return can precede propagation to the subscription detail
      // endpoint. Leave the transition pending so a verified webhook or the
      // next reconciliation fetch can confirm it without losing the request.
      throw new \RuntimeException('PayPal approval is still being verified. Your existing access remains unchanged.');
    }
    $decision = $this->entitlements->validateRemoteSubscription($entitlement, $remote);
    if (!$decision['on_target'] || (int) $decision['change']['id'] !== (int) $change['id']) {
      throw new \DomainException('This PayPal tier change is no longer authorized.');
    }
    $this->mark((int) $change['id'], 'approved');
    return $change;
  }

  /** Loads the configured gateway and authoritative subscription. */
  private function gatewayAndRemote(array $entitlement): array {
    $order = $this->entityTypeManager->getStorage('commerce_order')->load($entitlement['order_id']);
    $gateway_id = $order?->get('payment_gateway')->target_id;
    $gateway = $gateway_id ? $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($gateway_id) : NULL;
    if (!$gateway) {
      throw new \RuntimeException('The subscription payment gateway no longer exists.');
    }
    return [$gateway, $this->operations->fetchSubscription($gateway, $entitlement['paypal_subscription_id'])];
  }

  private function loadByToken(string $token, bool $for_update = FALSE): ?array {
    $query = $this->database->select('commerce_lms_plan_change', 'p')->fields('p')->condition('state_hash', hash('sha256', $token));
    if ($for_update) {
      $query->forUpdate();
    }
    $row = $query->execute()->fetchAssoc();
    return $row ?: NULL;
  }

  /** Returns the only regular billing cycle or rejects an unsafe plan. */
  private function regularCycle(array $plan): array {
    $cycles = array_values(array_filter($plan['billing_cycles'] ?? [], static fn(array $cycle): bool => ($cycle['tenure_type'] ?? '') === 'REGULAR'));
    if (count($cycles) !== 1) {
      throw new \DomainException('PayPal tier plans must each contain exactly one regular billing cycle.');
    }
    return $cycles[0];
  }

  private function mark(int $id, string $status, ?string $error = NULL): void {
    $this->database->update('commerce_lms_plan_change')->fields(['status' => $status, 'error' => $error, 'changed' => $this->time->getRequestTime()])->condition('id', $id)->condition('status', 'approval_pending')->execute();
  }

}
