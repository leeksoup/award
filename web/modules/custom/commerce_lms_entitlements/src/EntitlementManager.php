<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\commerce_lms_entitlements\Entity\LmsSubscriptionCampaign;
use Drupal\commerce_lms_entitlements\Mailer\EntitlementMailerInterface;
use Drupal\commerce_price\Calculator;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Psr\Log\LoggerInterface;

/**
 * Coordinates the entitlement state machine and Group membership ownership.
 *
 * This is the module's central service. It is intentionally the only place
 * that grants or revokes LMS Class memberships. Controllers, checkout hooks,
 * event subscribers, and queue workers supply an input event; this service
 * verifies the relevant local invariants and performs the resulting state
 * transition. Keeping that policy here makes retries safe and prevents a
 * webhook handler from accidentally treating its payload as billing truth.
 *
 * See docs/ARCHITECTURE.md for the table layout and lifecycle diagrams.
 */
final class EntitlementManager {
  public function __construct(
    private Connection $database,
    private EntityTypeManagerInterface $entityTypeManager,
    private EntitlementMembershipManager $membershipManager,
    private ConfigFactoryInterface $configFactory,
    private QueueFactory $queue,
    private TimeInterface $time,
    private LoggerInterface $logger,
    private object $sdkFactory,
    private EntitlementMailerInterface $mailer,
    private UrlGeneratorInterface $urlGenerator,
    private VipRegistrantPolicy $registrantPolicy,
  ) {}

  /**
   * Resolves and validates the one offer permitted for an LMS checkout order.
   *
   * @throws \DomainException
   *   If the cart is not exactly one variation at quantity one, the variation
   *   has no unique offer, or an offer target no longer matches LMS structure.
   */
  public function offerForOrder(object $order): object {
    $items = $order->getItems();
    if (count($items) !== 1 || Calculator::compare($items[0]->getQuantity(), '1') !== 0) {
      throw new \DomainException('An LMS offer checkout must contain exactly one item at quantity one.');
    }
    $offers = $this->entityTypeManager->getStorage('commerce_lms_offer')->loadByProperties(['variation_id' => (int) $items[0]->getPurchasedEntityId()]);
    if (count($offers) !== 1) { throw new \DomainException('The purchased variation has no unique LMS offer.'); }
    $offer = reset($offers);
    $this->validateTargets($offer);
    return $offer;
  }

  /**
   * Creates one pending entitlement from order-scoped learner data.
   *
   * The unique `order_id` makes this idempotent. A retry returns the original
   * row rather than granting a second bundle or creating a second audit trail.
   */
  public function ensureEntitlement(object $order, object $offer, ?SubscriptionPlanSelection $selection = NULL): array {
    $vip_selected = $selection?->vip
      ?? ($offer->getPurchaseType() === 'recurring' && $offer->isVipEnabled() && (bool) $order->getData('commerce_lms_vip_selected'));
    $plan_id = $selection?->planId
      ?? ($offer->getPurchaseType() === 'recurring' ? ($vip_selected ? $offer->getActivePayPalVipPlanId() : $offer->getActivePayPalPlanId()) : NULL);
    $campaign_values = [
      'subscription_campaign_id' => $selection?->campaignId,
      'promotion_uuid' => $selection?->promotionUuid,
      'coupon_uuid' => $selection?->couponUuid,
    ];
    if ($existing = $this->loadByOrder((int) $order->id())) {
      // A checkout rebuild may change the bump before PayPal approval. It is
      // safe to refresh only a still-unlinked pending row; billing-linked rows
      // can change tier only through the revision workflow.
      if ($existing['status'] === 'pending' && empty($existing['paypal_subscription_id'])) {
        if (!empty($existing['checkout_token']) || !empty($existing['checkout_snapshot'])) {
          $sealed_selection = [
            'paypal_plan_id' => (string) ($existing['paypal_plan_id'] ?? ''),
            'vip_selected' => (int) ($existing['vip_selected'] ?? 0),
            'subscription_campaign_id' => (string) ($existing['subscription_campaign_id'] ?? ''),
            'promotion_uuid' => (string) ($existing['promotion_uuid'] ?? ''),
            'coupon_uuid' => (string) ($existing['coupon_uuid'] ?? ''),
          ];
          $requested_selection = [
            'paypal_plan_id' => (string) $plan_id,
            'vip_selected' => $vip_selected ? 1 : 0,
            'subscription_campaign_id' => (string) ($campaign_values['subscription_campaign_id'] ?? ''),
            'promotion_uuid' => (string) ($campaign_values['promotion_uuid'] ?? ''),
            'coupon_uuid' => (string) ($campaign_values['coupon_uuid'] ?? ''),
          ];
          if ($sealed_selection !== $requested_selection) {
            throw new \DomainException('The subscription selection changed after PayPal approval began. Start a new checkout.');
          }
          return $existing;
        }
        $this->update((int) $existing['eid'], [
          'paypal_plan_id' => $plan_id,
          'vip_selected' => $vip_selected ? 1 : 0,
        ] + $campaign_values);
        return $this->load((int) $existing['eid']);
      }
      return $existing;
    }
    $learner = $order->getData('commerce_lms_learner') ?: [];
    if (empty($learner['uid'])
      && empty($learner['invitation_id'])
      && empty($learner['email'])) {
      throw new \DomainException('A learner must be selected before payment approval.');
    }
    $now = $this->time->getRequestTime();
    $this->database->insert('commerce_lms_entitlement')->fields([
      'offer_id' => $offer->id(), 'purchase_type' => $offer->getPurchaseType(), 'purchaser_uid' => (int) $order->getCustomerId(),
      'learner_uid' => !empty($learner['uid']) ? (int) $learner['uid'] : NULL, 'invitation_id' => $learner['invitation_id'] ?? NULL,
      'order_id' => (int) $order->id(), 'status' => 'pending',
      'learner_email' => !empty($learner['email']) ? mb_strtolower(trim((string) $learner['email'])) : NULL,
      'paypal_plan_id' => $plan_id,
      'vip_selected' => $vip_selected ? 1 : 0,
      'vip_active' => 0,
      'subscription_campaign_id' => $campaign_values['subscription_campaign_id'],
      'promotion_uuid' => $campaign_values['promotion_uuid'],
      'coupon_uuid' => $campaign_values['coupon_uuid'],
      'created' => $now, 'changed' => $now,
    ])->execute();
    return $this->loadByOrder((int) $order->id());
  }

  public function load(int $eid): ?array { $row = $this->database->select('commerce_lms_entitlement', 'e')->fields('e')->condition('eid', $eid)->execute()->fetchAssoc(); return $row ?: NULL; }
  public function loadByOrder(int $order_id): ?array { $row = $this->database->select('commerce_lms_entitlement', 'e')->fields('e')->condition('order_id', $order_id)->execute()->fetchAssoc(); return $row ?: NULL; }
  public function loadByPayPalSubscription(string $id): ?array { $row = $this->database->select('commerce_lms_entitlement', 'e')->fields('e')->condition('paypal_subscription_id', $id)->execute()->fetchAssoc(); return $row ?: NULL; }
  public function loadByCheckoutToken(string $id): ?array { $row = $this->database->select('commerce_lms_entitlement', 'e')->fields('e')->condition('checkout_token', $id)->execute()->fetchAssoc(); return $row ?: NULL; }
  public function update(int $eid, array $values): void { $values['changed'] = $this->time->getRequestTime(); $this->database->update('commerce_lms_entitlement')->fields($values)->condition('eid', $eid)->execute(); }

  /** Creates a verified external lifetime entitlement without a Commerce order. */
  public function activateClickBank(string $offer_id, string $learner_email): int {
    $offer = $this->entityTypeManager->getStorage('commerce_lms_offer')->load($offer_id);
    if (!$offer || $offer->getPurchaseType() !== 'lifetime') {
      throw new \DomainException('The ClickBank offer is missing or is not lifetime.');
    }
    $this->validateTargets($offer);
    $email = mb_strtolower(trim($learner_email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
      throw new \DomainException('The ClickBank learner email is invalid.');
    }
    $now = $this->time->getRequestTime();
    $eid = (int) $this->database->insert('commerce_lms_entitlement')->fields([
      'offer_id' => $offer_id,
      'source' => 'clickbank',
      'purchase_type' => 'lifetime',
      'purchaser_uid' => 0,
      'learner_email' => $email,
      'order_id' => NULL,
      'status' => 'active',
      'activated' => $now,
      'created' => $now,
      'changed' => $now,
    ])->execute();
    return $eid;
  }

  /** Retries learner resolution and access for one ClickBank entitlement. */
  public function fulfillClickBank(int $eid): void {
    $entitlement = $this->load($eid);
    if (!$entitlement || $entitlement['source'] !== 'clickbank' || $entitlement['status'] !== 'active') {
      throw new \DomainException('ClickBank entitlement is unavailable for fulfillment.');
    }
    $this->grant($this->prepareActiveLearner($entitlement));
  }

  /** Revokes only the access owned by a reversed ClickBank purchase. */
  public function reverseClickBank(int $eid, string $status): void {
    $entitlement = $this->load($eid);
    if (!$entitlement || $entitlement['source'] !== 'clickbank' || !in_array($status, ['refunded', 'chargeback'], TRUE)) {
      throw new \DomainException('Invalid ClickBank reversal.');
    }
    if (!in_array($entitlement['status'], ['refunded', 'chargeback'], TRUE)) {
      $this->update($eid, ['status' => $status, 'access_through' => NULL]);
    }
    $this->revoke($entitlement);
  }

  /** Seals the approved cart state behind an unguessable PayPal custom ID. */
  public function sealRecurringCheckout(array $entitlement, array $snapshot): array {
    if ($entitlement['purchase_type'] !== 'recurring' || $entitlement['status'] !== 'pending' || !empty($entitlement['paypal_subscription_id'])) {
      throw new \DomainException('Only an unlinked pending subscription can be sealed for checkout.');
    }
    if (!empty($entitlement['checkout_token']) && !empty($entitlement['checkout_snapshot'])) {
      return $entitlement;
    }
    if (!empty($entitlement['checkout_token']) || !empty($entitlement['checkout_snapshot'])) {
      throw new \DomainException('The subscription checkout seal is incomplete.');
    }
    $token = 'lms-' . Crypt::randomBytesBase64(32);
    $updated = $this->database->update('commerce_lms_entitlement')
      ->fields([
        'checkout_token' => $token,
        'checkout_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        'changed' => $this->time->getRequestTime(),
      ])
      ->condition('eid', (int) $entitlement['eid'])
      ->isNull('checkout_token')
      ->isNull('checkout_snapshot')
      ->execute();
    $sealed = $this->load((int) $entitlement['eid']);
    if (!$sealed || (!$updated && (empty($sealed['checkout_token']) || empty($sealed['checkout_snapshot'])))) {
      throw new \RuntimeException('The subscription checkout could not be sealed.');
    }
    return $sealed;
  }

  /** Returns the custom ID supplied to PayPal for this pending order. */
  public function checkoutCustomIdForOrder(int $order_id): string {
    $entitlement = $this->loadByOrder($order_id);
    return (string) ($entitlement['checkout_token'] ?? '');
  }

  /**
   * Copies contributed checkout's PayPal subscription ID onto the local row.
   *
   * It also wakes verified events that arrived during the approval/order-save
   * race, preserving them instead of treating a temporary missing link as an
   * unknown subscription.
   */
  public function linkPayPalSubscriptionFromOrder(object $order): void {
    $id = $order->getData('paypal_subscription_id');
    $entitlement = $this->loadByOrder((int) $order->id());
    if (!$entitlement) {
      return;
    }

    $values = [];
    if (is_string($id) && $id !== '' && $id !== $entitlement['paypal_subscription_id']) {
      $values['paypal_subscription_id'] = $id;
    }
    $purchaser_uid = (int) $order->getCustomerId();
    if ($purchaser_uid > 0 && $purchaser_uid !== (int) $entitlement['purchaser_uid']) {
      $values['purchaser_uid'] = $purchaser_uid;
    }
    if ($values) {
      $this->update((int) $entitlement['eid'], $values);
    }
    if (!is_string($id) || $id === '') {
      return;
    }
    // A webhook can legitimately arrive between buyer approval and this order
    // update. Requeue those persisted events now that they can be associated.
    foreach ($this->database->select('commerce_lms_entitlement_event', 'e')->fields('e', ['event_id'])->condition('paypal_subscription_id', $id)->condition('status', ['queued', 'failed'], 'IN')->execute()->fetchCol() as $event_id) {
      $this->queue->get('commerce_lms_entitlements_webhook')->createItem(['event_id' => $event_id]);
    }
  }

  /**
   * Activates a lifetime offer after a completed normal Commerce payment.
   *
   * Recurring offers deliberately do not pass through this path: their
   * recurring lifecycle is driven by a current PayPal subscription response.
   */
  public function syncCompletedPayment(object $payment): void {
    if (!$payment->getOrder() || $payment->getState()->value !== 'completed') {
      return;
    }
    $order = $payment->getOrder();
    if (!$order->isPaid()) {
      return;
    }

    $this->activatePaidLifetimeOrder($order, $payment);
  }

  /**
   * Activates a fully paid lifetime order after Commerce refreshes its totals.
   *
   * Commerce's payment order updater can defer the aggregate `total_paid`
   * recalculation until after the payment entity hook has run. The subsequent
   * order save calls this method, which finds a completed payment belonging to
   * this order and applies the same activation checks.
   */
  public function syncPaidLifetimeOrder(object $order): void {
    if (!$order->isPaid()) {
      return;
    }

    try {
      $offer = $this->offerForOrder($order);
    }
    catch (\DomainException) {
      return;
    }
    if ($offer->getPurchaseType() !== 'lifetime') {
      return;
    }

    $payments = $this->entityTypeManager
      ->getStorage('commerce_payment')
      ->loadByProperties([
        'order_id' => (int) $order->id(),
        'state' => 'completed',
      ]);
    usort(
      $payments,
      static fn (object $a, object $b): int => (int) $b->id() <=> (int) $a->id(),
    );

    foreach ($payments as $payment) {
      if ($this->paymentBelongsToOrder($payment, $order)
        && (string) ($payment->getPaymentGateway()->id() ?? '') === $offer->getPaymentGatewayId()
      ) {
        $this->activatePaidLifetimeOrder($order, $payment, $offer);
        return;
      }
    }
  }

  /**
   * Performs the final, idempotent lifetime-entitlement activation.
   */
  private function activatePaidLifetimeOrder(
    object $order,
    object $payment,
    ?object $offer = NULL,
  ): void {
    if (!$order->isPaid()
      || $payment->getState()->value !== 'completed'
      || !$this->paymentBelongsToOrder($payment, $order)) {
      return;
    }

    if (!$offer) {
      try {
        $offer = $this->offerForOrder($order);
      }
      catch (\DomainException) {
        return;
      }
    }
    if ($offer->getPurchaseType() !== 'lifetime') {
      return;
    }

    $gateway_id = (string) ($payment->getPaymentGateway()->id() ?? '');
    if ($gateway_id !== $offer->getPaymentGatewayId()) {
      $this->logger->warning('Lifetime order @order completed through unexpected gateway @gateway.', [
        '@order' => $order->id(),
        '@gateway' => $gateway_id ?: 'none',
      ]);
      return;
    }

    $entitlement = $this->ensureEntitlement($order, $offer);
    if ($entitlement['status'] === 'active') {
      $this->grant($this->prepareActiveLearner($entitlement));
      return;
    }

    $this->update((int) $entitlement['eid'], [
      'payment_id' => (int) $payment->id(),
      'initial_capture_id' => $payment->getRemoteId(),
      'status' => 'active',
      'activated' => $this->time->getRequestTime(),
    ]);
    $current = $this->load((int) $entitlement['eid']);
    if ($current) {
      $this->grant($this->prepareActiveLearner($current));
    }
  }

  /**
   * Confirms that a payment's order reference matches the candidate order.
   */
  private function paymentBelongsToOrder(object $payment, object $order): bool {
    $payment_order = $payment->getOrder();
    return $payment_order && (int) $payment_order->id() === (int) $order->id();
  }

  /**
   * Stores and queues a verified event, acknowledging only known duplicates.
   *
   * A savepoint keeps uniqueness failures recoverable on PostgreSQL. Queue
   * creation shares the transaction with the event insert so a queue failure
   * cannot leave an accepted event with no work item on the database backend.
   */
  public function queueEvent(array $event, string $gateway_id): bool {
    $event_id = $event['id'] ?? NULL;
    if (!is_string($event_id) || $event_id === '' || strlen($event_id) > 128) {
      throw new \InvalidArgumentException('PayPal event is missing a valid ID.');
    }
    $subscription_id = $this->extractPayPalSubscriptionId($event);
    $event_type = (string) ($event['event_type'] ?? '');
    $payload = json_encode($event, JSON_THROW_ON_ERROR);
    $now = $this->time->getRequestTime();
    $queue = $this->queue->get('commerce_lms_entitlements_webhook');
    // Initialize storage before the transaction. Lazy table creation can
    // implicitly commit an in-flight transaction on MySQL/MariaDB.
    $queue->createQueue();
    $transaction = $this->database->startTransaction();
    try {
      $this->database->insert('commerce_lms_entitlement_event')->fields([
        'event_id' => $event_id,
        'paypal_subscription_id' => $subscription_id ?: NULL,
        'gateway_id' => $gateway_id,
        'event_type' => $event_type,
        'payload' => $payload,
        'created' => $now,
        'changed' => $now,
      ])->execute();
    }
    catch (IntegrityConstraintViolationException $exception) {
      $transaction->rollBack();
      $existing = $this->event($event_id);
      // An integrity error alone does not prove the event ID was duplicated.
      // Confirm the identity and gateway before acknowledging this delivery.
      if ($existing && (string) $existing['gateway_id'] === $gateway_id
        && (string) $existing['event_type'] === $event_type) {
        $stored_subscription_id = (string) ($existing['paypal_subscription_id'] ?? '');
        if ($stored_subscription_id !== $subscription_id) {
          // Older releases stored a sale ID instead of its subscription ID.
          $stored_payload = json_decode((string) $existing['payload'], TRUE, 512, JSON_THROW_ON_ERROR);
          $stored_subscription_id = is_array($stored_payload) ? $this->extractPayPalSubscriptionId($stored_payload) : '';
        }
        if ($stored_subscription_id === $subscription_id) {
          return FALSE;
        }
      }
      throw $exception;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    try {
      $item_id = $queue->createItem(['event_id' => $event_id]);
      if ($item_id === FALSE) {
        throw new \RuntimeException('The PayPal event could not be queued.');
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
    return TRUE;
  }

  /** Returns whether a PayPal event identifies subscription state or payment. */
  public function isSubscriptionEvent(array $event): bool {
    $event_type = (string) ($event['event_type'] ?? '');
    if (str_starts_with($event_type, 'BILLING.SUBSCRIPTION.')) {
      return TRUE;
    }
    $resource = is_array($event['resource'] ?? NULL) ? $event['resource'] : [];
    if (!empty($resource['billing_agreement_id']) || !empty($resource['subscription_id'])) {
      return TRUE;
    }
    try {
      $payload = json_decode((string) ($event['payload'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      return is_array($payload) && $this->isSubscriptionEvent($payload);
    }
    catch (\JsonException) {
      return FALSE;
    }
  }

  public function event(string $event_id): ?array { $row = $this->database->select('commerce_lms_entitlement_event', 'e')->fields('e')->condition('event_id', $event_id)->execute()->fetchAssoc(); return $row ?: NULL; }

  /**
   * Resolves and, when necessary, repairs an event's PayPal subscription ID.
   *
   * This also makes already-persisted payment events compatible with the
   * corrected extraction rules. Earlier module versions stored the payment
   * transaction's resource ID instead of its parent billing-agreement ID.
   */
  public function resolveEventSubscriptionId(array $stored_event): string {
    $subscription_id = (string) ($stored_event['paypal_subscription_id'] ?? '');
    try {
      $payload = json_decode((string) ($stored_event['payload'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      if (is_array($payload)) {
        $extracted_id = $this->extractPayPalSubscriptionId($payload);
        if ($extracted_id !== '' && $extracted_id !== $subscription_id) {
          $subscription_id = $extracted_id;
          $this->database->update('commerce_lms_entitlement_event')
            ->fields([
              'paypal_subscription_id' => $subscription_id,
              'changed' => $this->time->getRequestTime(),
            ])
            ->condition('event_id', $stored_event['event_id'])
            ->execute();
        }
      }
    }
    catch (\JsonException) {
      // The worker will report the missing ID or invalid payload when it
      // attempts to process the event. Do not hide the original failure.
    }
    return $subscription_id;
  }

  public function markEvent(string $event_id, string $status): void { $this->database->update('commerce_lms_entitlement_event')->fields(['status' => $status, 'changed' => $this->time->getRequestTime()])->condition('event_id', $event_id)->execute(); }

  /** Extracts a subscription ID from supported PayPal webhook shapes. */
  private function extractPayPalSubscriptionId(array $event): string {
    $resource = is_array($event['resource'] ?? NULL) ? $event['resource'] : [];
    $event_type = (string) ($event['event_type'] ?? '');
    // Subscription lifecycle resources use their own ID. Payment-sale
    // resources use a transaction ID as `id` and expose the parent
    // subscription as `billing_agreement_id`.
    return str_starts_with($event_type, 'BILLING.SUBSCRIPTION.')
      ? (string) ($resource['id'] ?? '')
      : (string) ($resource['billing_agreement_id'] ?? $resource['subscription_id'] ?? '');
  }

  /**
   * Applies authoritative PayPal detail to local status and Group access.
   *
   * The webhook worker and reconciliation worker both call this method only
   * after `GET /v1/billing/subscriptions/{id}`. Cancellation is special: a
   * cancelled subscription can retain access through the paid-through time.
   */
  public function applyRemoteSubscription(array $entitlement, array $remote): void {
    // Serialize local reconciliation decisions for the same entitlement.
    // The caller's copy may predate another worker or a local revocation.
    $transaction = $this->database->startTransaction();
    $entitlement = $this->database->select('commerce_lms_entitlement', 'e')
      ->fields('e')
      ->condition('eid', (int) $entitlement['eid'])
      ->forUpdate()
      ->execute()
      ->fetchAssoc();
    if (!$entitlement || !empty($entitlement['guarantee_requested'])
      || !in_array($entitlement['status'], ['pending', 'active', 'suspended', 'cancelled', 'plan_mismatch'], TRUE)) {
      return;
    }
    // A GET started before purchaser cancellation may return stale ACTIVE
    // state after cancellation completes. Never restore access from that reply.
    if (!empty($entitlement['cancellation_requested'])
      && !in_array($remote['status'] ?? '', ['CANCELLED', 'EXPIRED'], TRUE)) {
      return;
    }
    try {
      $decision = $this->validateRemoteSubscription($entitlement, $remote);
    }
    catch (\DomainException $e) {
      $this->recordSubscriptionMismatch($entitlement, $remote, $e->getMessage());
      unset($transaction);
      throw $e;
    }
    $local = ['ACTIVE' => 'active', 'SUSPENDED' => 'suspended', 'CANCELLED' => 'cancelled', 'EXPIRED' => 'expired'][$remote['status']] ?? 'pending';
    $through = !empty($remote['billing_info']['next_billing_time']) ? strtotime((string) $remote['billing_info']['next_billing_time']) ?: NULL : NULL;
    // PayPal can omit next_billing_time after cancellation. Fall back to the
    // last accepted boundary when the validated response omits it.
    if ($local === 'cancelled' && !$through) {
      $through = $entitlement['access_through'] ?: NULL;
    }
    $values = [
      'status' => $local,
      'access_through' => $through,
      'paypal_plan_id' => $decision['plan_id'],
      'vip_selected' => $decision['vip_active'] ? 1 : 0,
      'vip_active' => $decision['vip_active'] ? 1 : 0,
    ];
    if ($local === 'active' && empty($entitlement['activated'])) {
      $values['activated'] = $this->time->getRequestTime();
    }
    $capture = $remote['billing_info']['last_payment']['transaction_id'] ?? NULL;
    if ($capture && empty($entitlement['initial_capture_id'])) {
      $values['initial_capture_id'] = $capture;
    }
    // Commit the tier flags and membership removals together. A removal
    // failure leaves the revision and ledger retryable on the next fetch.
    try {
      $this->update((int) $entitlement['eid'], $values);
      $change = $decision['change'];
      if ($change && $decision['on_target']) {
        $updated = $this->database->update('commerce_lms_plan_change')
          ->fields([
            'status' => $decision['paid_change'] ? 'effective' : 'approved',
            'changed' => $this->time->getRequestTime(),
          ])
          ->condition('id', $change['id'])
          ->condition('status', ['approval_pending', 'approved'], 'IN')
          ->execute();
        if ($decision['paid_change'] && $updated !== 1) {
          throw new \RuntimeException('The tier change was resolved by another request; reconcile again.');
        }
      }
      $current = $this->load((int) $entitlement['eid']);
      if (in_array($local, ['suspended', 'expired'], TRUE) || ($local === 'cancelled' && (!$through || $through <= $this->time->getRequestTime()))) {
        $this->revoke($current);
      }
      elseif (!$decision['vip_active']) {
        // Retry even when the flags are already clear: old releases or a
        // failed removal may have left an active VIP ledger row behind.
        $this->revokeBenefit($current, 'vip');
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    unset($transaction);
    if ($local === 'active' || ($local === 'cancelled' && $through > $this->time->getRequestTime())) {
      $this->grant($this->prepareActiveLearner($current));
    }
  }

  /** Quarantines a mismatch without accepting a new paid-through date. */
  private function recordSubscriptionMismatch(array $entitlement, array $remote, string $reason): void {
    $transaction = $this->database->startTransaction();
    $entitlement = $this->database->select('commerce_lms_entitlement', 'e')->fields('e')->condition('eid', (int) $entitlement['eid'])->forUpdate()->execute()->fetchAssoc();
    if (!$entitlement || !empty($entitlement['guarantee_requested'])
      || !in_array($entitlement['status'], ['pending', 'active', 'suspended', 'cancelled', 'plan_mismatch'], TRUE)) {
      return;
    }
    $this->update((int) $entitlement['eid'], ['status' => 'plan_mismatch']);
    $this->logger->error('PayPal authorization mismatch for entitlement @eid, subscription @subscription, plan @plan: @reason', [
      '@eid' => $entitlement['eid'],
      '@subscription' => (string) ($remote['id'] ?? '(missing)'),
      '@plan' => (string) ($remote['plan_id'] ?? '(missing)'),
      '@reason' => $reason,
    ]);
    // Never extend access using a mismatched response. Retain only existing
    // memberships until the previously verified local paid-through boundary.
    if (empty($entitlement['access_through']) || (int) $entitlement['access_through'] <= $this->time->getRequestTime()) {
      $this->revoke($entitlement);
    }
  }

  /**
   * Validates the original gateway and the configured standard/campaign plans.
   *
   * Shared with the read-only audit so runtime and staff use the same policy.
   */
  public function validateRemoteSubscription(array $entitlement, array $remote): array {
    $offer = $this->entityTypeManager->getStorage('commerce_lms_offer')->load($entitlement['offer_id']);
    $order = $this->entityTypeManager->getStorage('commerce_order')->load($entitlement['order_id']);
    $gateway_id = (string) ($order?->get('payment_gateway')->target_id ?? '');
    if (!$offer || $offer->getPurchaseType() !== 'recurring' || $gateway_id === '') {
      throw new \DomainException('The recurring offer or original order gateway is missing.');
    }
    $sandbox = $gateway_id === $offer->getPayPalSandboxGatewayId();
    $live = $gateway_id === $offer->getPayPalLiveGatewayId();
    if ($sandbox === $live) {
      throw new \DomainException('The order gateway must match exactly one offer environment.');
    }
    $gateway = $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($gateway_id);
    if (!$gateway || $gateway->getPluginId() !== 'paypal_checkout_subscriptions'
      || $gateway->getPlugin()->getMode() !== ($live ? 'live' : 'test')) {
      throw new \DomainException('The subscription gateway type or environment does not match the offer.');
    }
    // Changing the active checkout environment must not invalidate historical
    // purchases in the other environment; use their original order gateway.
    $standard = [
      'base' => $live ? $offer->getPayPalLivePlanId() : $offer->getPayPalSandboxPlanId(),
      'vip' => $live ? $offer->getPayPalLiveVipPlanId() : $offer->getPayPalSandboxVipPlanId(),
    ];
    $tiers = [];
    $add_plan = static function (string $plan_id, string $tier) use (&$tiers): void {
      if ($plan_id !== '') {
        if (isset($tiers[$plan_id]) && $tiers[$plan_id] !== $tier) {
          throw new \DomainException('Base and VIP plans must have distinct identifiers.');
        }
        $tiers[$plan_id] = $tier;
      }
    };
    foreach ($standard as $tier => $plan_id) {
      $add_plan($plan_id, $tier);
    }
    if (!empty($entitlement['subscription_campaign_id'])) {
      $campaign = $this->entityTypeManager->getStorage(LmsSubscriptionCampaign::ENTITY_TYPE_ID)->load($entitlement['subscription_campaign_id']);
      if (!$campaign instanceof LmsSubscriptionCampaign || !$campaign->getOfferMapping($offer->id())) {
        throw new \DomainException('The purchased campaign mapping is missing.');
      }
      // Disabled campaigns still support existing purchases.
      foreach (['base', 'vip'] as $tier) {
        $add_plan($campaign->getPayPalPlanId($offer->id(), $live ? 'live' : 'sandbox', $tier === 'vip'), $tier);
      }
    }
    return SubscriptionAccessPolicy::evaluate(
      $entitlement,
      $remote,
      $tiers,
      $standard,
      $this->pendingPlanChange((int) $entitlement['eid']),
      $this->time->getRequestTime(),
    );
  }

  /**
   * Reconciles expiry and nonterminal recurring records during cron.
   *
   * Remote failures are isolated and logged by entitlement so that one bad
   * gateway response cannot prevent unrelated expiry revocations.
   */
  public function reconcile(): void {
    // A crash or local removal failure after reserving a guarantee must leave
    // access revocation retryable without automatically issuing another refund.
    $refund_ids = $this->database->select('commerce_lms_entitlement', 'e')->fields('e', ['eid'])->condition('status', ['guarantee_refund_pending', 'guarantee_refunded'], 'IN')->isNotNull('guarantee_requested')->execute()->fetchCol();
    foreach ($refund_ids as $id) {
      try {
        if ($entitlement = $this->load((int) $id)) {
          $this->revoke($entitlement);
        }
      }
      catch (\Throwable $e) {
        $this->logger->error('Guarantee access revocation failed for entitlement @eid: @message', ['@eid' => $id, '@message' => $e->getMessage()]);
      }
    }
    // Lifetime purchases also receive live bundle changes. Retry learner
    // resolution and invitations here while reconciling their current targets.
    // Recurring purchases reconcile after remote validation below.
    $lifetime_ids = $this->database
      ->select('commerce_lms_entitlement', 'e')
      ->fields('e', ['eid'])
      ->condition('status', 'active')
      ->condition('purchase_type', 'lifetime')
      ->execute()
      ->fetchCol();
    foreach ($lifetime_ids as $id) {
      try {
        if ($entitlement = $this->load((int) $id)) {
          $this->grant($this->prepareActiveLearner($entitlement));
        }
      }
      catch (\Throwable $e) {
        $this->logger->error('Lifetime bundle reconciliation failed for entitlement @eid: @message', [
          '@eid' => $id,
          '@message' => $e->getMessage(),
        ]);
      }
    }

    $expiry = $this->database->select('commerce_lms_entitlement', 'e');
    $expiry->fields('e', ['eid'])->condition($expiry->orConditionGroup()->condition('status', 'cancelled')->isNotNull('cancellation_requested'));
    $expiry->condition($expiry->orConditionGroup()->condition('access_through', $this->time->getRequestTime(), '<=')->isNull('access_through'));
    $ids = $expiry->execute()->fetchCol();
    foreach ($ids as $id) { if ($entitlement = $this->load((int) $id)) { $this->revoke($entitlement); } }
    $ids = $this->database->select('commerce_lms_entitlement', 'e')->fields('e', ['eid'])->condition('status', 'plan_mismatch')->execute()->fetchCol();
    foreach ($ids as $id) {
      try {
        $entitlement = $this->load((int) $id);
        if ($entitlement && $entitlement['status'] === 'plan_mismatch' && (empty($entitlement['access_through']) || (int) $entitlement['access_through'] <= $this->time->getRequestTime())) {
          $this->revoke($entitlement);
        }
      }
      catch (\Throwable $e) {
        $this->logger->error('Mismatch expiry revocation failed for entitlement @eid: @message', ['@eid' => $id, '@message' => $e->getMessage()]);
      }
    }
    // Reconcile current remote state too: webhook delivery is not assumed to be
    // perfect, and PayPal remains the billing authority for recurring offers.
    $ids = $this->database->select('commerce_lms_entitlement', 'e')->fields('e', ['eid'])->condition('purchase_type', 'recurring')->condition('paypal_subscription_id', NULL, 'IS NOT NULL')->condition('status', ['pending', 'active', 'suspended', 'cancelled', 'plan_mismatch'], 'IN')->execute()->fetchCol();
    foreach ($ids as $id) {
      try {
        $entitlement = $this->load((int) $id);
        $order = $entitlement ? $this->entityTypeManager->getStorage('commerce_order')->load($entitlement['order_id']) : NULL;
        $gateway_id = $order?->get('payment_gateway')->target_id;
        $gateway = $gateway_id ? $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($gateway_id) : NULL;
        if (!$entitlement) {
          continue;
        }
        if (!$gateway) {
          $this->recordSubscriptionMismatch($entitlement, [], 'The original order or payment gateway is missing.');
          continue;
        }
        $response = $this->sdkFactory->get($gateway->getPluginConfiguration())->getSubscription($entitlement['paypal_subscription_id']);
        $this->applyRemoteSubscription($entitlement, json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR));
      }
      catch (\Throwable $e) {
        $this->logger->error('Reconciliation failed for entitlement @eid: @message', ['@eid' => $id, '@message' => $e->getMessage()]);
      }
    }
  }

  /** Returns an unresolved PayPal plan revision for an entitlement. */
  public function pendingPlanChange(int $eid): ?array {
    $row = $this->database->select('commerce_lms_plan_change', 'p')
      ->fields('p')
      ->condition('eid', $eid)
      ->condition('status', ['approval_pending', 'approved'], 'IN')
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    return $row && in_array($row['status'], ['approval_pending', 'approved'], TRUE) ? $row : NULL;
  }

  /** Immediately removes only memberships that this entitlement created. */
  public function revokeImmediately(array $entitlement): void {
    $this->revoke($entitlement);
  }

  /** Returns TRUE while an entitlement is inside its 40 calendar-day guarantee. */
  public function isGuaranteeEligible(array $entitlement): bool {
    if (($entitlement['source'] ?? 'commerce_paypal') !== 'commerce_paypal' || empty($entitlement['activated'])
      || !empty($entitlement['guarantee_requested']) || !empty($entitlement['refund_id'])
      || !in_array($entitlement['status'], ['active', 'suspended', 'cancelled'], TRUE)) {
      return FALSE;
    }
    $activated = (new \DateTimeImmutable('@' . $entitlement['activated']))->setTimezone(new \DateTimeZone('UTC'));
    $now = (new \DateTimeImmutable('@' . $this->time->getRequestTime()))->setTimezone(new \DateTimeZone('UTC'));
    return $now < $activated->modify('+40 days');
  }

  /** Creates a 30-day invitation; only a hash of the token is persisted. */
  public function createInvitation(string $email): array {
    $id = \Drupal::service('uuid')->generate();
    $token = bin2hex(random_bytes(32));
    $now = $this->time->getRequestTime();
    $this->database->insert('commerce_lms_entitlement_invitation')->fields([
      'id' => $id,
      'email' => mb_strtolower(trim($email)),
      'token_hash' => hash('sha256', $token),
      'created' => $now,
      'expires' => $now + 30 * 86400,
    ])->execute();
    return ['id' => $id, 'token' => $token];
  }

  /**
   * Resolves the learner and sends a new invitation only after activation.
   *
   * The conditional entitlement update elects one concurrent activation as
   * the sender. A failed delivery removes that attempt so reconciliation can
   * safely generate a fresh one-time token and retry later.
   */
  private function prepareActiveLearner(array $entitlement): array {
    if ($entitlement['status'] !== 'active'
      || !empty($entitlement['learner_uid'])
      || !empty($entitlement['invitation_id'])) {
      return $entitlement;
    }

    $email = mb_strtolower(trim((string) ($entitlement['learner_email'] ?? '')));
    if ($email === '' && !empty($entitlement['order_id'])) {
      $order = $this->entityTypeManager
        ->getStorage('commerce_order')
        ->load((int) $entitlement['order_id']);
      $learner = $order?->getData('commerce_lms_learner') ?: [];
      $email = mb_strtolower(trim((string) ($learner['email'] ?? '')));
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      $this->logger->error('Active entitlement @eid has no valid learner email or account.', [
        '@eid' => $entitlement['eid'],
      ]);
      return $entitlement;
    }

    $accounts = $this->entityTypeManager
      ->getStorage('user')
      ->loadByProperties(['mail' => $email]);
    if ($accounts) {
      $account = reset($accounts);
      $this->update((int) $entitlement['eid'], [
        'learner_uid' => (int) $account->id(),
      ]);
      return $this->load((int) $entitlement['eid']) ?? $entitlement;
    }

    $invitation = $this->createInvitation($email);
    $claimed = $this->database
      ->update('commerce_lms_entitlement')
      ->fields([
        'invitation_id' => $invitation['id'],
        'changed' => $this->time->getRequestTime(),
      ])
      ->condition('eid', $entitlement['eid'])
      ->isNull('invitation_id')
      ->isNull('learner_uid')
      ->execute();
    if ($claimed !== 1) {
      $this->database
        ->delete('commerce_lms_entitlement_invitation')
        ->condition('id', $invitation['id'])
        ->execute();
      return $this->load((int) $entitlement['eid']) ?? $entitlement;
    }

    try {
      $url = $this->urlGenerator->generateFromRoute(
        'commerce_lms_entitlements.claim',
        ['token' => $invitation['token']],
        ['absolute' => TRUE],
      );
      if (!$this->mailer->sendInvitation($email, $url)) {
        throw new \RuntimeException('The mail backend did not accept the invitation.');
      }
    }
    catch (\Throwable $e) {
      $this->database
        ->update('commerce_lms_entitlement')
        ->fields([
          'invitation_id' => NULL,
          'changed' => $this->time->getRequestTime(),
        ])
        ->condition('eid', $entitlement['eid'])
        ->condition('invitation_id', $invitation['id'])
        ->execute();
      $this->database
        ->delete('commerce_lms_entitlement_invitation')
        ->condition('id', $invitation['id'])
        ->execute();
      $this->logger->error('Invitation delivery failed for active entitlement @eid: @message', [
        '@eid' => $entitlement['eid'],
        '@message' => $e->getMessage(),
      ]);
    }

    return $this->load((int) $entitlement['eid']) ?? $entitlement;
  }
  /**
   * Loads an unclaimed, unexpired invitation by a presented plaintext token.
   *
   * The token is hashed before comparison; callers never receive the stored
   * hash and cannot use this method to enumerate valid invitation IDs.
   */
  public function invitation(string $token): ?array {
    $invite = $this->database->select('commerce_lms_entitlement_invitation', 'i')->fields('i')->condition('token_hash', hash('sha256', $token))->condition('expires', $this->time->getRequestTime(), '>')->isNull('claimed_uid')->execute()->fetchAssoc();
    return $invite ?: NULL;
  }
  /**
   * Binds all invitation-backed entitlements to the invited-email account.
   *
   * The email comparison prevents a forwarded claim link from assigning course
   * access to a different Drupal account. Already-active rows are granted as
   * soon as they acquire their learner UID.
   */
  public function claimInvitation(string $token, int $uid, string $email): bool {
    $invite = $this->invitation($token);
    if ($invite && mb_strtolower($email) !== $invite['email']) {
      return FALSE;
    }
    if (!$invite) {
      return FALSE;
    }

    // Keep the invitation claim and its access grants atomic. If Group rejects
    // a membership operation, the learner can retry the same claim instead of
    // being left with a claimed invitation and incomplete access.
    $transaction = $this->database->startTransaction();
    try {
      $claimed = $this->database->update('commerce_lms_entitlement_invitation')
        ->fields(['claimed_uid' => $uid])
        ->condition('id', $invite['id'])
        ->condition('token_hash', hash('sha256', $token))
        ->condition('expires', $this->time->getRequestTime(), '>')
        ->isNull('claimed_uid')
        ->execute();
      if ($claimed !== 1) {
        $transaction->rollBack();
        return FALSE;
      }
      $entitlement_ids = $this->database
        ->select('commerce_lms_entitlement', 'e')
        ->fields('e', ['eid'])
        ->condition('invitation_id', $invite['id'])
        ->execute()
        ->fetchCol();
      foreach ($entitlement_ids as $eid) {
        $entitlement = $this->load((int) $eid);
        $values = ['learner_uid' => $uid];
        $order = $entitlement && !empty($entitlement['order_id'])
          ? $this->entityTypeManager->getStorage('commerce_order')->load($entitlement['order_id'])
          : NULL;
        $order_email = $order ? mb_strtolower((string) $order->getEmail()) : '';
        if ($entitlement && (int) $entitlement['purchaser_uid'] === 0 && $order_email === $invite['email']) {
          // A self-purchaser can create the account through the invitation
          // after checking out anonymously. In that case the verified invite
          // email is also sufficient to establish purchaser ownership.
          $values['purchaser_uid'] = $uid;
          if ((int) $order->getCustomerId() === 0) {
            $order->setCustomerId($uid);
            $order->save();
          }
        }
        $this->update((int) $eid, $values);
        $entitlement = $this->load((int) $eid);
        if ($entitlement['status'] === 'active') {
          $this->grant($entitlement);
        }
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    return TRUE;
  }

  /**
   * Returns whether this invitation is backed by an active entitlement.
   *
   * Invitation claim and PayPal activation are independent asynchronous
   * events. Callers use this check to avoid promising access while the linked
   * subscription is still pending.
   */
  public function invitationHasActiveAccess(string $invitation_id): bool {
    return (bool) $this->database
      ->select('commerce_lms_entitlement', 'e')
      ->condition('invitation_id', $invitation_id)
      ->condition('status', 'active')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Ensures each configured Class is an actual child of its configured Course.
   *
   * This permits a Course with many Classes while keeping the offer's class
   * selection explicit and administrator controlled.
   */
  private function validateTargets(object $offer): void {
    foreach ($offer->getCourseClassMap() as $target) {
      $course = $this->entityTypeManager->getStorage('group')->load((int) $target['course_id']); $class = $this->entityTypeManager->getStorage('group')->load((int) $target['class_id']);
      if (!$course || $course->bundle() !== 'lms_course' || !$class || $class->bundle() !== 'lms_class') { throw new \DomainException(sprintf('Offer %s has an invalid Course/Class target %d:%d.', $offer->id(), $target['course_id'], $target['class_id'])); }
      foreach ($course->getRelationships('lms_classes') as $relationship) { if ($relationship->getEntity()->id() === $class->id()) { continue 2; } }
      throw new \DomainException(sprintf('Class %d is not a child of Course %d for offer %s.', $class->id(), $course->id(), $offer->id()));
    }
  }
  /**
   * Reconciles the live bundle and records membership ownership.
   *
   * A new ledger row does not claim an existing Group membership. A repeated
   * grant preserves the ownership decision already recorded in its ledger row.
   */
  private function grant(array $entitlement): void {
    $transaction = $this->database->startTransaction();
    try {
      // Re-check eligibility under the same lock as membership reconciliation.
      // A cancellation or refund may have changed the caller's earlier copy.
      $entitlement = $this->database->select('commerce_lms_entitlement', 'e')
        ->fields('e')
        ->condition('eid', (int) $entitlement['eid'])
        ->forUpdate()
        ->execute()
        ->fetchAssoc();
      if (!$entitlement || !empty($entitlement['guarantee_requested']) || empty($entitlement['learner_uid'])) {
        return;
      }
      if (!empty($entitlement['cancellation_requested']) && (int) $entitlement['access_through'] <= $this->time->getRequestTime()) {
        return;
      }
      $paid_through = $entitlement['status'] === 'cancelled'
        && (int) $entitlement['access_through'] > $this->time->getRequestTime();
      if ($entitlement['status'] !== 'active' && !$paid_through) {
        return;
      }
      $offer = $this->entityTypeManager->getStorage('commerce_lms_offer')->load($entitlement['offer_id']);
      if (!$offer) {
        throw new \RuntimeException('Missing offer ' . $entitlement['offer_id']);
      }
      $this->validateTargets($offer);
      $account = $this->entityTypeManager->getStorage('user')->load($entitlement['learner_uid']);
      if (!$account) {
        throw new \RuntimeException('Missing learner account ' . $entitlement['learner_uid']);
      }
      // Resolve and validate the entire desired set before changing membership.
      $benefits = [
        'base' => $offer->getCourseClassMap(),
        'vip' => !empty($entitlement['vip_active']) ? [$this->vipTarget()] : [],
      ];
      $this->membershipManager->reconcileTargets($entitlement, $account, $benefits);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
  }

  /** Resolves the single configured VIP LMS hub target. */
  private function vipTarget(): array {
    $config = $this->configFactory->get('commerce_lms_entitlements.vip');
    $target = ['course_id' => (int) $config->get('hub_course_id'), 'class_id' => (int) $config->get('hub_class_id')];
    $stub = new class($target) {
      public function __construct(private array $target) {}
      public function id(): string { return 'vip'; }
      public function getCourseClassMap(): array { return [$this->target]; }
    };
    $this->validateTargets($stub);
    return $target;
  }
  /**
   * Removes access supported solely by this entitlement, never manual access.
   *
   * Membership rows are deactivated before checking other rows. That order is
   * what makes repeated revocation safe and lets another active entitlement
   * retain the shared Class membership.
   */
  private function revoke(array $entitlement): void {
    $this->revokeBenefit($entitlement);
  }

  /** Revokes all benefits, or only the selected benefit, idempotently. */
  private function revokeBenefit(array $entitlement, ?string $benefit = NULL): void {
    $this->membershipManager->revokeBenefit($entitlement, $benefit);
    $other_vip = !empty($entitlement['learner_uid']) && (bool) $this->database->select('commerce_lms_entitlement', 'e')
      ->condition('learner_uid', $entitlement['learner_uid'])
      ->condition('eid', $entitlement['eid'], '<>')
      ->condition('status', 'active')
      ->condition('vip_active', 1)
      ->countQuery()->execute()->fetchField();
    if (($benefit === NULL || $benefit === 'vip') && !empty($entitlement['learner_uid']) && !$other_vip) {
      $bookings = $this->database->select('commerce_lms_vip_booking', 'b')->fields('b')->condition('uid', $entitlement['learner_uid'])->execute()->fetchAll();
      foreach ($bookings as $booking) {
        $registrant = $this->entityTypeManager->getStorage('registrant')->load((int) $booking->registrant_id);
        if ($registrant) {
          $this->registrantPolicy->deleteManaged($registrant);
        }
      }
      $this->database->delete('commerce_lms_vip_booking')->condition('uid', $entitlement['learner_uid'])->execute();
    }
  }
}
