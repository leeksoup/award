# Commerce LMS Entitlements production setup

This checklist covers the Drupal-side work required after deploying the
Commerce LMS Entitlements code and importing the site's exported
configuration. It distinguishes configuration transferred by `cex`/`cim`
from content entities and external PayPal resources that must be verified or
created separately.

## What configuration import does and does not transfer

| Item | Moved by `cex`/`cim`? | Production action |
|---|---:|---|
| Checkout flows and panes | Yes | Verify the imported configuration. |
| LMS offers | Yes | Verify that referenced variations and Groups exist. |
| Subscription campaigns | Yes | Run the entitlement audit. |
| Role permissions | Yes | Verify that authenticated users can book VIP sessions. |
| Commerce products and variations | No | Verify or create them. |
| Commerce promotions and coupons | No | Recreate them. |
| LMS Course and Class Groups | No | Verify the existing entity IDs. |
| Recurring Events series and instances | No | Create or verify them. |
| PayPal products and plans | External | Verify their Drupal mappings. |
| PayPal live webhook | External | Verify its URL and webhook ID. |
| Existing orders and entitlements | No | Do not copy them from staging. |

## 1. Import configuration

On production, run:

```bash
drush updb -y
drush cim -y
drush cr
drush updatedb:status
```

Keep the Commerce promotions disabled or absent while completing the rest of
the setup.

## 2. Verify Commerce products and variations

LMS offers reference Commerce product variation IDs. Confirm that every
referenced variation exists in production:

```bash
drush php:eval '
$variation_storage = \Drupal::entityTypeManager()
  ->getStorage("commerce_product_variation");

foreach (\Drupal::entityTypeManager()
  ->getStorage("commerce_lms_offer")
  ->loadMultiple() as $offer) {
  $variation_id = $offer->getVariationId();
  $variation = $variation_storage->load($variation_id);

  printf(
    "%s: variation %d — %s — %s\n",
    $offer->id(),
    $variation_id,
    $variation ? $variation->label() : "MISSING",
    $variation && $variation->getPrice()
      ? (string) $variation->getPrice()
      : "no price"
  );
}
'
```

The monthly and annual variations should have base prices of `$19` and `$197`,
respectively.

If a variation is missing, create or import the Commerce product and
variation first. Then edit the LMS offer so that it references the production
variation ID.

## 3. Verify Course and Class mappings

```bash
drush php:eval '
$groups = \Drupal::entityTypeManager()->getStorage("group");

foreach (\Drupal::entityTypeManager()
  ->getStorage("commerce_lms_offer")
  ->loadMultiple() as $offer) {
  foreach ($offer->getCourseClassMap() as $mapping) {
    $course = $groups->load($mapping["course_id"]);
    $class = $groups->load($mapping["class_id"]);

    printf(
      "%s: Course %d=%s; Class %d=%s\n",
      $offer->id(),
      $mapping["course_id"],
      $course ? $course->label() : "MISSING",
      $mapping["class_id"],
      $class ? $class->label() : "MISSING"
    );
  }
}
'
```

Production must contain these Groups with these IDs. Each configured Class
must also be related to its corresponding Course.

## 4. Configure the VIP hub and sessions

Create and administer Recurring Events series at:

```text
/admin/content/events/series
```

The add-series page is:

```text
/events/add
```

If an appropriate event-series type does not exist, administer its type at:

```text
/admin/structure/events/series/types/eventseries_type
```

Create at least one series with future instances. Select **Individual Event
Registration**, which is the module's label for registration on individual
event instances. Enable registration, set its capacity, and leave **Enable
Waiting List** unchecked. After saving it, record the numeric series ID from
its `/events/series/ID` URL.

An event series is the recurrence rule or template. Event instances are the
actual dated sessions generated from that rule. For example, a "Monthly VIP
session" series might generate separate October, November, and December
sessions. The VIP booking page displays and books these individual instances,
not the series itself.

After saving the series, open its **Event Instances** tab. This requirement is
satisfied when the tab contains at least one session dated in the future. The
instances can also be checked with Drush; replace `123` with the series ID:

```bash
drush php:eval '
$series_id = 123;
$storage = \Drupal::entityTypeManager()->getStorage("eventinstance");

$ids = $storage->getQuery()
  ->accessCheck(FALSE)
  ->condition("eventseries_id", $series_id)
  ->sort("date.value")
  ->execute();

printf("Instances: %d\n", count($ids));

foreach ($storage->loadMultiple($ids) as $instance) {
  $value = (string) $instance->get("date")->value;
  printf(
    "%s: %s%s\n",
    $instance->id(),
    $value,
    strtotime($value . " UTC") > time() ? " (future)" : ""
  );
}
'
```

If the **Event Instances** tab is empty, edit and resave the series with a
valid recurrence schedule and future dates, run `drush cron`, and check the
tab again.

Open:

```text
/admin/commerce/config/lms-vip
```

Verify all of the following:

- The VIP Course exists.
- The VIP Class exists and is a child of that Course.
- At least one eligible Recurring Events series exists.
- The series supports instance registration.
- Capacity is configured.
- Waitlists are disabled if that is the intended policy.
- Future event instances have been generated.
- The meeting URL is the real protected production URL.
- The booking cutoff is correct.

Event series and instances are content entities and do not arrive through a
configuration import. If IDs exported from staging do not exist in production,
create the production series and update the VIP settings with the production
IDs.

## 5. Verify the VIP permission

```bash
drush config:get user.role.authenticated permissions \
  | rg -F 'book own vip sessions'
```

Alternatively, use an explicit boolean check:

```bash
drush php:eval '
$role = \Drupal\user\Entity\Role::load("authenticated");
print "book own vip sessions: "
  . ($role && $role->hasPermission("book own vip sessions") ? "yes" : "no")
  . PHP_EOL;
'
```

If the permission is missing:

```bash
drush role:perm:add authenticated 'book own vip sessions'
drush cr
```

Access to `/vip-sessions` also requires membership in either the Course or the
Class configured at `/admin/commerce/config/lms-vip`. Active VIP entitlements
manage purchaser Class membership automatically. Add teachers and test
learners to the VIP Course or Class manually when they need access without a
purchase.

### VIP registration write protection

Security remediation item 8 adds entity-level protection to configured VIP
event series. Deploy the code and run `drush cr` to rebuild the service
container and hook discovery. No update hook, new permission, or data migration
is required for this slice. Keep `administer vip sessions` restricted to
trusted staff; generic Recurring Events registrant administration does not
bypass VIP protection. Staff still require the native Recurring Events
permissions for the administrative operation they are performing.

Normal learner booking, changes, and cancellation use `/vip-sessions` and the
booking manager. Presave/predelete guards reject other writes to VIP
registrants, including an attempt to move them into or out of a protected
series. Protection also covers series-level registrations and conflicting
series/instance references. Entitlement revocation retains its internal cleanup
path when cron runs without a staff account. The native form restriction is
only a usability measure.

Run these checks on development/staging with test data and the normal
`SIMPLETEST_DB` setup for kernel tests:

```bash
vendor/bin/phpunit -c "$PWD/web/core/phpunit.xml.dist" \
  --filter 'EntitlementControllerCacheTest|VipRegistrantPolicyTest|VipBookingPolicyTest|FinancialTransitionLockTest|PayPalSubscriptionOperationsTest|InvitationClaimTest|LifetimePaymentTest|PayPalWebhookTest|SubscriptionReconciliationTest' \
  web/modules/custom/commerce_lms_entitlements/tests/src
```

The new unit suite uses mocked entities with the actual module guard hooks.
The booking kernel suite uses real ledger transactions and mocked contrib
entity storage, including deletion failure after a database write. Both passed
locally, along with the affected existing kernel suites, using Drupal 10.6.15
and SQLite in an isolated runtime. Repeat the kernel checks on the site's
MariaDB test database before production deployment, including concurrency tests
against a last available seat.

Before production, check these paths with an ordinary learner account:

- `/vip-sessions` still books, changes, and cancels within the quota and cutoff.
- Full sessions, missing hub access, and expired cutoffs are rejected.
- Native registrant add/edit/delete paths for VIP series are blocked, even if
  the account otherwise has generic registrant permissions. Staff with
  `administer vip sessions` and the applicable native permission retain their
  remediation access. Non-VIP registrations keep their existing behavior.
- A missed payment or entitlement revocation still removes owned VIP bookings
  and frees capacity through the normal reconciliation path.

Inspect which entity API modules and registrant REST resources are enabled:

```bash
drush php:eval '
$modules = \Drupal::moduleHandler();
foreach (["rest", "jsonapi"] as $module) {
  echo $module . ": " . ($modules->moduleExists($module) ? "enabled" : "disabled") . PHP_EOL;
}
$resource = \Drupal::service("config.storage")->read("rest.resource.entity.registrant");
echo "Registrant REST resource: " . ($resource && !empty($resource["status"]) ? "enabled" : "not enabled") . PHP_EOL;
if ($modules->moduleExists("jsonapi")) {
  echo "JSON:API read-only: " . (\Drupal::config("jsonapi.settings")->get("read_only") ? "yes" : "no") . PHP_EOL;
}
'
```

If write APIs are already enabled, verify that a non-staff caller cannot create,
update, move, or delete a protected VIP registrant through them. Do not enable
additional production write endpoints merely to perform this check. Save/delete
hooks reject callers that skip entity access checks, although such callers may
receive an entity-storage exception rather than an HTTP 403 response. Raw SQL
from privileged server code is outside the entity policy boundary.

Native staff mutations are exceptional remediation operations; they do not
automatically reconcile the module's monthly booking ledger. Review the
affected ledger and actual registrants together after such a change. Use the
protected booking manager for ordinary booking changes. No existing booking
rows or ambiguous membership ownership flags are bulk-repaired by deployment.

Rollback requires restoring the previous code and running `drush cr`. This
removes the new entity guard, so restrict native registration and API writes
while the protection is absent. Booking data is not changed by deployment.

## 6. Recreate Commerce promotions and coupons

Open:

```text
/admin/commerce/promotions
```

Create the promotions only after importing the subscription campaign
configuration. For each promotion:

- Choose the **LMS subscription campaign** offer plugin.
- Select the matching campaign.
- Reproduce its availability dates.
- Reproduce its overall promotion usage limit.
- Add the intended coupon code.
- Reproduce the coupon usage limit.
- Leave per-customer limits unlimited when guest checkout must work.
- Initially leave the promotion disabled.

The expected promotions include:

- The launch/free-VIP campaign promotion.
- The 50%-off introductory campaign promotion.

Commerce promotions and coupons are content entities and are not exported by
`drush cex`.

## 7. Switch the offers to live

Open both offer forms:

```text
/admin/commerce/config/lms-offers/monthly
/admin/commerce/config/lms-offers/annual
```

For each offer:

- Confirm the live subscription gateway.
- Confirm the ordinary live base plan.
- Confirm the ordinary live VIP-inclusive plan.
- Change the active checkout environment to **Live**.
- Save the offer.

Because changing an offer changes configuration, run `drush cex -y` afterward
and return the updated offer YAML to the authoritative configuration source.
Otherwise, a later configuration import could switch production back to the
sandbox environment.

## 8. Verify the live PayPal gateway and webhook

In the production payment gateway configuration, verify:

- The gateway uses live mode.
- The live client ID and secret are correct.
- The webhook ID belongs to the live PayPal application.
- PayPal's webhook URL points to:

```text
https://PRODUCTION-DOMAIN/commerce-lms-entitlements/paypal/webhook/GATEWAY_ID
```

Do not use sandbox credentials or a sandbox webhook ID in production.

## 9. Run the final audit

```bash
drush cr
drush commerce-lms-entitlements:audit
```

The required results include:

```text
Failed webhook events: 0
Entitlements awaiting plan mismatch recovery: 0
Remote PayPal plan mismatches/errors: 0
Unconfigured live PayPal mappings: 0
Invalid live PayPal mappings: 0
Invalid subscription campaigns: 0
```

Resolve any audit error before opening checkout to buyers.

The audit uses the same subscription, gateway, and plan checks as webhook
processing and cron. Keep the gateway and plan mappings for existing
subscriptions when switching the active checkout environment or retiring a
campaign. Investigate `plan_mismatch` records by checking the linked order,
gateway mode, and plan ID in PayPal. Correct the confirmed mismatch and let
cron reconcile the entitlement. Existing memberships expire at their last
recorded paid-through date if the mismatch persists.

On staging, run the subscription regression suites from the repository root.
The kernel command uses a disposable SQLite test database and requires
`pdo_sqlite` in the PHP CLI. You can substitute a dedicated MariaDB test
database URL for `SIMPLETEST_DB`. Use an absolute path to the PHPUnit
configuration so isolated kernel test processes can reopen it after the
working directory changes.

```bash
award_root="$(pwd -P)"
"$award_root/vendor/bin/phpunit" -c "$award_root/web/core/phpunit.xml.dist" \
  "$award_root/web/modules/custom/commerce_lms_entitlements/tests/src/Unit/SubscriptionAccessPolicyTest.php"
SIMPLETEST_DB='sqlite://localhost/:memory:' \
  "$award_root/vendor/bin/phpunit" -c "$award_root/web/core/phpunit.xml.dist" \
  "$award_root/web/modules/custom/commerce_lms_entitlements/tests/src/Kernel/SubscriptionReconciliationTest.php"
SIMPLETEST_DB='sqlite://localhost/:memory:' \
  "$award_root/vendor/bin/phpunit" -c "$award_root/web/core/phpunit.xml.dist" \
  "$award_root/web/modules/custom/commerce_lms_entitlements/tests/src/Kernel/EntitlementControllerCacheTest.php"
```

Complete sandbox base and VIP checkouts, then verify upgrade and downgrade
before and after the target plan's first successful renewal. Run the audit
and cron after a simulated mismatch. Verify Group membership and LMS `view`
and `take` access as the learner before and after the recorded deadline.

Tier-change submission uses a trusted redirect response for PayPal's approval
URL. A redirect rejected by an earlier release can leave an `approval_pending`
revision. If the purchaser now sees **VIP change pending**, inspect that
entitlement and PayPal subscription before retrying. Confirm whether approval
occurred before resolving the individual pending record. Preserve the paid
tier while investigating.

## Webhook admission and retry checks

The endpoint limits bodies to 1 MiB before JSON decoding and uses Drupal's
flood service to allow up to 120 signature verification requests per source IP
in 60 seconds. These limits are defined in `PayPalWebhookController`. Check
trusted reverse-proxy configuration so Drupal identifies the sender correctly.
PayPal deliveries can share source IPs. Review repeated 429 responses against
legitimate delivery volume when tuning the application or proxy limits.

Deploy the updated module and rebuild caches. Run the kernel suite with the
site's test database configuration. It uses a simulated verifier and isolated
test tables for storage and queue failure cases.

```bash
drush cr
award_root="$(pwd -P)"
SIMPLETEST_DB='sqlite://localhost/:memory:' \
  "$award_root/vendor/bin/phpunit" -c "$award_root/web/core/phpunit.xml.dist" \
  "$award_root/web/modules/custom/commerce_lms_entitlements/tests/src/Kernel/PayPalWebhookTest.php"
```

For integration validation on staging, resend an actual subscription event
from PayPal Sandbox's webhook dashboard. Confirm a successful response and
one persisted event row for its ID. Repeated deliveries of the same verified
identity should succeed without adding queue items. Run the worker and check
the corresponding entitlement and membership state, then run the audit.

```bash
drush queue:run commerce_lms_entitlements_webhook
drush commerce-lms-entitlements:audit
```

Expected responses are 200 for accepted, ignored, or confirmed duplicate
events, 400 for invalid JSON/event/signature input, 404 for an unavailable or
unsupported gateway, 413 for oversized bodies, 429 for verification throttling,
and 503 for backend failure. The 429 and 503 responses include `Retry-After`.
Restricted logs identify the gateway, event, and exception class. Keep the
default database queue backend for transactional event/queue persistence.
Alternative queue backends require their own failure/retry validation.

Review queued or failed events already stored by older releases if earlier
queue errors occurred. This change prevents new partial writes. Existing
events whose identity or gateway conflicts with a delivery require staff
review. A code rollback restores the previous admission and error handling,
so review webhook failures and redeliveries during any rollback.

## Live bundle reconciliation

Existing subscribers are automatically enrolled in the offer's current
Course/Class targets. Add each new course and its intended Class to the
appropriate LMS offer when it becomes available. Cron applies the change to
eligible learners. Removing or replacing a target removes the entitlement's
old ledger support, while preserving manual memberships and memberships
supported by another entitlement. Updating the VIP hub uses the same rules.

Before the first deployment, take a database backup and review the offer and
VIP hub mappings. The first reconciliation can remove obsolete memberships
left by earlier releases. Existing ownership flags retain their recorded
values, including ambiguous historical flags described in the security plan.

Run these kernel suites on staging after deploying the module and rebuilding
caches. This slice uses the existing schema.

```bash
award_root="$(pwd -P)"
SIMPLETEST_DB='sqlite://localhost/:memory:' \
  "$award_root/vendor/bin/phpunit" -c "$award_root/web/core/phpunit.xml.dist" \
  "$award_root/web/modules/custom/commerce_lms_entitlements/tests/src/Kernel/EntitlementMembershipManagerTest.php"
SIMPLETEST_DB='sqlite://localhost/:memory:' \
  "$award_root/vendor/bin/phpunit" -c "$award_root/web/core/phpunit.xml.dist" \
  "$award_root/web/modules/custom/commerce_lms_entitlements/tests/src/Kernel/SubscriptionReconciliationTest.php"
```

Use a test offer and learner to check the full enrollment path. Add another
valid Course/Class target, run staging cron, and verify that the learner can
view and take the added course. Repeat for an active lifetime purchase. Remove
or replace the test target, run cron again, and verify removal of access
supported solely by that entitlement. Separately verify preservation of a
manual membership and an overlapping entitlement. Test a VIP hub replacement
with a VIP learner. Confirm that learners whose paid access has ended receive
no new memberships.

```bash
drush cr
drush cron
drush queue:run commerce_lms_entitlements_reconcile
drush commerce-lms-entitlements:audit
```

If a mapping change needs rollback, restore its previous Course/Class and VIP
hub configuration and rerun reconciliation with this implementation. Verify
the restored learner access before any code rollback. Ledger rows are retained
and reactivated when their targets return.

## 10. Perform a controlled live test

Enable only the coupon being tested and complete one real transaction. Verify:

- The coupon applies.
- Drupal shows the correct subtotal and VIP treatment.
- PayPal displays the correct introductory and renewal schedule.
- The PayPal subscription becomes active.
- Webhook events are processed successfully.
- The entitlement becomes active.
- Course and Class memberships are granted.
- `/vip-sessions` is accessible to a learner in the configured VIP Class.
- `/vip-sessions` is accessible to a teacher manually added to the configured
  VIP Course or Class, provided the teacher has `book own vip sessions`.
- A user outside both configured VIP Hub groups is denied access.
- The learner can book a session.

After the controlled transaction succeeds, enable the public promotion.

## Checkout-return recovery update

Module update `10015` adds the immutable subscription-checkout seal and records
the gateway that accepted each verified webhook. Deploy the code and database
schema together:

```bash
drush updb -y
drush cr
drush commerce-lms-entitlements:audit
```

Update `10017` restores core mail handling after the short-lived update `10016`
Mailer Override integration produced incomplete originator headers. Verify and
export that configuration after running updates:

```bash
drush config:get mailer_override.settings override.commerce_lms_entitlements
drush cex -y
```

The value may be `3` (disabled) or `NULL` (no module-specific override); it must
not be `1` or `2`. If configuration changed, include the resulting
`mailer_override.settings.yml` in the authoritative configuration deployed to
other environments. Invitation and VIP mail explicitly supplies the aligned
originator headers missing from Mailer Override 2.0.x legacy conversion. This
does not disable Symfony Mailer or the imported Commerce order confirmation
policy.

The audit should report zero legacy pending subscriptions without automatic
return recovery. Existing completed subscriptions do not need a snapshot.
Before relying on the fallback, complete a sandbox checkout normally, then run
a second one while intentionally preventing the approval response from
reaching Drupal. Deliver/run its verified webhooks and cron. Confirm that the
second order becomes completed with one completed payment at the PayPal-paid
amount, the entitlement becomes active, and rerunning the event creates no
duplicate payment, invitation, or membership.

## Database warning

Do not replace the production database merely to transfer this setup. A
staging database can contain sandbox orders, test entitlements, webhook
records, users, coupons, and other test state, and loading it would overwrite
production data. Use configuration import for configuration entities, and
create or migrate the required content entities deliberately.


## Financial transitions: security remediation item 9

Deploy this slice to staging first. Take a database backup, deploy the matching
module code, and apply the additive schema update before reopening purchaser
cancellation/tier-change workflows:

```bash
drush updb -y
drush cr
```

Update **10021** adds nullable `cancellation_requested` to the entitlement table.
It is idempotent and preserves existing purchase IDs and records. Item 8 alone
still needs only a cache rebuild; deploying this combined state requires the
update. No offer mappings or permission changes are introduced by item 9.

Use the PHPUnit command in the VIP registration section above with a dedicated
kernel-test database. The local isolated runtime uses Drupal 10.6.23, PHP 8.4,
SQLite, and the currently locked contrib source; HTTP responses are mocked.
The combined run passed **78 tests / 331 assertions**. PHP lint, services YAML
parsing, `git diff --check`, and root `composer validate --no-check-publish`
also passed. PHPCS is unavailable in this environment.

The suites cover real database lock-owner contention, ownership rechecks after
remote preflight, duplicates, uncertain refunds/cancellations/revisions,
stale reconciliation, completion versus abandonment, and update-hook
idempotency. They also repeat the VIP entity policy and booking rollback checks.
They do not demonstrate actual PayPal delivery, native registrant routes,
active-site API configuration, or simultaneous MariaDB worker behavior.

Before production, complete item 8's learner/native/API checks above and these
sandbox checks using the purchaser account on disposable test purchases:

1. Open the same cancellation confirmation in two tabs and submit both. Confirm
   one remote cancellation and a retained paid-through boundary. Repeating the
   request must not issue another cancellation or start a tier change.
2. Use separate eligible recurring and lifetime purchases for guarantee tests.
   Confirm one refund in PayPal, `guarantee_refunded` with its refund ID locally,
   and immediate removal of memberships/bookings owned by that entitlement.
   Repeating the submission must not issue another refund. Unrelated manual or
   separately supported memberships remain intact.
3. Submit the same tier-change confirmation from two tabs. Confirm one
   unresolved local change and one PayPal revision. Approve one change; an old
   cancel return must not abandon it. Cancel a separate unapproved change; its
   old return must not complete it. Existing access changes only upon the
   verified paid renewal. The earlier real renewal checks remain outstanding.
4. On MariaDB staging, exercise overlapping cancellation and tier requests and
   approval return versus webhook reconciliation. Confirm one consistent
   entitlement/transition result. Use test requests/workers that actually
   overlap; sequential clicks alone do not prove concurrency safety.
5. Test a controlled timeout/failure with mocked HTTP in PHPUnit. Do not break
   production PayPal credentials to simulate it. Reservations must persist and
   the next submission must require recovery rather than send another POST.

### Investigating uncertain financial operations

For the diagnosed HTTP 415 capture-refund failure and existing pending intent,
use the [JSON repair and reviewed recovery guide](commerce_lms_entitlements_refund_json_recovery_2026-12-18.md).
Its operator-only service verifies the original target and gateway environment,
preserves intent, and reuses the original request ID. Normal form resubmission
remains blocked; do not clear flags to bypass it.

Recurring guarantees now resolve the original payment ID from PayPal history
and verify its capture/sale resource before recording intent. A null historical
`initial_capture_id` can be repaired by this preflight without a manual ID edit.
See the [2026-12-18 recurring refund repair](commerce_lms_entitlements_recurring_refund_repair_2026-12-18.md)
for deployment, supported history, and recovery details. This does not change
the original-payment-only refund policy or permit resetting uncertain requests.

A successful cancellation retains `cancellation_requested` as its permanent
retry fence. Its normal final status is `cancelled` (or subsequently `expired`).
An older marker on `active`, `suspended`, or `plan_mismatch` warrants review;
cron accepts authoritative CANCELLED/EXPIRED responses but cannot extend access
from ACTIVE while the marker exists. Access expires at the last verified local
boundary. This conservative behavior also applies when PayPal rejected the
request: staff must establish the remote outcome before permitting a retry.

This read-only inventory prints IDs and status, without payment credentials or
customer email addresses:

```bash
drush php:eval '
$db = \Drupal::database();
$q = $db->select("commerce_lms_entitlement", "e")->fields("e", ["eid", "status", "cancellation_requested", "guarantee_requested", "refund_id"]);
$q->condition($q->orConditionGroup()->isNotNull("cancellation_requested")->condition("status", "guarantee_refund_pending"));
foreach ($q->execute() as $row) {
  echo json_encode($row) . PHP_EOL;
}
$q = $db->select("commerce_lms_plan_change", "p")->fields("p", ["id", "eid", "status", "requested"])->condition("status", "approval_pending")->isNotNull("error");
foreach ($q->execute() as $row) {
  echo "Revision verification required: " . json_encode($row) . PHP_EOL;
}
'
```

For every uncertain operation, compare the original gateway, subscription,
capture/refund IDs, and PayPal activity before making any local correction.
A refund ID with remote status PENDING is not a completed refund. If PayPal
already completed a refund, record that ID and completion locally; do not send
a second refund. If an explicitly reviewed refund retry is necessary, the
adapter derives the same request ID from the capture. Respect PayPal's finite
idempotency retention and verify the original transaction before any retry.

Never clear `guarantee_requested` or delete a pending tier change just to unlock
the form. An outstanding buyer approval can still matter even while PayPal
shows the source plan. Staff recovery must hold
`commerce_lms_entitlements.financial_transition_lock` for that entitlement,
re-read its state, verify remote activity, and apply a reviewed correction.
Clear a cancellation marker only after confirming that no cancellation took
effect and an intentional new attempt is safe. Keep guarantee access revoked
while refund/cancellation recovery remains pending; cron retries failed local
removal without automatically sending financial requests. There is no automatic
refund/revision resend or new staff recovery UI in this slice.

For rollback, retain the additive column and its intent values. Reverting to
older code removes these protections and permits unsafe retries, so keep
purchaser financial actions disabled until compatible code is restored. Do not
restore a database backup blindly after a real remote refund or cancellation;
reconcile PayPal's completed actions first.
