# VIP checkout and Lifetime implementation plan

Status: planning only. No runtime changes are included.

## Current evidence

- The user confirmed staging purchases for monthly, annual, and lifetime without
  VIP: expected coupon prices, successful payment, active access, and courses.
  Monthly and annual learners were confirmed to have no VIP access.
- Optional VIP does not refresh totals or the campaign message when checked.
  `VipUpgradePane` currently saves the selection in `submitPaneForm()` and has
  no AJAX handler. This establishes the missing immediate refresh, but does not
  establish whether final payment selection is incorrect.
- `VipOrderProcessor` adds recurring VIP charges; `SubscriptionCampaignPane`
  builds the campaign summary from saved order data. Both must use the same
  current selection after a refresh.
- Lifetime offers reject the existing recurring VIP setting. Lifetime activation
  requires a completed payment and a fully paid order through the mapped gateway,
  but does not activate VIP. VIP booking access currently uses VIP Hub Group
  memberships; preserve that enforcement and membership provenance.
- Production has received core/contrib updates. The new coupon work remains
  staging work, with recurring VIP paths unverified.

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

## 2. Add included Lifetime VIP and checkout details

1. Add an explicit per-offer **Lifetime includes VIP** configuration flag,
   defaulting to FALSE. Keep it distinct from optional recurring VIP upgrades.
   The intended Equipped lifetime purchase includes VIP at its existing one-time
   price, with the existing coupon discount; no additional VIP charge or payment
   subscription is introduced.
2. Record the included benefit with the purchase so later offer edits do not
   silently rewrite what an already-created purchase includes. Ignore any
   customer-supplied recurring VIP selection on lifetime checkout. Verify the
   existing purchase-sealing/payment boundary before choosing snapshot storage.
3. Activate included VIP only at verified lifetime payment activation. Reuse the
   existing membership grant, learner resolution/invitation, and reconciliation
   paths. Never grant VIP for unpaid, pending, failed, or wrong-gateway payments.
4. Show a lifetime summary at checkout with formatted one-time price and the
   following text only when the offer actually includes these benefits:

   > One-time payment. Includes all Equipped bundle courses, future course additions, and VIP live sessions.

   Avoid VIP wording on lifetime offers without that benefit. Preserve explicit
   Course/Class target mappings; automatic course inclusion is a separate topic.
5. Lifetime means while the operator continues to run Equipped. No fixed expiry
   or recurring renewal is added. Keep the current one-session-per-calendar-month
   booking limit, capacity rules, and native Group access checks.
6. Guarantee refunds must revoke purchase-owned course/VIP access and affected
   bookings while preserving manual memberships and another valid entitlement's
   benefits. Check overlapping recurring and lifetime VIP purchases explicitly.
7. Keep ClickBank lifetime offers unaffected by default. Do not change external
   purchase behavior merely because a Commerce lifetime offer includes VIP.

## Existing purchasers and deployment

- Default: no automatic VIP backfill for existing lifetime purchases. Before
  implementation of any backfill, ask whether historical Equipped purchasers
  should receive VIP and identify the exact offers and eligible records.
- If approved, provide a separate idempotent preview/apply operation limited to
  eligible paid active purchases. Exclude refunded/failed purchases and preserve
  manual memberships. Review its output before applying it.
- Inspect existing schema and install hooks during implementation. Highest hook
  currently observed is 10021; if an update hook is needed, recheck and allocate
  the next unused number rather than assuming it remains 10022. Defaults must
  preserve existing behavior and configuration imports.
- Deploy and test phase 1 separately before phase 2. Keep the production campaign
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
VIP, disable new sales of the affected offer if necessary and preserve already
purchased benefits; do not revert code that ignores those purchases without a
compatible recovery plan. An approved backfill must report changed entitlement
IDs so any correction can use ownership-aware reconciliation.
