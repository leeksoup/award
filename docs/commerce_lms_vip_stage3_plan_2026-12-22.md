# Stage 3: VIP refund cleanup and Lifetime checkout details

Last updated: 2026-12-22 00:29:35 CST (America/Chicago).

Status: implemented locally; staging acceptance pending. See
`commerce_lms_vip_stage3_implementation_2026-12-22.md` for deployment and checks.

## Starting point

- Stage 1 commits `1686f64` and `f87f6c7` passed staging checkbox/coupon testing.
  The user confirmed monthly and annual VIP prices, course access, and booking.
  Production deployment of Stage 1 is intended but has not been confirmed.
- Monthly/annual without VIP and the discounted lifetime purchase also passed
  staging testing. Lifetime now maps the VIP Hub Course/Class, and the user
  confirmed VIP access and booking after reconciliation.
- There are no actual production lifetime sales. No historical-sales backfill
  is needed. Keep the Lifetime VIP mapping staging-only until this stage passes.
- Explicit Course/Class mappings remain the enrollment mechanism. Automatic
  inclusion of all new courses or exclusion of test courses is separate work.

## A. Preserve bookings while supported VIP access remains

Current `EntitlementManager::revokeBenefit()` revokes the purchase's membership
support, then preserves bookings only if another active entitlement has
`vip_active = 1`. A lifetime VIP Hub mapping grants the membership under `base`,
without setting that flag. A refund of another purchase can therefore remove
bookings even though the learner retains legitimate VIP access. Cancelled but
still paid-through subscriptions and manual VIP memberships need coverage too.

1. Replace the narrow `other_vip` flag query with a shared remaining-access
   decision after ownership-aware membership revocation. Reuse the existing
   `VipGroupAccessChecker` used by booking authorization so cleanup and booking
   agree on configured VIP Hub membership. Refresh membership/entity caches
   where necessary; do not evaluate a cached pre-revocation membership.
2. Preserve membership provenance and other entitlement support through
   `EntitlementMembershipManager`. Do not relabel lifetime `base` ledger rows as
   recurring VIP, set `vip_active` just to satisfy the old query, or remove manual
   memberships. Paid-through ordinary cancellations must retain their access.
3. Preserve bookings if the learner still has legitimate VIP access after the
   affected purchase's support is removed. Remove module-managed bookings and
   registrants only when VIP access is actually gone. An unrelated course mapping
   must not count as a VIP Hub membership. Test course-only/class-only manual
   memberships according to the existing booking checker's semantics.
4. Review stale ledger cases: refunded, pending-refund, expired, and revoked
   purchases must not be treated as surviving support solely because of an old
   active row or stale cached Group object. Use existing revocation/reconciliation
   paths to settle affected membership state; do not grant access during cleanup.
   If this exposes a separate ownership defect, document it rather than silently
   broadening the refund flow into a new enrollment policy.
5. Cover guarantee refund, VIP tier removal, expiry, and repeated cron cleanup.
   Inspect target-removal reconciliation as well: removing the last VIP Hub
   mapping must not leave managed bookings indefinitely after access disappears.
6. Preserve financial reservations, refund idempotency, native registrant guards,
   capacity and booking limits. Do not add remote requests inside database
   transactions or issue refunds from reconciliation. Review concurrent changes
   for one learner so one purchase's cleanup cannot delete another purchase's
   supported bookings; retain existing locks and test the relevant interleavings.

## B. Show Lifetime price and benefit details

Extend the existing offer-disclosure pane to handle Lifetime before entering its
recurring campaign resolver. Keep its plugin ID stable, with a general **Offer
details** label. Lifetime visibility must not depend on a coupon. Lifetime
validation must skip subscription plan selection while retaining its normal
payment and fully-paid-order checks.

- Show the Lifetime offer's name and actual current one-time checkout total,
  formatted through Commerce's currency formatter, with or without the coupon.
  Do not show renewal or subscription-plan language.
- Add an optional per-offer course-benefit description, defaulting to a generic
  description for old offers. Configure the Equipped Lifetime clause as
  **all Equipped bundle courses, future course additions**. Compose the VIP
  clause only when its validated mapping matches the configured VIP Hub
  Course/Class pair. This avoids hard-coded offer IDs and avoids advertising VIP
  on a lifetime offer that does not include it.
- The resulting Equipped text must be exactly:

  > One-time payment. Includes all Equipped bundle courses, future course additions, and VIP live sessions.

- Keep copy plain text/translatable and escape configured text. The description
  does not grant access or change target-selection rules. Do not add the
  explanation about how long Equipped operates to the customer-facing copy.
- Keep the recurring campaign pane's pricing/terms behavior intact. New injected
  services must remain compatible with Drupal's dependency serialization; include
  a cached-form regression after the Stage 1 failure.

## Tests and acceptance

| Scenario | Expected result |
| --- | --- |
| Refund recurring VIP; same learner has Lifetime Hub mapping | Keep Lifetime courses, VIP membership, and existing booking |
| Refund Lifetime; same learner has recurring VIP | Revoke only Lifetime-owned access; retain VIP and booking |
| Refund one of two Lifetime purchases with Hub mapping | Keep access/booking supported by the other purchase |
| Refund last VIP-supporting purchase | Revoke owned VIP access, remove managed booking, deny new booking |
| Manual Hub membership remains | Preserve manual access and booking |
| Ordinary recurring cancellation with paid time left | Preserve access/booking through its existing paid-through period |
| Remove last VIP tier or Hub mapping; expire last access | Remove unsupported managed booking; preserve unrelated course access |
| Retry cleanup/reconciliation or fail partway through | Safe retry, no duplicate removal, no extra refund |
| Remaining membership is stale or backed only by a refunded purchase | Do not preserve bookings on that evidence alone |
| Lifetime checkout with/without coupon and Hub mapping | Correct total, conditional VIP text, no recurring plan validation |

Use unit/kernel tests for ownership, cleanup decisions, actual registrant policy
calls, membership cache freshness, and disclosure. Include existing subscription,
membership, lifetime payment, financial-lock, booking, campaign, invitation, and
checkout-cache suites. Retest learner invitation versus existing-account access.

Repository checks: diff checks, PHP lint, YAML/schema parsing when changed,
Composer validation, and available PHPUnit/PHPCS. Report unavailable checks.
Do not claim production or sandbox results from repository tests.

On staging use disposable paid sandbox purchases belonging to the same learner
to test overlap, then a separate learner for the last-access refund case. Verify
that the booking row/registrant and actual access agree after each operation.
Verify one-time price/copy before paying and the recorded refund afterward. With
only one session available, book/cancel/rebook is sufficient for that operation;
do not report a session-switch test as passed. User-confirmed Stage 2 access does
not establish refund cleanup correctness.

## Deployment and rollback

No new Lifetime VIP flag, benefit snapshot, or historical-sales backfill is in
scope. The optional description requires config schema/export support and a
backward-compatible default. Inspect whether any update hook is actually needed;
highest observed hook is 10021, so recheck before allocating another number.

Deliver a focused implementation commit and patch with copyable repository and
staging checks. Back up the database/config, deploy to staging, rebuild caches,
and place/verify **Offer details** in the active checkout flow. Import only the
intended offer description/config changes; preserve each site's live/sandbox
gateway and plan mappings. Do not enable the production coupon without its live
plan setup. No PayPal billing changes are planned; consult the environment's
PayPal MCP if that scope changes during implementation.

After staging acceptance, deploy code before enabling the Lifetime VIP mapping
and description on production. Record production deployment separately from
user authorization to deploy. To roll back code, rebuild caches and pause new
Lifetime VIP sales if necessary; do not silently remove benefits from purchases
already made. Mapping rollback and reconciliation can remove memberships, so
review affected access and bookings first. Reverting code does not reverse
payments or refunds.
