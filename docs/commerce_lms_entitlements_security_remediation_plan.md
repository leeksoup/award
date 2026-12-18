# Commerce LMS Entitlements security remediation plan

Date: 2026-09-11

Module: `web/modules/custom/commerce_lms_entitlements`

## Purpose

This document records the results of a read-only security review of the
Commerce LMS Entitlements module and provides an implementation and validation
plan. The module should not be relied on as the production authorization
boundary for paid LMS access until the critical and high-priority findings are
resolved and tested against a bootstrapped Drupal/Commerce site.

The review covered:

- entitlement and Group membership grants and revocations;
- invitation-based account creation and claiming;
- purchaser authorization and personalized output;
- lifetime and recurring payment state;
- PayPal webhook verification and processing;
- base/VIP plan changes and benefit reconciliation;
- VIP booking authorization and capacity controls;
- Drupal input, output, routing, permission, and cache practices; and
- available automated and static checks.

No production database was available for this review. Existing entitlement and
membership data therefore has not been classified or repaired.

## Executive priority

Complete these items before production launch, in this order:

1. Correct membership ownership preservation and transactional revocation.
2. Remove the existing-account authentication bypass from invitation claims.
3. Prevent cross-user caching of purchaser entitlement pages.
4. Require a fully paid Commerce order before granting lifetime access.
5. Fail closed on unexpected PayPal plans and correctly reconcile VIP state.
6. Define and implement target-bundle reconciliation behavior.
7. Add regression tests for every access-changing state transition.

Do not bulk-edit existing `membership_created` values. A value of `0` can mean
either a legitimate pre-existing/manual membership or a module-created
membership whose ownership flag was incorrectly overwritten. Those cases must
be distinguished using backups, Group relationship history, entitlement
timestamps, and operational knowledge.

## First implementation slice

Begin with the membership-ownership defect because it affects the fundamental
paid-access boundary. Use this sequence:

1. Take a current database backup before deploying or repairing entitlement
   data.
2. Add a regression test that grants one entitlement, grants it again through
   reconciliation, and then revokes it.
3. Confirm that the test fails against the original implementation because the
   repeated grant changes `membership_created` from `1` to `0`.
4. Correct `grantTargets()` so an existing ledger row retains its ownership
   value, while a missing Group membership created during the current grant is
   recorded as module-owned.
5. Correct `revokeBenefit()` so each membership and ledger mutation is
   transactional and a failed `removeMember()` remains retryable.
6. Add companion coverage for manual memberships, overlapping entitlements,
   removal failure, and successful retry.
7. Run the existing-data ownership audit before production deployment. Do not
   automatically repair ambiguous rows.

The primary regression must prove this complete transition:

```text
first grant:
  Group membership exists
  membership_created = 1
  active = 1

repeated grant:
  Group membership still exists
  membership_created remains 1
  active remains 1

revocation:
  Group membership is removed
  ledger row becomes inactive
```

The implementation should isolate membership mutation from unrelated payment
and invitation flows so its database transaction behavior can be tested
directly.

Implementation status (2026-09-12): the membership operations have been
isolated in `EntitlementMembershipManager`; ownership-preserving grants and
transactional revocations are implemented. A kernel regression suite covers
the primary transition and the manual, overlapping-entitlement, base/VIP, and
failure/retry cases. The suite was run by the site owner against MariaDB with
Drupal 10.6.15 and PHPUnit 9.6.36; all 5 tests passed with 32 assertions.

Drupal API validation recorded on 2026-09-12:

- The Drupal MCP confirmed that Group's `getMember()` returns `FALSE` when the
  account is not a member, matching the truth-value check in the implementation.
- The Drupal MCP confirmed that Group's `addMember()` and `removeMember()`
  accept `UserInterface`, which is now enforced by the membership manager.
- The Drupal MCP confirmed that core provides `Connection::startTransaction()`
  and `SelectInterface::forUpdate()` on the supported database API.
- The Drupal MCP confirmed that SQLite intentionally treats `forUpdate()` as a
  no-op. The kernel suite can therefore run with SQLite, but concurrency and row
  locking must also be exercised on the site's MariaDB staging environment.
- Drupal 10.6 core source confirms that `EntityStorageInterface::load($id)` has
  no native return type, so the kernel-test storage callbacks are compatible
  with that interface.

## Critical remediation

### 1. Preserve membership ownership and make revocation retryable

Affected code:

- `src/EntitlementMembershipManager.php::grantTargets()`
- `src/EntitlementMembershipManager.php::revokeBenefit()`
- `src/EntitlementManager.php` grant and revocation callers
- all active subscription reconciliation and webhook paths that call `grant()`

Original failure:

`grantTargets()` writes `membership_created` through a database `merge()` on
every grant. The first grant records `1` and creates the Group membership. A
later active webhook or reconciliation sees that the membership now exists and
overwrites the same ledger row with `0`. Revocation then treats the membership
as manually created and leaves it in place.

Revocation also marks a ledger row inactive before `removeMember()` succeeds.
If Group membership removal throws, the inactive row prevents a later retry.

Implementation requirements:

1. Load the existing entitlement/Class/benefit ledger row explicitly.
2. Determine whether the Group membership exists.
3. If the membership exists:
   - reactivate the ledger row if necessary;
   - preserve its existing `membership_created` value; and
   - never change an existing ownership value from `1` to `0`.
4. If the membership does not exist:
   - create it through `Group::addMember()`; and
   - record `membership_created = 1`, because this invocation created it.
5. Wrap the membership mutation and ledger mutation in a database transaction.
6. During revocation, ensure a failed `removeMember()` rolls the ledger state
   back so reconciliation can retry.
7. Preserve the rule that a genuinely manual membership is never removed.
8. Preserve access while another active entitlement supports the same user and
   Class.

Required tests:

- first grant creates membership and records ownership;
- repeated active grants preserve ownership;
- revocation removes a module-created membership;
- revocation preserves a manual membership;
- one entitlement ending does not remove access supported by another;
- removal failure leaves retryable ledger state;
- a later successful retry removes access;
- suspension, expiry, immediate guarantee revocation, and paid-through
  cancellation all use the corrected behavior; and
- base and VIP benefits sharing a Class do not remove each other's access.

Existing-data audit:

- report all entitlement membership rows with `membership_created = 0`;
- report whether the corresponding Group membership currently exists;
- report entitlement status, activation time, ledger creation time, Class, and
  learner;
- compare suspect records to a database backup from before repeated
  reconciliation, when available; and
- prepare a reviewed, explicit list of rows to correct. Do not infer ownership
  from `membership_created = 0` alone.

### 2. Require normal authentication for an existing invited account

Affected code:

- `src/Form/ClaimInvitationForm.php`
- `src/EntitlementManager.php::claimInvitation()`

Current failure:

When an anonymous invitation claimant uses an email that already belongs to a
Drupal account, the form loads that account and calls Drupal's login finalizer
without validating its password or account status. The invitation token thus
acts as a full login token for the existing account rather than only authorizing
the course invitation claim.

Implementation requirements:

1. During form build, detect whether the invited email belongs to an existing
   account.
2. For an existing account:
   - do not show account-creation username/password fields;
   - direct the claimant to Drupal's normal login route;
   - preserve the invitation claim URL as the post-login destination; and
   - after login, require the current account's normalized email to match the
     invitation email.
3. Do not call `LoginFinalizer::finalizeLogin()` for a pre-existing account.
4. Let Drupal's normal login flow enforce password validation, account status,
   flood protection, and any installed MFA or authentication policies.
5. For a genuinely new account:
   - validate the username, email, password, and complete user entity;
   - refuse username or email collisions;
   - save only after validation succeeds; and
   - finalize login only for the newly created, active account.
6. Claim the invitation atomically. The update that sets `claimed_uid` must
   require `claimed_uid IS NULL` and verify that exactly one row was changed.
7. Keep the email match check in `EntitlementManager` as a defense-in-depth
   invariant, not only in the form.

Required tests:

- anonymous claim creates and logs in a valid new account;
- an invitation for an existing account requires normal login;
- incorrect password, blocked account, and mismatched account are rejected;
- a forwarded token cannot log into a different or existing account;
- expired and previously claimed tokens are rejected;
- concurrent claim attempts produce one winner; and
- active and pending entitlements produce the correct post-claim status.

Implementation status (2026-09-12): the claim form now routes an existing
invited-email account through Drupal's normal login form and retains the signed
claim URL as its destination. Only a newly created, entity-validated account is
passed to Drupal's login finalization API. Drupal versions that register the
`LoginFinalizer` service use it; Drupal 10.6 falls back to its supported
`user_login_finalize()` function. The claim update requires a matching
unexpired token, `claimed_uid IS NULL`, and exactly one affected row. Kernel
coverage for one-winner, wrong-email, and expired-token claim invariants was
run by the site owner against MariaDB with Drupal 10.6.15 and PHPUnit 9.6.36;
all 3 tests passed with 10 assertions.

Browser verification (2026-09-13): the site owner verified on the development
site that an existing invited account must authenticate normally, a genuinely
new invited email can create and enter its new account, and a signed-in account
with the wrong email cannot claim the invitation. PayPal was not required for
these account-authentication and claim-ownership checks.

## High-priority remediation

### 3. Make personalized entitlement pages uncacheable or correctly varied

Affected code:

- `src/Controller/EntitlementController.php::mine()`
- `src/Controller/EntitlementController.php::admin()`

Current failure:

The purchaser page queries by the current UID but declares neither the `user`
cache context nor a zero maximum age. Users with identical permissions can
therefore receive cached output generated for another purchaser. The custom
database tables also have no cache tags that are invalidated when their rows
change, so both purchaser and administrative output can remain stale.

Implementation requirements:

1. As the immediate safe fix, add `#cache['max-age'] = 0` to both tables/pages.
2. If caching is later desired:
   - vary purchaser output by the `user` cache context;
   - introduce explicit entitlement cache tags;
   - invalidate them on every entitlement, membership, plan-change, invitation,
     event, and booking mutation; and
   - add appropriate dependencies for referenced users, offers, and orders.

Required tests:

- two purchasers with the same roles never see each other's records;
- entitlement changes appear immediately;
- an administrator sees current status; and
- response cache headers contain the intended contexts/max-age.

Implementation status (2026-09-13): both controller paths now return root
render arrays with a zero cache maximum age. This is the immediate fail-safe
design; no entitlement cache tags are required while these pages remain
uncacheable. A kernel regression checks both purchaser and administrator
render arrays. The site owner ran it against MariaDB with Drupal 10.6.15 and
PHPUnit 9.6.36; both tests passed with 2 assertions.

### 4. Grant lifetime access only after the order is fully paid

Affected code:

- `src/EntitlementManager.php::syncCompletedPayment()`

Current failure:

The method grants lifetime access when any associated Commerce payment reaches
`completed`. It does not require the aggregate Commerce order to be fully paid.
Commerce supports partial payments and provides `Order::isPaid()` for this
determination.

Implementation requirements:

1. Require the associated order to report `isPaid()` before activation.
2. Retain the current one-item, quantity-one, offer, purchase-type, and configured
   gateway checks.
3. Ensure the payment belongs to the order being activated.
4. Make repeated payment/order updates idempotent.

Required tests:

- partial completed payment does not grant access;
- full aggregate payment grants access exactly once;
- payment on another order cannot activate the entitlement;
- refunded, voided, failed, and pending payments do not grant access; and
- a legitimate fully paid lifetime checkout still succeeds.

Implementation status (2026-09-14): lifetime activation now requires both a
completed Commerce payment and the associated order's aggregate `isPaid()`
result. Because Commerce may defer updating the aggregate paid total until its
payment order updater saves the order, the order-update hook also locates a
completed payment whose order and configured gateway match and invokes the
same idempotent activation path. Kernel regression coverage has been added for
partial and full payment, deferred order refresh, cross-order payment,
duplicate processing, and non-completed payment states. The new suite still
requires execution on the bootstrapped site before this item is marked
validated.

## Payment and benefit integrity

### 5. Fail closed on unexpected PayPal subscription plans

Affected code:

- `src/EntitlementManager.php::applyRemoteSubscription()`
- `src/EntitlementManager.php::finalizeDuePlanChange()`
- `src/Plugin/QueueWorker/PayPalWebhookWorker.php`
- `src/Drush/Commands/EntitlementCommands.php`

Current failure:

An `ACTIVE` subscription grants base access without requiring its remote
`plan_id` to match the entitlement's approved plan, a valid pending tier change,
or the configured offer and gateway environment. The audit command reports a
mismatch, but runtime processing continues to grant access. An unexpected move
back to a base plan also does not necessarily clear `vip_active` or revoke the
VIP benefit.

Implementation requirements:

1. Confirm that the fetched remote subscription ID equals the entitlement's
   stored subscription ID.
2. Build the allowed plan set from the entitlement's current approved plan and
   a valid unresolved tier change.
3. Verify that the configured gateway is appropriate for the offer and its
   sandbox/live environment.
4. Refuse to grant or expand access when the remote plan is outside the allowed
   set.
5. Record a recoverable mismatch state and log sufficient identifiers for staff
   without logging credentials or unnecessary customer data.
6. Correctly activate or revoke VIP only after the expected plan and successful
   billing boundary are confirmed.
7. Decide explicitly whether base access remains during a plan mismatch. The
   safest default is to preserve already-paid access only through a known
   paid-through boundary while preventing any new grant or upgrade.

Required tests:

- expected base and VIP plans activate their corresponding benefits;
- unknown, wrong-environment, or wrong-product plans do not grant access;
- approved upgrade and downgrade transitions occur only at the intended paid
  boundary;
- abandoned or superseded changes cannot alter access; and
- reconciliation repairs missed valid events without accepting invalid plans.

Implementation status (2026-11-10). Runtime and the read-only audit now check
subscription identity, the original order gateway and its mode, and the offer
or purchased campaign's configured plans. An unexpected response sets
`plan_mismatch`. The module blocks new grants and keeps existing memberships
only through the previously recorded paid-through date. Cron removes access
at that date and continues to look for a valid response that can restore it.

A tier change applies when an active subscription reports the approved target
plan and a payment at or after the expected billing boundary. A failed VIP
removal rolls back the tier transition for retry. Valid revisions recorded by
earlier releases that stored the target before billing retain the paid source
tier until the same checks pass.

The Drupal MCP confirmed the Commerce gateway methods and the subscription
plugin ID. The sandbox PayPal MCP endpoint returned HTTP 404. The
[PayPal subscription details](https://developer.paypal.com/api/subscriptions/v1/subscriptions-get/)
and [revision documentation](https://developer.paypal.com/docs/subscriptions/customize/revise-subscriptions/)
were used to check the existing response fields and billing behavior. The
standalone policy suite passed locally with 35 tests and 80 assertions. The
site owner reported that the updated subscription kernel suite passed with
5 tests and 23 assertions and the controller kernel suite passed with 3 tests
and 5 assertions. Sandbox checkout and both tier-change approval redirects
were also confirmed. Renewal verification remains open. A request-session
deprecation reported by the redirect test has been corrected using a mock
session, and the site owner confirmed a clean staging rerun.

### 6. Define immutable or reconcilable offer targets

Affected code:

- `src/EntitlementManager.php::grant()`
- `src/EntitlementManager.php::validateTargets()`
- offer configuration and VIP hub configuration

Current failure:

Every active reconciliation loads the offer's current Course/Class targets.
Adding a target grants it to existing subscribers, while removing a target does
not revoke the old membership. Changing the VIP hub has the same accumulation
risk.

Selected model: live bundle reconciliation with automatic enrollment.
Existing bundle subscribers receive new courses as they are added to the
offer's ordered Course/Class mapping. This choice was confirmed by the site
owner. Newly published courses must be added to the intended offer mapping.

Implementation computes the desired base and VIP targets, grants missing
memberships, and transactionally removes obsolete ledger support. Desired
memberships for both benefits are established before removing old targets,
so a Class moving between benefits remains accessible. The existing ownership
rules preserve manual memberships and access supported by other entitlements.
Reconciliation rechecks eligibility under an entitlement row lock.

Cron reconciles active lifetime purchases, including those with resolved
learners. Recurring purchases use validated PayPal subscription detail.
Paid-through cancellations continue receiving bundle updates until their
access deadline. A suspended or mismatched subscription receives no new
bundle access. VIP hub changes use the same target comparison and preserve
VIP benefit eligibility while replacing the hub membership.

Repository syntax, Composer validation, and whitespace checks passed. Kernel
regressions cover target additions, removals, replacements, ordering, manual
and overlapping memberships, movement between benefits, failed removal and
retry, lifetime cron, and paid-through cancellation. The site owner reported
that both kernel suites pass on staging. The site owner also confirmed the
add/remove flow on dev using a labeled development test entitlement on the
lifetime reconciliation path. Adding a Course/Class target granted access,
and removing that target revoked access after reconciliation. This check
validates bundle synchronization. PayPal renewal verification remains tracked
separately under item 5.

Required tests:

- adding, removing, or replacing a target has the documented effect;
- old targets never remain accidentally accessible;
- target changes cannot remove a manual membership; and
- VIP hub changes do not accumulate unauthorized hub memberships.

## Medium-priority hardening

### 7. Distinguish duplicate webhook events from storage failures

Affected code:

- `src/EntitlementManager.php::queueEvent()`
- `src/Controller/PayPalWebhookController.php`

Implementation requirements:

- catch only the database exception that represents an existing event primary
  key;
- optionally verify that the existing row uses the same event identity;
- allow schema, connection, encoding, and other storage failures to propagate
  as server errors so PayPal can retry;
- impose a reasonable request-body limit before JSON decoding; and
- add reverse-proxy or application rate limiting to the public verification
  endpoint.

Tests must cover a duplicate event, database failure, malformed JSON, invalid
signature, oversized body, unknown gateway, and a successful delivery.

Implementation status. The event writer catches integrity violations and
acknowledges a duplicate only after checking the stored event identity and
gateway. Other storage failures reach the controller as errors. Event inserts
and database queue writes share a transaction, including rollback when a queue
backend returns FALSE. Legacy sale-ID rows can still be matched through their
stored payload's subscription ID.

The controller reads at most 1 MiB plus one overflow byte before decoding,
validates the event shape and signature headers, and limits signature
verification through Drupal's flood service to 120 requests per 60 seconds per
source IP. It returns 413 for oversized requests, 429 for rate limits, 400 for
invalid requests or signatures, and 503 for backend failures. Verified events
and confirmed duplicates receive 200. Logs contain event and gateway IDs and
the exception class while keeping event payloads out of error messages.

The new `PayPalWebhookTest` kernel suite covers these paths, conflicting event
identities, unrelated integrity failures, and queue rollback/retry. Syntax and
repository checks passed. The new suite and signed sandbox redelivery check
still require execution. The sandbox PayPal MCP returned HTTP 404. Drupal MCP
confirmed database and flood APIs, and the
[official webhook integration guide](https://developer.paypal.com/api/rest/webhooks/rest/)
confirmed that non-2xx responses trigger redelivery.

Client-IP check (2026-11-18): the site owner confirmed that a Webform submission
records the same public IP as their browser connection. This establishes the
normal browser path only; forwarded-header spoofing and the webhook delivery
path were not independently tested. No proxy settings were changed on this
evidence.

### 8. Enforce VIP registrant policy below the form layer

Affected code:

- `commerce_lms_entitlements.module::commerce_lms_entitlements_form_alter()`
- `src/VipBookingManager.php`

The current form alteration blocks recognized native registrant forms for
non-staff users, but hiding a form is not a complete authorization boundary.
Alternate routes or enabled APIs must not be able to create, move, or delete a
registrant for a protected VIP series without the entitlement, quota, capacity,
cutoff, ownership ledger, and locking checks.

Implementation requirements:

- enforce the restriction through entity access and/or presave/predelete
  validation for configured VIP series;
- allow the module's booking manager and explicitly authorized staff workflow;
- review REST and other entity endpoints for `registrant`; and
- retain the form alteration only as a usability measure.

Implementation status (2026-11-18): `VipRegistrantPolicy` now supplies a
forbidden update/delete decision for accounts without `administer vip sessions`
on protected registrants,
including anonymous edit/delete operations. Entity presave and predelete
hooks also reject writes that skip access checks. Both a direct series
reference and an instance's actual parent series are checked. The saved
original is independently loaded to block moving a registration out of VIP
protection or clearing its references before deletion.

Only `administer vip sessions` retains the explicit native staff exception;
general registrant permissions do not suffice. Booking and entitlement
revocation services authorize only the exact entity object during their own
save/delete operation, with exception-safe cleanup. Booking cancellation now
rolls back both registration deletion and ledger mutation if either fails.
Existing quota, cutoff, capacity, and booking locks remain in the manager.

Recurring Events 3.0.0 source was checked: its generic registrant access
permissions do not enforce VIP policy. Entity-backed REST/JSON:API writes use
the same save/delete guards; this environment has no active-site API resource
configuration to audit. Staff should verify enabled resources using the
production setup guide. The original form alteration remains a UI measure.

The new unit suite passed 14 tests/25 assertions, and the booking kernel suite
passed 4 tests/18 assertions using an isolated Drupal 10.6.15 SQLite kernel.
The kernel uses mocked contrib entity storage invoking the actual policy hooks
and a real database for booking/registration transaction checks. The four
affected entitlement kernel suites also passed (37 tests/206 assertions).
An outdated lifetime-test fixture was missing `learner_email` and is now
aligned with the existing runtime schema. No production schema changed.
Actual native-route/API checks, production service-container deployment, and
MariaDB concurrency checks remain to be validated on the site's staging copy.

Revalidation (2026-12-14): item 8's entity mutation and booking transaction
suites were rerun with the financial-transition regressions on Drupal 10.6.23
and the locked Recurring Events 3.0.0 source. The native-route/API and staging
MariaDB checks above remain pending; local mocked-storage tests do not establish
that those site-specific checks have passed.

### 9. Serialize financial state transitions

Staging progress and the cancellation confirmation rendering repair are tracked
in [the 2026-12-18 validation handoff](commerce_lms_entitlements_staging_validation_2026-12-18.md).
The site owner confirmed booking/cancellation/rebooking and native edit/delete
denial for an ordinary VIP learner. Other item 8 checks remain open.

Ordinary cancellation subsequently passed staging checks: the exact PayPal
subscription was Inactive, no refund occurred, and the learner retained access.
A recurring guarantee failed before any financial request because its payment
ID was missing. The
[2026-12-18 recurring refund repair](commerce_lms_entitlements_recurring_refund_repair_2026-12-18.md)
resolves the first payment from authoritative history and verifies its refund
API resource. The updated local suite passed 133 tests / 481 assertions; actual
sandbox guarantee refunds and concurrent MariaDB requests were unverified at
that point.

Staging then reached the capture-refund API but received HTTP 415 for missing
JSON encoding. The [JSON repair and guarded pending-refund recovery](commerce_lms_entitlements_refund_json_recovery_2026-12-18.md)
preserve recorded intent and reuse the same refund request ID. Local regression
coverage now passes 149 tests / 528 assertions. The site owner completed guarded
recovery and confirmed a PayPal refund, `guarantee_refunded` for entitlement 24,
removed learner course access, and rejection of a further cancellation
submission. Recurring refund recovery and sequential repeat rejection pass the
reported staging checks. A fresh recurring browser submission after the final
repair, the lifetime guarantee case, overlapping MariaDB requests, and other
previously listed item 8/9 checks remain unreported.

Add locks or equivalent uniqueness/state-transition protection around:

- guarantee refunds;
- subscription cancellation;
- creation of unresolved tier changes; and
- tier-change completion/abandonment.

Repeated submissions and concurrent requests must not produce two refunds, two
PayPal revisions, or contradictory local states. Re-check entitlement ownership
and current state after acquiring the lock.

Implementation status (2026-12-14): purchaser cancellation, guarantee refunds,
and tier request/completion/abandonment now share a per-entitlement Drupal lock.
Ownership and state are checked after locking; tier preflight also rechecks the
entitlement under a database row lock immediately before creating its pending
reservation. Completion and abandonment take the same row lock as subscription
reconciliation and reload the transition with a locking read, preventing a
webhook from being overwritten by a stale return/cancel request.

Cancellation intent uses the new nullable `cancellation_requested` timestamp
(update **10021**). Guarantee intent uses `guarantee_requested` and
`guarantee_refund_pending`. Both are committed before remote side effects;
financial POST operations reject callers with an existing database transaction.
Duplicate requests are rejected even after a timeout or process failure. A
revision failure retains `approval_pending` with a generic recovery note;
resolved historical rows cannot hide an earlier unresolved change.

Refunds send a stable capture-derived `PayPal-Request-Id`, and only a COMPLETED
refund becomes `guarantee_refunded`. Pending/uncertain refunds require staff
verification. PayPal's idempotency retention is finite; this is additional
protection, not permission to retry an uncertain refund indefinitely. See
[PayPal refund API](https://developer.paypal.com/api/payments/v2/captures-refund)
and [request guidance](https://developer.paypal.com/api/rest/requests/).
The sandbox MCP was consulted but returned HTTP 404; the official API reference
was used as the fallback. Drupal MCP `search_code` confirmed the lock interface
against Drupal 10.6.x.

The adapter bounds every HTTP operation (including authentication) to a
20-second total timeout and 5-second connection timeout and disables redirects.
The financial lock lease is 300 seconds. Persistent reservations and database
state checks also protect against an expired lease. Late ACTIVE responses cannot
undo a requested cancellation or extend its last verified paid-through boundary.
Cron retries guarantee access removal without issuing another refund, and
expires unresolved cancellation access at the saved boundary. Cancellation and
refund recovery remain deliberate staff operations; uncertain requests are not
automatically resent.

Validation and deployment: see the production guide's financial-transition
section. The combined local regression run passed **78 tests / 331 assertions**. Item 8's actual native
routes/API resources and MariaDB concurrency, plus item 9's real sandbox
cancellation/refund and competing browser submissions, still need staging
validation before production approval.

### 10. Reduce invitation-email abuse

The checkout pane sends invitations before payment approval. An unpaid checkout
can therefore generate unsolicited mail to an arbitrary address.

Consider:

- deferring invitation delivery until payment/subscription activation;
- applying Drupal flood control per source and destination address;
- expiring and deleting abandoned invitations; and
- ensuring a checkout rebuild cannot send additional mail for the same order and
  learner selection.

Implementation status (2026-09-17): invitation creation and delivery are now
deferred until an entitlement becomes active from an authoritative PayPal
subscription response or a fully paid lifetime order. Pending and abandoned
checkouts store only the normalized learner email. Activation uses a
conditional entitlement update to elect one sender, preserves invitations
already delivered by earlier releases, and removes failed delivery attempts so
activation or cron reconciliation can retry with a fresh one-time token. Kernel
coverage verifies that pending payment sends no invitation and repeated
activation sends exactly one.

Validation status (2026-09-17): the site owner ran
`LifetimePaymentTest.php` with Drupal's kernel-test database under PHPUnit
9.6.36. All 6 tests passed with 37 assertions.

## Lower-priority Drupal hardening

1. Mark these permissions with `restrict access: true`:
   - `administer commerce lms offers`
   - `administer commerce lms entitlements`
2. Use `#plain_text` for the invitation email and other values that are intended
   to contain no markup.
3. Continue using translation placeholders for dynamic output.
4. Show generic user-facing messages for unexpected exceptions; retain detailed
   exception information only in restricted logs.
5. Establish retention periods for:
   - complete PayPal webhook payloads;
   - expired or claimed invitations and email addresses;
   - completed/abandoned plan changes; and
   - old operational errors.
6. Review whether complete webhook payloads are necessary. Prefer storing the
   minimum identifiers and status evidence required for audit and replay.
7. Add explicit HTTP timeouts to direct PayPal REST operations if the site's
   global HTTP client configuration does not already provide appropriate
   connect and total timeouts.
8. Continue to keep PayPal credentials in the payment gateway rather than
   duplicating them. For production, ensure secrets are sourced from protected
   configuration/Key management and are not committed in configuration exports.

## Existing strengths to preserve

- Drupal's parameterized database query builder is used consistently; no raw
  SQL concatenation was identified.
- User-initiated mutations use Form API and its normal CSRF protections.
- Purchaser ownership is checked again during cancellation and tier changes.
- PayPal webhook signatures are verified before persistence and queuing.
- Current subscription detail is fetched from PayPal rather than treating the
  webhook body as billing truth.
- Invitation and tier-change tokens use 256-bit randomness and are stored only
  as hashes.
- Direct PayPal API hosts are fixed and identifiers are URL encoded.
- VIP booking uses entitlement checks, locks, a database uniqueness constraint,
  capacity checks, cutoff checks, and current-user ownership.
- Payment gateway filtering and offer validation fail closed in the normal
  checkout path.

## Deferred follow-up: Commerce order deletion lifecycle

Recorded 2026-09-15 for implementation after the current higher-priority
deployment work.

Deleting a Commerce order currently leaves its row in
`commerce_lms_entitlement` and can also leave related membership-ledger,
plan-change, invitation, and webhook-event data. Cron then repeatedly attempts
to reconcile a recurring entitlement whose order or payment gateway can no
longer be loaded. This was observed with deleted sandbox orders backing
entitlements 10 through 14.

Implement an order-deletion lifecycle policy rather than a blind database
cascade:

1. Add a `commerce_order` pre-delete guard that delegates to an injected
   entitlement cleanup service.
2. Refuse ordinary deletion while a nonterminal remote PayPal subscription is
   attached. Remote cancellation and authoritative reconciliation must happen
   first.
3. Add an explicit administrative Drush purge command with dry-run output and
   a confirmation flag for terminal, abandoned, or sandbox entitlements.
4. Revoke entitlement-backed Group access through
   `EntitlementMembershipManager` before deleting ledger records, preserving a
   membership supported by another entitlement or created manually.
5. Delete dependent plan-change and membership-ledger rows; delete an
   invitation only when no other entitlement references it; and define a
   deliberate retention rule for related webhook events.
6. Add tests for active-subscription deletion refusal, sandbox/terminal purge,
   shared membership preservation, manual membership preservation, and
   idempotent cleanup.

Until that lifecycle is implemented, orphan cleanup must be a reviewed,
backup-protected administrative operation and must never be applied to an
unverified live PayPal subscription.

## 2026-09-18 subscription-return incident and remediation

A live PayPal subscription became active after the browser return failed. The
Commerce order remained draft and its entitlement remained pending while
verified webhook events waited for a subscription link that only the missing
browser request would create. The cart was later mutated to quantity two, so a
manual repair based on its current total incorrectly recorded USD 394 even
though PayPal's authoritative initial payment was USD 97.

Update `10015` and the accompanying runtime changes prevent this failure mode:

- checkout stores an immutable quantity-one snapshot and random PayPal
  `custom_id` before approval;
- browser approval finalizes payment/order/linkage synchronously;
- a verified webhook can recover a lost browser return using the same locked,
  idempotent finalizer;
- recovery verifies subscription ID, plan, token, gateway, order, payment
  ownership, completed state, and exact approved amount; and
- legacy pending rows lacking the new seal are reported by the audit command
  rather than repaired from mutable order totals.

Deploy with a database backup, run `drush updb -y` and `drush cr`, then run the
audit and a complete sandbox purchase whose browser return is intentionally
interrupted. Cron must finish the order and entitlement exactly once.

## Test plan

Add automated coverage before deployment:

### Unit tests

- offer and plan mapping validation;
- PayPal status/plan-to-local-state mapping;
- target-set comparison;
- invitation normalization and state rules; and
- membership ownership transition decisions.

### Kernel tests

- ledger and Group membership transactions;
- repeated grants and revocations;
- multiple entitlements supporting one membership;
- manual membership preservation;
- invitation claim concurrency;
- entitlement and event database uniqueness; and
- cache metadata on purchaser-specific render arrays.

### Functional tests

- new-user and existing-user invitation journeys;
- blocked account and wrong-account behavior;
- purchaser-only cancellation and tier changes;
- two purchasers with identical roles cannot see each other's data;
- native VIP registrant routes cannot bypass policy; and
- permission boundaries for purchaser, learner, entitlement administrator, and
  offer administrator.

### Commerce/PayPal integration tests on staging

- partial and full lifetime payments;
- recurring base and VIP activation;
- webhook duplicates, races, failures, and retries;
- missed webhook recovery through reconciliation;
- suspension, expiration, cancellation with paid-through access, and recovery;
- guarantee refund success, failure, retry, and double-submit behavior;
- tier upgrade/downgrade approval, abandonment, and renewal boundary;
- remote plan mismatch and wrong-environment behavior;
- target bundle and VIP hub changes; and
- membership removal verified through both Group membership and LMS `view` and
  `take` access checks.

## Deployment sequence

1. Take a database backup and preserve current entitlement, membership, Group
   relationship, webhook event, invitation, plan-change, and booking tables.
2. Deploy the code fixes with schema/update hooks only where storage changes are
   required.
3. Run database updates and rebuild caches.
4. Run a read-only entitlement/membership ownership report.
5. Manually classify ambiguous existing `membership_created = 0` rows.
6. Apply a reviewed repair list through an idempotent Drush command or update
   routine with dry-run output. Do not use a blanket SQL update.
7. Run reconciliation.
8. Verify cancelled, expired, suspended, active, lifetime, recurring, base, and
   VIP examples individually.
9. Verify LMS access with actual learner accounts, not UID 1 or an administrator.
10. Run the full staging test matrix before enabling live checkout or webhooks.
11. Monitor failed webhook events, refund recovery, plan mismatches, unexpected
    memberships, and access after cancellation.

## Required repository checks

Run the applicable checks after implementation:

```bash
git diff --check
find web/modules/custom/commerce_lms_entitlements -name '*.php' -print0 \
  | xargs -0 -n1 php -l
composer validate --no-check-publish
```

Also run Drupal coding standards, PHPStan, and PHPUnit when installed. This
review environment did not contain PHPCS, PHPStan, PHPUnit, Ruby, or a
`composer.lock`, so those checks and `composer audit --locked` could not be
completed here.

## Review references

- Drupal secure coding: https://www.drupal.org/docs/administering-a-drupal-site/security-in-drupal/writing-secure-code-for-drupal
- Drupal cache contexts: https://www.drupal.org/docs/develop/drupal-apis/cache-api/cache-contexts
- Drupal render-array cacheability: https://www.drupal.org/docs/drupal-apis/render-api/cacheability-of-render-arrays
- Drupal roles and restricted permissions: https://www.drupal.org/docs/roles-and-permissions

The Drupal MCP source index was also used to confirm core's authentication
sequence, `#plain_text` rendering practice, restricted administrative
permissions, and Commerce's aggregate `Order::isPaid()` API.
