# Commerce LMS Entitlements staging validation — 2026-12-18

## Evidence supplied by the site owner

- Module code deployed to staging and database updates run.
- Dev PHPUnit run passed: 78 tests, 331 assertions.
- Ordinary VIP learner successfully booked, cancelled, and rebooked the
  available session through `/vip-sessions`.
- Native registration edit and delete URLs returned access denied for that
  learner.
- Switching between sessions was not tested: only one session is available
  per month.
- Opening a purchaser's **Cancel subscription** confirmation failed with the
  generic unexpected-error page. No successful financial submission has been
  reported for this test round.

Subsequent staging report after the title repair: the first ordinary
cancellation changed entitlement 23 to `cancelled` and retained its displayed
paid-through date. The purchaser page still offered **Cancel subscription**;
the second submission produced the generic support error. These observations
establish the local cancelled state and repeat rejection. Remote PayPal status,
absence of a refund, and learner access through the saved boundary still need
explicit confirmation.

These checks do not establish native-create/API protection, staff exceptions,
or simultaneous MariaDB request behavior. The remaining item 8/9 checklist is
in `commerce_lms_entitlements_production_setup.md`.

## Cancellation confirmation rendering repair

Local reproduction identified a `TypeError`:

```text
CancelEntitlementForm::getQuestion(): Return value must be of type string,
Drupal\Core\StringTranslation\TranslatableMarkup returned
```

`ConfirmFormBase::buildForm()` calls `getQuestion()` for the page title. The
custom form declares a string return type under strict typing, so it must cast
the translation object explicitly. The repair adds that cast, matching the
module's other confirmation forms.

Three kernel cases now build the actual cancellation confirmation for a
recurring purchase within its guarantee, a recurring purchase outside the
guarantee, and an eligible lifetime purchase. Each verifies the title, purchase
ID, guarantee checkbox, submit action, unchanged entitlement status, and absence
of HTTP requests. All three reproduced the fatal error before the repair.

After the repair, the combined item 8/9 regression selection passed locally:
**81 tests, 349 assertions**, using the isolated Drupal 10.6.23 SQLite runtime.
PHP lint for both changed PHP files, root Composer validation, and
`git diff --check` also passed. PHPCS is unavailable locally. These local
results do not replace the pending staging financial tests.

## Deployment and next test

Deploy the repair and rebuild caches:

```bash
drush cr
```

This repair introduces no database update, configuration change, or financial
operation. Reopen the confirmation as the purchaser of a disposable sandbox
subscription. Leave the guarantee unchecked in both pre-opened tabs, submit
each, and compare the messages and PayPal/local outcome using the financial
transition checklist. Confirmation-page repair and actual cancellation remain
unverified on staging until the site owner reports the result.

Rollback consists of reverting the repair and rebuilding caches; this restores
the confirmation-page failure and does not undo any PayPal action. Preserve
item 9's existing database markers and locking protections.

## Follow-up: purchaser actions and duplicate feedback

The purchaser page now offers cancellation only for active/suspended recurring
PayPal purchases without a cancellation/refund reservation. Confirmed cancelled
purchases no longer offer another cancellation. Eligible cancelled or lifetime
purchases with a recorded refundable capture instead show **Request guarantee
refund**. The original 40-calendar-day UTC eligibility rule is shared between
the page and financial manager; its duration and eligibility conditions have
not changed. Refund-only confirmation pages require the purchaser to explicitly
select the guarantee checkbox.

An unresolved cancellation suppresses new financial actions and shows
**Cancellation awaiting verification**. A confirmed repeat ordinary
cancellation is identified separately from uncertain/provider failures; stale
form submissions show **This subscription is already cancelled. No further
cancellation was sent.** Only that confirmed repeat receives benign feedback.
Ownership checks remain ahead of this result, and uncertain operations retain
the existing support/recovery error.

Regression coverage includes purchaser actions for cancelled, expired, pending
refund/cancellation, active/suspended, lifetime, and ClickBank purchases; the
personalized output remains uncacheable. A stale-form submission test verifies
the benign message, zero HTTP calls, no refund request, and preservation of the
paid-through boundary. Confirmation coverage includes a cancelled recurring
purchase that remains eligible for the guarantee.

Deploy this follow-up and run `drush cr`; no schema/configuration update is
required. Refresh `/my-lms-subscriptions`: entitlement 23 must no longer show
**Cancel subscription**, but may show **Request guarantee refund** if eligible.
Opening that refund confirmation does not itself send a financial request.
Selecting the guarantee and confirming is a separate test that removes access.

Local validation for this follow-up: **99 tests / 395 assertions** passed in
the isolated Drupal 10.6.23 SQLite runtime, including
`EntitlementControllerCacheTest` as well as the earlier item 8/9 selection.
Changed PHP files passed lint, root Composer validation passed, and
`git diff --check` passed. PHPCS remains unavailable. Repeat the staging display
and stale-form checks after deployment; no remote PayPal result is inferred
from these local tests.

## Further staging results and recurring refund repair

The site owner confirmed that entitlement 23's saved subscription ID matches
PayPal's Billing ID, its PayPal status is Inactive, no refund occurred, and its
learner still has access. Ordinary cancellation and sequential repeat rejection
therefore passed the reported checks; simultaneous MariaDB requests remain
untested.

The first guarantee attempt for entitlement 24 failed in preflight. Its
subscription ID was present but `initial_capture_id` and `guarantee_requested`
were null, with status still `active`. The missing-payment lookup and refund
resource repair, its 133-test local result, and the staging continuation are
documented in
[the recurring refund repair handoff](commerce_lms_entitlements_recurring_refund_repair_2026-12-18.md).
An actual successful guarantee refund has not yet been reported.

The next entitlement 24 attempt resolved its payment and reached the capture
refund endpoint, which returned HTTP 415 Unsupported Media Type. The site owner
confirmed `guarantee_refund_pending` and no access. The
[JSON encoding repair and recovery handoff](commerce_lms_entitlements_refund_json_recovery_2026-12-18.md)
contains the correction and exact sandbox recovery command. Pending flags must
be preserved. At that stage, no successful guarantee refund had been reported.

The site owner subsequently completed the guarded recovery and confirmed:

- PayPal shows the refund against a payment on the expected date.
- Entitlement 24 shows `guarantee_refunded` in Drupal.
- The learner's course access is gone.
- Another cancellation submission was blocked.

Recurring refund recovery and sequential repeat rejection pass these reported
checks. The next browser case is a separate eligible sandbox lifetime purchase.
Fresh recurring submission after the final repair, simultaneous MariaDB
requests, and the other previously listed untested cases remain unreported.
