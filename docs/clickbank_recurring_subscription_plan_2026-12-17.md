# ClickBank monthly and annual subscriptions — plan and PayPal review

Date: 2026-12-17. Planning only; no runtime or configuration change.

## Goal and current scope

Add ClickBank monthly and annual course subscriptions while preserving existing
PayPal subscriptions and the ClickBank lifetime pilot. Share learner resolution,
invitations, and membership ownership; keep each provider's billing authority,
identifiers, refund rules, and customer support separate.

This core plan covers paid base subscriptions, one product at quantity one.
VIP and introductory coupon parity were presented to the user as an optional
scope question; no answer had arrived when this draft was written. They remain
undecided, not implicitly approved or rejected. Trials, proration, changing
cadence, and provider transfers require separate scope decisions.

### Purchaser and learner association

The user requires the parent/purchaser's email to be associated with the learner
for site updates and membership management, including a site invitation for a
new purchaser. Apply this requirement to the ClickBank lifetime path as well as
monthly and annual purchases. It is an explicit addition to the original
learner-only pilot. Whether the purchaser also receives course access is a
pending user preference; do not infer that right from being the buyer.

Current code already stores `buyer_email` on the ClickBank purchase and links
that purchase to an entitlement containing `learner_email`. However, it sets
`purchaser_uid = 0` and only resolves/invites the learner. The existing learner
claim path establishes purchaser ownership for a matching anonymous Commerce
order, but ClickBank has no Commerce order and does not use that linkage.
Stored emails therefore do not currently produce a parent account or parent
membership-management experience.

After independent payment verification, persist the verified purchaser email,
the pre-checkout learner selection, and their purchase/subscription relationship.
Keep this relationship separate from either person's email so account email
changes and repeat purchases do not lose the association. Support one purchaser
buying for multiple learners and retain the specific purchase behind each link.
The buyer/learner link identifies the purchasing relationship; it does not by
itself establish guardianship or permission to see learner progress.

Send the purchaser a role-specific site invitation to claim their purchase and
linked learner, and the new learner a separate invitation to claim course access.
Existing accounts authenticate normally rather than receive another account.
The purchaser claim verifies control of the verified buyer email and assigns
purchaser ownership without setting `learner_uid` to the purchaser. The current
learner claim routine cannot simply be reused unchanged for that purpose.
When buyer and learner emails are the same, use one account and a combined claim
that records both roles, without duplicate invitations or memberships.

Purchaser messages cover the linked learner's course/membership updates and
purchase status. Learner messages cover access and learning. Specify the exact
parent update types and any progress visibility before implementing the account
screen. Membership management must continue to use provider-specific billing
actions; a site account alone does not add a ClickBank cancellation/refund API.
Renewals update the same relationship and do not send another signup invitation.
Refund or expiry changes course eligibility while preserving purchase history.

Add tests for separate parent/learner emails, same-person checkout, existing
accounts, one parent with multiple learners, repeated events, separate email
delivery failures/retries, and claim links that cannot exchange the two roles.
Confirm that the parent sees only their own purchases/linked learners and that
any parent course access matches the eventual scope decision.

## Existing PayPal implementation reviewed

Reviewed `commerce_lms_entitlements/README.md`, its `docs/ARCHITECTURE.md` and
`docs/VIP.md`, and these files under the module's `src` directory:

- `Entity/LmsOffer.php`, `PayPalPlanCatalog.php`, the campaign and plan selection
  code: explicit monthly/quarterly/annual cadence, separate sandbox/live
  mappings, base/VIP variants and introductory campaign plans.
- `Controller/PayPalWebhookController.php`, `Plugin/QueueWorker/PayPalWebhookWorker.php`
  and `EntitlementManager.php`: verified events, durable queue handling,
  remote-state validation, checkout correlation, and reconciliation.
- `CancellationManager.php`, `FinancialTransitionLock.php`, `PlanChangeManager.php`
  and `Form/CancelEntitlementForm.php`: ownership checks, reservations before
  remote financial operations, cancellation, guarantee refunds, and VIP revision.
- `SubscriptionAccessPolicy.php`, `EntitlementMembershipManager.php`, invitation
  and grant methods, and `Controller/EntitlementController.php`: access and
  membership ownership, identity checks, and customer operations.
- Existing webhook, reconciliation, access-policy, membership, invitation, and
  lifetime-payment tests. These were read, not executed in this environment.

### Comparison and reuse boundaries

| Concern | Existing PayPal behavior in local code | ClickBank plan |
| --- | --- | --- |
| Monthly/annual selection | Offer cadence and environment-specific plan mappings; catalog checks price/currency/frequency | Map approved ClickBank products to cadence, offer, and expected commercial terms; validate independently |
| Purchase authority | Commerce order plus PayPal subscription; checkout bound to a sealed cart | Initial receipt plus durable learner intent; no fabricated Commerce order or PayPal ID |
| Activation | Validated remote subscription state; browser approval and webhook recovery share finalization | Verified initial payment and durable subscription identity before invitation or access |
| Renewal | Verified webhook triggers remote refresh; cron polls linked subscriptions | Persist each verified payment and reconcile every known nonterminal subscription |
| Cancellation | Owner-only request; retain last accepted deadline if remote cancellation omits it | Provider-specific customer support path; paid-through access from verified coverage |
| Failed payment | Current remote status drives local state; suspended/expired states revoke | Separate failed attempt from paid coverage; do not infer a purchased period from retry scheduling |
| Refund | Site-initiated 40-day guarantee reserves intent, revokes, and refunds recorded initial capture | ClickBank policy and provider-verified reversals; do not call PayPal refund/cancel services |
| Concurrent events | Locked decisions and durable financial reservations | Serialize by canonical ClickBank subscription, including initial sale/rebill/reversal races |
| Queue failure | Event storage and queue creation share a transaction with the default database backend | Close the existing ClickBank enqueue gap and add recovery for saved events without queue items |
| Course access | Invitations and owned Class memberships; overlapping entitlements protect shared access | Reuse these rules and test overlapping ClickBank/PayPal purchases |
| VIP/coupons | PayPal-specific catalog, campaign, approval, and revision logic | Optional scope; never infer parity merely from shared offer flags |

### PayPal limitations to include in acceptance testing

The current PayPal worker fetches subscription details and applies the shared
policy for accepted subscription/payment events. It does not separately apply
refund/reversal-specific access decisions. The policy validates identity, plan,
state, and tier changes, but does not inspect failed-payment counts or refunds.
Therefore a provider-side refund or failed collection that leaves the remote
subscription `ACTIVE` is not demonstrated to remove access. Existing guarantee
tests cover the site's own refund path; that is different from an external
refund. Add explicit acceptance scenarios and establish intended behavior before
claiming provider parity. This is a review finding, not a claim that a particular
live PayPal refund necessarily leaves the subscription active.

`applyRemoteSubscription()` stores the remote next billing time in
`access_through`. Do not assume that a future scheduled collection date proves
that the intervening period was paid. Retain existing PayPal behavior during the
ClickBank change, and assess any PayPal policy correction separately with tests.

## External prerequisites and evidence gaps

1. **Annual billing requires account enablement.** ClickBank documents annual
   billing as admin-controlled. Confirm it is enabled for this seller before
   promising the annual product. Its documented calendar adjustments also mean
   monthly/annual periods must not be implemented as fixed 30/365-day additions.
   See [Selling Recurring Products](https://support.clickbank.com/en/articles/10535175-selling-recurring-products).
2. **Prove subscription identity and coverage from actual responses.** Collect
   sanitized initial sale, renewal, cancellation, reversal, and failed-collection
   examples. Establish how later transactions reference the initial purchase,
   and which supported API/report supplies period boundaries and current state.
   Do not infer a parent receipt from an undocumented suffix or require a fresh
   24-hour checkout intent on every renewal.
3. **An active check alone is insufficient.** The documented Orders API supports
   a subscription status check using the initial receipt. Its 403 result can
   also mean missing data or insufficient permissions; it is not sufficient
   evidence of a refund. The published order schema does not establish a
   PayPal-equivalent paid-through field. Resolve this contract before implementing
   automatic paid-through extension or expiry calculations. See
   [Orders API](https://support.clickbank.com/en/articles/10535407-orders-api).
4. **Cancellation is distinct from a return.** ClickBank cancellation stops future
   billing without itself refunding a payment. Use its cancellation/support
   process for guest purchasers unless a separately designed authenticated site
   workflow is approved. See [return and cancellation policy](https://support.clickbank.com/en/articles/10535349-clickbank-s-return-and-subscription-cancellation-policy)
   and [customer cancellation guide](https://support.clickbank.com/en/articles/10534997-how-do-i-cancel-a-subscription-for-a-purchase-made-through-clickbank).
5. **Provider retries are not paid access.** ClickBank documents collection retries
   and eventual cancellation. Use that as billing context, not an automatic
   extension of the learner's entitlement. The grace-period policy remains a
   business decision. See the recurring-products guide above.

## Implementation sequence

### 1. Establish fixtures and access policy

Resolve initial/renewal correlation and verified service-period evidence first.
Record policies for failed collections, reinstatement, partial refunds, and
refunds of older periods while a newer payment exists. Distinguish automatic
provider actions from site access policy. Unknown or contradictory records go
to visible review and cannot extend access.

Proposed default: retain already verified coverage on cancellation or collection
failure, expire at its deadline, and restore only upon verified payment covering
the current period. Do not grant free retry grace by default. Refund/chargeback
handling must account for the affected payment and any remaining coverage;
approval of that rule is required before implementation. Preserve the lifetime
pilot's terminal reversal behavior.

### 2. Add product mappings and durable subscription storage

Replace the singleton checkout choice with explicit lifetime/monthly/annual
product mappings and selection. Each mapping records provider, SKU, offer,
cadence, expected initial/renewal terms, and enablement; persist the selected
mapping and terms in the checkout intent so a later configuration edit cannot
silently change a purchased contract.

Add a canonical ClickBank subscription record and a deduplicated transaction
ledger linked to it. Store original receipt, verified subsequent payment IDs,
selected offer/learner, paid periods, state, verification timestamps, and review
reasons. Key uniqueness with the vendor and appropriate provider identity.
Associate one entitlement with the subscription rather than creating another
invitation and entitlement on every renewal.

Preserve current receipt, entitlement, invitation, and membership IDs. Existing
lifetime rows remain lifetime purchases. At review time the highest module
update was `10021`, so the next candidate is `10022`; recheck immediately before
implementation. Use an idempotent update, additive storage, and disabled defaults.

### 3. Extend verification and event recovery

The current decoder rejects renewal/cancellation events and the manager rejects
recurring line items. Add supported recurring event handling deliberately.
ClickBank documents `BILL`, `CANCEL-REBILL`, `UNCANCEL-REBILL`, failed-authorization
notifications, and corresponding test lifecycle events. Reconcile authoritative
state before changing access; a cancellation reversal alone is not proof of a
new payment. Unsupported product changes need visible review. See
[INS documentation](https://support.clickbank.com/en/articles/10535147-instant-notification-service-ins).

Fix the enqueue gap described in the
[checkout review](clickbank_checkout_review_2026-12-17.md). Test thrown and false
queue results, duplicate delivery, and process crashes. Add recovery scanning for
saved unprocessed events, including when a queue backend cannot share the event
transaction. Normalize only response shapes backed by fixtures; cover the
singleton seller-variable case if observed.

### 4. Share access operations with explicit provider boundaries

Introduce a narrow verified ClickBank recurring transition path using the
existing learner and membership services. Generalize private helpers only as
needed; do not route ClickBank records through PayPal remote validation.

Use locks and fresh ledger reads so a delayed sale or stale reconciliation
cannot override a newer reversal or extend access incorrectly. Ensure expiry
checks apply to invitations, claims, grants, and membership reconciliation,
including the interval before cron removes expired memberships. Maintain Group
access enforcement and protected manual/overlapping memberships.

Guard customer operations by provider. PayPal cancellation, guarantee, tier
revision, campaign, and checkout code remain PayPal-specific. ClickBank currently
creates guest purchaser records (`purchaser_uid = 0`); knowing the learner email
does not authorize financial actions or prove purchaser ownership. Provide a
ClickBank support link and staff visibility without assigning the purchaser's
rights to the learner.

### 5. Reconcile subscriptions and expose operational state

Continue recent-transaction discovery, but also refresh known subscriptions even
when no new payment occurred. An annual subscription cannot rely on a three-day
transaction window to discover cancellation. Reconcile local expiry independently
of API availability, preserve the last verified deadline on outages, and provide
bounded pagination, retries, and a way to recover older missed transactions.

Expose parent and payment receipts, cadence, verified coverage, cancellation,
review reason, last successful verification, and queue failures to staff. Distinguish
checkout enablement from ongoing processing so stopping new sales does not stop
renewal/reversal recovery for existing customers. Never expose secrets in logs.

### 6. Test and deploy incrementally

Add focused policy unit tests and database/kernel tests for sale/renewal identity,
one invitation/entitlement, enqueue recovery, reverse event ordering, outage and
expiry, cancellation/reinstatement, refund effects, wrong product/vendor, both
test gates, and overlapping PayPal/ClickBank/manual access. Include month-end,
leap-day annual, changed mapping, and unchanged-price/cadence regression cases.

Run the existing PayPal webhook, reconciliation, policy, invitation, membership,
catalog, campaign, and checkout tests for every shared-code change. Specifically
test external refunds and failed payments; do not equate a test file's existence
with successful real billing. Optional VIP/coupon scope adds its own test matrix.

Deploy disabled to staging, run updates/config checks, validate both recurring
products through payment, invitation, actual `view`/`take` access, renewal and
expiry, then prove cancellation, failure/recovery, reversal, and missed INS
recovery. Verify affiliate attribution and separate buyer/learner emails. Do not
enable production until fixtures, account prerequisites, and acceptance pass.

Rollback new checkout by disabling recurring sales while keeping reconciliation
and access expiry operational. Preserve the ledger and financial history; do not
delete new tables or roll back to code that cannot interpret existing recurring
records after customers have subscribed. Prefer a forward compatibility fix.

## Verification limits and required API checks

The required Drupal MCP `search_code` verified
`paypal_checkout_subscriptions` and
`commerce_paypal_subscriptions.checkout_sdk_factory` against upstream
`commerce_paypal_subscriptions` branch `1.0.x`, files
`src/Plugin/Commerce/PaymentGateway/CheckoutSubscriptions.php` and
`commerce_paypal_subscriptions.services.yml`. It also confirmed `createItem()`
in Drupal `10.6.x`, `core/lib/Drupal/Core/Queue/QueueInterface.php`.

The PayPal sandbox MCP root returned 404; its `/mcp` endpoint returned
`invalid_token` (missing/invalid access token). No credentials or customer data
were sent. New PayPal API recommendations remain unverified through that MCP;
this plan describes local code and does not change PayPal API behavior. Consult
an authorized environment MCP before implementing changes across that boundary.

The contributed `commerce_paypal` and `commerce_paypal_subscriptions` directories
and `vendor/bin` are absent locally. The README describes two compatibility
patches; current `composer.json` registers only the Commerce 3 checkout-form
patch. Verify installed gateway code and applied patches in a complete checkout
before implementing shared checkout changes; do not assume the README's install
state. Preserve the user's existing Composer edits.

No bootstrapped site or payment-provider account was tested. PHPUnit/PHPCS are
unavailable here. This plan needs no deployment and establishes no successful
purchase, renewal, cancellation, or refund result.
