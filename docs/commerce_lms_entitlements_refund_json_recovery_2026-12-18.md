# Capture refund JSON repair and recovery — 2026-12-18

## Evidence and repair

Entitlement 24 reached the capture-refund endpoint, which rejected the request
with HTTP 415 Unsupported Media Type. The site owner confirmed
`guarantee_refund_pending` and no remaining access. Intent must remain recorded
while this request is recovered.

The adapter had supplied authorization/idempotency headers without a JSON
content type or body. It now sends `Content-Type: application/json`,
`Accept: application/json`, and the empty JSON object required for a full refund.
Its deterministic request ID remains unchanged. A serialized-request assertion
reproduced the missing content type before the repair.

Sources: [capture refund reference](https://developer.paypal.com/api/payments/v2/captures-refund)
and [request/idempotency guidance](https://developer.paypal.com/api/rest/requests/).
The sandbox MCP returned HTTP 404, so the official references supplied the
fallback evidence. Drupal MCP confirmed database locking reads.

## Reviewed operator recovery

Normal submissions still refuse reserved refunds. Trusted operator code can now
call `CancellationManager::retryPendingRecurringRefund()` after investigating
the original failure. No public recovery route or automatic resend is added.

The caller supplies the exact entitlement, purchaser, original payment ID, and
resource type from the failed financial request. Recovery defaults to sandbox
and checks the original gateway mode; a separately reviewed live recovery
requires an explicit fifth argument `live`.

The method holds the financial lock, checks the pending reservation and request
age, verifies remote subscription cancellation and the original payment's
completed state/amount, and rechecks ownership/purchase references after GET
preflight. It rejects another payment/type, completed local refunds, already
refunded payment evidence, or changed ownership. It retries owned-access
revocation, then the same refund target/key using corrected JSON. It never
cancels the subscription again or clears existing intent.

A conservative replay limit of less than 30 days from the original guarantee
reservation applies to both resource types. Older or uncertain payments require
manual PayPal review. Success stores the refund ID and `guarantee_refunded`;
errors preserve the reservation.

## Deployment and the reported sandbox request

Deploy and run `drush cr`. No database update or configuration import is needed.
After reviewing the reported 415 failure, run this on **staging** to issue the
intended sandbox refund for entitlement 24's exact recorded capture:

```bash
drush php:eval '
$e = \Drupal::service("commerce_lms_entitlements.manager")->load(24);
if (!$e || $e["paypal_subscription_id"] !== "I-HCWNM2VVY8A5") {
  throw new \RuntimeException("The expected test subscription was not found.");
}
\Drupal::service("commerce_lms_entitlements.cancellation_manager")
  ->retryPendingRecurringRefund(24, (int) $e["purchaser_uid"], "3JP342760E888931W", "capture");
echo "Refund completed." . PHP_EOL;
'
```

The service checks sandbox mode before any PayPal request. If a guard fails,
stop and inspect its message; do not reset flags or substitute IDs/types. An
already-completed remote refund needs reviewed local reconciliation, not
another refund.

After success, confirm `guarantee_refunded`, a saved refund ID, one refund on
that exact sandbox payment, an inactive subscription, and no entitlement-owned
access. Further form/recovery submissions must not send another refund. Then
continue the separate eligible lifetime guarantee test.

Rollback restores the previous code and rebuilds caches; it cannot undo a
remote refund. Preserve payment IDs, intent, and refund evidence. Older capture
requests again lack valid JSON and have no reviewed recovery entry point.

## Local validation

The combined selection passed **149 tests / 528 assertions** on isolated
Drupal 10.6.23 with SQLite. Coverage includes serialized JSON headers/body,
HTTP 415 followed by guarded recovery with the original request ID, no second
cancellation, owner/target/environment checks, the replay window, already
refunded evidence, and all prior item 8/9 suites. PHP lint, root Composer
validation, and whitespace checks passed. PHPCS is unavailable. PayPal responses
are mocked; the separate reported staging result is recorded below.

## Reported staging result

The site owner ran the guarded recovery and received `Refund completed.` They
then confirmed a visible PayPal refund against a payment on the expected date,
local status `guarantee_refunded` for entitlement 24, removal of the learner's
course access, and rejection of another cancellation submission. The recurring
refund recovery and sequential repeat-rejection checks therefore pass the
reported staging checks.

The successful refund used operator recovery after the HTTP 415 failure. A
fresh recurring browser submission after the final encoding repair has not
been separately reported. The lifetime guarantee case, overlapping MariaDB
requests, and the outstanding item 8/9 checks remain separate validation tasks.
