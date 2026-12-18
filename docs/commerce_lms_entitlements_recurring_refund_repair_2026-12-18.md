# Recurring guarantee refund repair — 2026-12-18

Follow-up: staging then reached the capture-refund endpoint and received HTTP
415 due to missing JSON encoding. See the
[JSON repair and recovery handoff](commerce_lms_entitlements_refund_json_recovery_2026-12-18.md)
before attempting to recover an existing pending refund. Do not clear its flags.

## Evidence and cause

The first guarantee attempt for recurring entitlement 24 stopped with
`The purchase is not available for this cancellation or refund.` The supplied
diagnostic showed status `active`, a saved subscription ID,
`initial_capture_id: null`, and `guarantee_requested: null`. This check ran
before intent was recorded and before any cancellation/refund request. This
failure needs no manual payment-ID edit or flag reset.

Reconciliation incorrectly expected
`billing_info.last_payment.transaction_id`. PayPal's subscription schema defines
last-payment amount and time; payment IDs come from the transaction-history
endpoint. Subscription payments can also require a different refund resource
from normal Checkout captures.

## Repair

- Recurring guarantees fetch and validate the exact subscription through the
  original order gateway. The existing identity, offer, plan, and environment
  checks apply before payment-history lookup.
- Read transaction history from the authoritative subscription creation time
  through the current time. Resolve the earliest paid transaction independently
  of response order; failed/declined attempts do not become refund targets.
- Refuse incomplete/multi-page history, invalid totals, ambiguous payment times,
  unverifiable IDs/amounts, zero/negative payments, and an original payment that
  is pending or already fully/partially refunded. Never substitute a later
  renewal. A previously recorded payment ID must agree with the first payment.
- Read the selected capture resource. Only a 404 permits probing the legacy
  sale resource. Require an exact ID, completed state, currency, and gross
  amount match before selecting the refund API. Never try another refund API
  because a financial POST failed.
- Perform these GET requests outside a database transaction while retaining
  the shared financial lock. Then reacquire the entitlement row lock and
  recheck ownership, eligibility, state, and purchase references. Commit the
  verified payment ID and intent before access revocation or financial POSTs.
- Refund verified captures through Payments v2. Refund verified legacy sales
  through the sale-refund API with an empty JSON object and a stable,
  sale-specific request ID. Only lowercase `state: completed` completes a
  legacy refund. An already authoritatively cancelled/expired subscription
  receives no additional cancellation request during its guarantee.

The historical `initial_capture_id` column retains its name and stores the
verified original payment ID for recurring guarantees. No schema update or
bulk backfill is needed. Resource type is verified through PayPal's detail
endpoints, never inferred from the ID's appearance. Lifetime purchases retain
their original Commerce capture and existing v2 refund path/idempotency key.
The 40-calendar-day policy and original-payment-only refund scope are unchanged.

Eligible cancelled recurring purchases can display **Request guarantee refund**
even with a missing stored ID: preflight can now resolve it safely. Explicit
guarantee consent is still required. Multi-page histories require staff review;
this repair refuses them instead of guessing the first payment.

## Verification

The combined local suite passed **133 tests / 481 assertions** on the isolated
Drupal 10.6.23 SQLite runtime. It includes realistic history/resource payloads,
missing-ID capture and legacy-sale workflows, incomplete/refunded history,
amount/currency mismatches, ownership changes during preflight, duplicate
submissions, and loss of the legacy refund response after intent was committed.
Only a capture-detail 404 permits a legacy probe; authentication/provider errors
do not. No financial POST occurs on failed preflight. Existing cancellation,
lifetime, VIP, cache, invitation, and webhook regressions also passed.

Changed PHP files passed lint, root Composer validation passed, and
`git diff --check` passed. PHPCS is unavailable. HTTP responses are mocked;
actual sandbox refund and MariaDB concurrency validation remain pending.

## Deployment and staging continuation

Deploy the patch, then run `drush cr`. No database update or configuration
import is needed. Run the combined PHPUnit selection from
`commerce_lms_entitlements_production_setup.md` on dev using the dedicated test
database. Reopen entitlement 24's confirmation as its purchaser; if it remains
eligible and has no cancellation/guarantee reservation, select the guarantee and
submit once. Do not manually populate its payment ID or clear intent flags.

Expected: one refund, `guarantee_refunded` and a refund ID locally, a verified
original payment ID stored, inactive remote subscription, and immediate removal
of entitlement-owned access. Then test the second pre-opened submission: it
must not issue another financial request. Verify the exact payment in PayPal
Activity and learner access separately. Use a separate eligible sandbox
lifetime purchase for the lifetime guarantee test.

If preflight fails, no new intent or access removal should occur. If failure
follows the committed reservation, preserve the flags and inspect PayPal
activity before recovery. Never clear `guarantee_requested` or choose a later
payment to force a retry. A completed remote refund must be recorded rather
than resent. Idempotency retention is finite, including 30 days for the legacy
sale endpoint; it does not authorize indefinite automatic retries.

Rollback restores prior code and rebuilds caches. Preserve payment IDs,
reservations, and refund evidence: rollback does not undo a real PayPal action.
Older code cannot safely handle verified legacy-sale refunds and again rejects
recurring guarantees whose payment IDs were not already recorded.

## API evidence

- [Subscription transaction history](https://developer.paypal.com/api/subscriptions/v1/subscriptions-transactions)
  supplies transaction IDs, times, status, and gross amounts.
- [Subscription schema](https://developer.paypal.com/api/subscriptions/v1/schema.json)
  defines last-payment amount/time without a transaction ID.
- [Capture refunds](https://developer.paypal.com/api/payments/v2/captures-refund)
  remain the path for verified v2 captures.
- [Legacy sale refunds](https://developer.paypal.com/api/deprecated/payments/v1/sale-refund)
  document the full-refund body, completion state, and request-ID retention.

PayPal's sandbox MCP returned HTTP 404, so official API pages/schemas supplied
the fallback evidence. Drupal MCP confirmed locking reads; the upstream
subscription-module search supplied no refund implementation to reuse. Core
and contrib code remain unchanged.
