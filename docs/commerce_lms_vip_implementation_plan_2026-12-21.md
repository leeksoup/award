# VIP checkout and Lifetime implementation plan

Last updated: 2026-12-22 00:50:32 CST (America/Chicago).

Status: Stages 1 and 2 passed user-reported staging checks. Stage 1 production
deployment is intended, not yet confirmed. Stage 3 is implemented locally with
staging acceptance pending; see `commerce_lms_vip_stage3_implementation_2026-12-22.md`.

## Current evidence

- The user confirmed staging purchases for monthly, annual, and lifetime without
  VIP: expected coupon prices, successful payment, active access, and courses.
  Monthly and annual learners were confirmed to have no VIP access.
- Stage 1 fixed optional VIP refresh and its cached-callback failure in commits
  `1686f64` and `f87f6c7`. The user confirmed select VIP, apply coupon, unselect
  VIP, plus monthly and annual VIP sandbox pricing, course access, and booking.
- `VipOrderProcessor` adds recurring VIP charges; `SubscriptionCampaignPane`
  builds the campaign summary from saved order data. Both must use the same
  current selection after a refresh.
- Lifetime offers reject the existing recurring VIP setting, but their ordinary
  Course/Class mappings can include the VIP Hub. Booking access recognizes that
  membership, so a separate Lifetime VIP flag is not needed to grant access.
  Lifetime activation still requires a completed payment and a fully paid order
  through the mapped gateway. Mapping-based VIP does not set `vip_active`, which
  matters to the refund/overlapping-access bookkeeping described below.
- The user confirmed there are no actual production lifetime sales, only one or
  two staging test purchases. No historical-purchaser backfill is required.
- The user confirmed Lifetime VIP Hub access and booking through the staging
  offer mapping after reconciliation. Refund/overlap cleanup remains unverified.
- Production has received core/contrib updates. The user intends to deploy Stage
  1 separately; no completed Stage 1 production deployment has been reported.

## 1. Fix optional recurring VIP refresh first

1. Inspect the active checkout flow, pane ordering, and order summary placement
   on staging. Confirm the UI response when selecting, clearing, and submitting
   VIP with and without the campaign coupon.
2. Add a checkout form refresh on checkbox changes using the applicable Commerce
   and Drupal form APIs. Store the checkbox's submitted boolean, including FALSE,
   before refreshing prices. Avoid validating unrelated unfinished learner or
   address fields during this refresh; retain full validation before payment.
3. Recalculate through Commerce's normal order refresh and existing processors.
   Refresh the totals, campaign disclosure, VIP description, and any affected
   payment presentation together. Do not calculate a second UI-only total.
4. Retain forced VIP campaign behavior and the existing removal/restoration of
   forced selections. Repeated refreshes must not duplicate fees or discounts.
5. Confirm final server-side plan selection and sealed checkout state agree with
   the displayed prices. Preserve existing mismatched-plan and tampering checks.
6. Format the VIP checkbox description consistently, showing the campaign's
   effective introductory/renewal pricing without implying that a full-price
   surcharge is added on top of an already discounted combined amount.

Expected new campaign prices, USD:

| Purchase | Introductory price | Renewal |
| --- | --- | --- |
| Monthly, no VIP | 13.30 for 12 payments | 19.00/month |
| Monthly, VIP | 21.70 for 12 payments | 31.00/month |
| Annual, no VIP | 137.90 for one payment | 197.00/year |
| Annual, VIP | 226.80 for one payment | 324.00/year |

## 2. Configure Lifetime VIP through existing mappings

1. Add the configured VIP Hub Course/Class pair to the Equipped Lifetime offer's
   existing Course/Class mappings on staging. Leave the recurring VIP upgrade
   setting disabled. The existing one-time price and coupon discount remain;
   no additional VIP charge, PayPal subscription, or new benefit flag is needed.
2. Run reconciliation for the existing active staging test purchases, then verify
   VIP Hub access and session booking. This configuration change also applies to
   existing eligible purchases of that offer through normal reconciliation.
   Do not report these checks as passed until their results are supplied.
3. Preserve the verified paid-activation boundary, membership ownership records,
   learner invitations/resolution, and reconciliation. Never grant memberships
   for unpaid, pending, failed, or wrong-gateway lifetime payments.
4. Lifetime means while the operator continues to run Equipped. No fixed expiry
   or recurring renewal is added. Keep the current one-session-per-calendar-month
   booking limit, capacity rules, and native Group access checks.
5. Review any ClickBank mapping that shares the same LMS offer before changing
   its targets: shared offer mappings can affect those entitlements too. Do not
   expand a separate ClickBank offer or change external billing behavior.

## 3. Fix bookkeeping and add Lifetime checkout details

The detailed plan is `commerce_lms_vip_stage3_plan_2026-12-22.md`. The following
scope remains applicable:

1. Correct booking cleanup after cancellation/refund so it recognizes surviving
   access supported by the Lifetime VIP Hub mapping, rather than relying only on
   another entitlement's `vip_active` flag. Preserve legitimate manual membership
   and other paid access; do not treat stale refunded memberships as valid access.
2. Guarantee refunds must revoke purchase-owned course/VIP memberships and
   bookings when no other access supports them. If another active lifetime or
   recurring purchase still supports VIP, retain its memberships and bookings.
   Test both refund directions and repeated cleanup/reconciliation.
3. Show a lifetime summary at checkout with formatted one-time price and the
   following text only when the offer actually includes these benefits:

   > One-time payment. Includes all Equipped bundle courses, future course additions, and VIP live sessions.

   Determine inclusion from the actual configured VIP Hub mapping, not the
   recurring VIP checkbox or a hard-coded lifetime offer ID. Avoid VIP wording on
   offers without that benefit. Preserve explicit Course/Class target mappings;
   automatic course inclusion is a separate topic.

## Existing purchasers and deployment

- No historical production lifetime purchasers exist, so remove the proposed
  backfill command and approval step from scope. The one or two staging test
  purchases can receive mapped access through ordinary reconciliation.
- No new Lifetime VIP flag, benefit snapshot, or related schema change is planned.
  Offer target edits continue to follow the module's existing reconciliation
  behavior rather than freezing membership targets per purchase.
- Inspect existing schema and install hooks during implementation. Highest hook
  currently observed is 10021; if an update hook is needed, recheck and allocate
  the next unused number rather than assuming it remains 10022. Defaults must
  preserve existing behavior and configuration imports.
- Test the mapping on staging and complete the bookkeeping and disclosure work
  before enabling lifetime VIP sales on production. Deploy and test the recurring
  checkout refresh independently. Keep the production campaign
  disabled until its intended purchase paths pass sandbox acceptance. Production
  requires separate live plan mappings and a test-mode gateway must never be
  copied into production offer mappings.

## Validation

Repository checks: PHP lint, diff checks, schema parsing when changed, Composer
validation, and meaningful unit/kernel tests. Add functional checkout coverage
for selecting and clearing VIP, including incomplete unrelated form fields,
coupon removal, repeated refreshes, forced VIP, and final tier/price consistency.

Lifetime tests must cover included/excluded VIP, paid versus unpaid activation,
invitations and existing learners, repeated reconciliation, configuration edits,
overlapping benefits, guarantee refunds and booking revocation. Run existing
payment, campaign, reconciliation, membership, and VIP security suites.

On staging complete monthly and annual sandbox purchases with VIP. Compare
Drupal totals, PayPal introductory/renewal prices, saved entitlement, course
access, and VIP booking eligibility. Recheck no-VIP paths after the refresh fix.
Complete an included-VIP lifetime purchase and refund, including booking access
and revocation. If only one session is available, verify book/cancel/rebook;
report a session-switch test as unavailable rather than passed.

PayPal price changes and remote billing behavior are outside this plan. Consult
the environment-specific PayPal MCP and official references before any such
implementation. Drupal MCP confirmed Commerce checkout AJAX examples on 3.x;
choose the exact refresh implementation after checking the active flow and
version-specific source.

## Rollback

Back up the database and exported configuration before deployment. Reverting
checkout display/refresh changes does not reverse PayPal purchases. For lifetime
VIP, back up the original Course/Class mappings. Removing the VIP Hub mapping
and reconciling can revoke mapped memberships, so review affected purchases and
bookings before rollback. Disable new sales if necessary and preserve already
purchased benefits using ownership-aware reconciliation. No backfill operation
is part of this plan.
