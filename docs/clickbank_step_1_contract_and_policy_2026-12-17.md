# ClickBank step 1: evidence contract and access policy

## Status

Step 1 of the [recurring subscription plan](clickbank_recurring_subscription_plan_2026-12-17.md)
is in progress. Public API research, the fixture intake contract, and an isolated
coverage evaluator are prepared. The user has confirmed all four access-policy
decisions. Seller setup and a successful staging preflight have now been supplied
by the user. Staging is at schema `10020`, lacks `cancellation_requested`, and
does not expose the new coverage-policy class. Actual provider evidence is still
missing: no test purchase, renewal,
refund, or INS delivery has run, and annual billing is awaiting ClickBank.
No provider fixtures have been supplied or captured in this checkout.
Do not mark step 1 complete or implement recurring access transitions until its
policy and identity/coverage evidence gates are resolved.

Purchaser-first setup after verified payment is already approved. Keep that
decision: new supported sales must not depend on pre-checkout learner emails.
Policy work here applies to ClickBank. The PayPal session owns changes to PayPal
billing behavior and shares the account-setup requirements separately.

## Seller setup supplied by the user

These are user-reported account settings, not API captures or verified deployment
state. They are also recorded separately from fixtures in the manifest.

- Seller nickname: `equipcath`; payee approved and linked, Customer Support
  information saved, Flexible Refunds enabled.
- `LIFETIME`: saved draft, not submitted for approval; one-time digital Website
  Membership, USD 397, 40% commission, 45-day refund period.
  Pay link: `https://equipcath.pay.clickbank.net/?cbitems=LIFETIME`.
- `MONTHLY`: saved draft, not submitted for approval; recurring digital Website
  Membership, USD 19/month, no trial, unlimited duration; 40% initial and renewal
  commissions; 45-day refund periods for initial and renewal payments.
  Pay link: `https://equipcath.pay.clickbank.net/?cbitems=MONTHLY`.
- `ANNUAL`: planned, not created; USD 197 every 12 months. Annual billing is not
  enabled on this seller account; the user has an open ClickBank support ticket.
  This is a blocked future product, not an enabled checkout choice.
- Both draft products use pitch page
  `https://suchimyjak.com/content/attention-catholic-parents-teens` and thank-you
  page `https://suchimyjak.com/afdjfa3-fanlknk-54nklfh2-fnmbjnlhan9`.
- Integration test site: `https://staging.suchimyjak.com`.
- The user can run Drush commands there and paste sanitized output. The
  [read-only staging preflight](clickbank_staging_preflight_2026-12-17.md) completed
  successfully in user-supplied output: Drupal 10.6.23, PHP 8.4.29, all required
  modules and checked tables present. Its deployment/settings gaps and next
  read-only command are recorded there.
- No test card has been generated. No sale, rebill, or refund tests have run.
  INS/webhook is not configured. API-key/read-permission readiness is not yet
  established. No credentials were supplied or requested in chat.

The supplied pitch/thank-you/staging pages could not be inspected through the
web browsing tool. In local code the informational return route is
`/courses/clickbank/thanks`; no mapping from the supplied opaque thank-you path
to that route was verified. The thank-you page is separate from the POST INS
endpoint `/commerce-lms-entitlements/clickbank/ins` and must not grant access or
claim that unimplemented purchaser/learner emails have already been sent.
Keep the supplied URLs recorded as-is until deployed routing and page content
are checked; a URL difference alone does not establish an error.

The present pilot still expects a pre-checkout learner intent, a singleton
lifetime SKU, and lifetime-only fulfillment; it rejects recurring line items
and recurring lifecycle events. The new coverage evaluator is unconnected.
Do not enable this pilot on the real seller account expecting the approved
purchaser-first monthly flow to work. Capturing test-order evidence and proving
end-to-end site membership are separate stages.

Annual enablement does not block lifetime/monthly evidence collection. Keep
annual product creation and acceptance explicitly deferred until ClickBank
enables it; do not substitute a quarterly or fixed-day product and label it
annual. The user-reported 45-day ClickBank refund setting remains distinct from
the site's PayPal guarantee. Flexible Refunds makes full-versus-partial return
evidence important; the recurring partial-return access rule is already approved.

## Provider evidence findings

| Evidence | Established by public documentation | Still needs a seller-account example |
| --- | --- | --- |
| Orders | Receipt lookup, transaction list, and line-item data; status check uses the initial purchase receipt | JSON wrappers/types; renewal-to-initial-purchase correlation; transaction uniqueness and refund linkage |
| Subscription status check | Inactive/missing/unauthorized cases can all produce 403 | Distinguish cancellation, reversal, permission failure, and nonexistent receipt with corroborating data |
| INS | Separate sale, rebill, cancellation, reinstatement, failed-authorization, and reversal event families | Vendor-role payloads for each supported event; corresponding independently fetched state |
| Product | Products API describes pricing, recurring frequency/duration/trial data, and approval status | Approved monthly/annual product responses and how initial versus rebill prices are represented |
| Subscription reporting | Analytics and seller reporting expose subscription data beyond transaction history | Exact response shape and update timing; reliable coverage meaning after failures, cancellation, and refund |

Orders documentation supports the initial-receipt status check but not a general
rule that its 403 response means access should be revoked. An upcoming billing
date is also not evidence that a payment succeeded. Retain independent payment
verification. [Orders API](https://support.clickbank.com/en/articles/10535407-orders-api)

The Analytics API is a candidate subscription-state source. Its documented
result includes `receipt`, `status`, `nextPaymentDate`, `subCancelDate`,
`subEndDate`, and payment counts. It also documents data freshness and timezone
limitations. Those fields require validation against transaction history; none
is accepted here as a paid-through contract. Capture its freshness/status along
with subscription examples. [Analytics API](https://support.clickbank.com/en/articles/10535402-analytics-api)

The seller subscription report lists End of Service Date and billing failure
information; compare those with API data during evidence collection. A manual
report may help establish semantics but is not yet an automated runtime source.
[Subscription reporting](https://support.clickbank.com/en/articles/10535314-subscription-reporting-on-clickbank)

Orders Read alone does not establish access to Products or Analytics. Confirm
the seller's available API permissions before selecting an additional read-only
source. The older Analytics guide still mentions developer/clerk keys; the newer
key guide says developer keys are no longer required. Verify the current account
authentication contract rather than copying legacy examples or requesting
credentials in chat. [API keys](https://support.clickbank.com/en/articles/10535395-how-to-create-clickbank-api-keys),
[Products API](https://support.clickbank.com/en/articles/10535408-products-api)

Annual billing is documented as account-controlled. Confirm enablement before
an annual acceptance purchase. Calendar/date behavior must be proven for the
configured product; do not invent fixed 30/365-day coverage or infer a parent
receipt by removing a suffix. [Recurring products](https://support.clickbank.com/en/articles/10535175-selling-recurring-products)

## User policy decisions

All four access rules below are approved by the user, including reinstatement
after the paid-period examples were explained.

| Decision | Selected rule or pending proposal | Status |
| --- | --- | --- |
| Cancellation / failed collection | Keep access until last verified paid period ends; no added grace | Approved |
| Full refund / chargeback | Remove only the affected payment's coverage; retain other verified paid coverage | Approved |
| Partial refund | Retain current paid access and flag staff review | Approved |
| Reinstatement | Use remaining verified paid time, or wait for a successful new payment covering the present time | Approved |
| Seller readiness | Lifetime/monthly drafts exist; annual pending; staging supplied; no tests or INS setup | User report recorded; provider evidence pending |

A full return must link to a specific verified payment before changing coverage.
For example, returning June's payment does not erase a separately verified July
payment. A partial return neither extends nor truncates the purchased interval
automatically; it preserves that interval and creates a visible review case.
Manual memberships and access supported by another eligible entitlement remain
protected. The existing lifetime reversal rule remains terminal unless scope
is explicitly changed.

Reinstatement example: paid through June 30 and reinstated June 20 means paid
coverage still includes today. Reinstatement on July 3 after that coverage has
ended does not itself prove that July was paid. The approved rule requires
a verified payment covering July 3 before granting access again.

## Implemented policy slice

`ClickBankCoveragePolicy::evaluate()` evaluates a normalized, independently
verified payment history for one canonical subscription. It is not wired into
checkout, event workers, invitations, reconciliation, or membership operations.
No provider response adapter, service registration, schema update, or live
behavior change is included in this slice.

The internal input records carry a subscription identity, unique payment
identity, explicit verification, service start/end timestamps, and reconciled
payment state. These names are internal contract choices, not asserted ClickBank
JSON fields. Each payment occurs once; duplicate/conflicting states, unknown
states, wrong subscription identity, and invalid/unverified intervals throw a
review exception rather than authorize access. A future adapter must prove
those facts from the outstanding fixtures before passing records here.

The result reports current paid coverage, its continuous end boundary, and
whether a partial return needs staff review. It removes fully reversed payments
from coverage while preserving other paid intervals. It joins adjacent or
overlapping verified periods but never bridges a gap or adds grace. Future paid
time alone does not grant current access. Partial returns preserve their paid
interval and request review. Cancellation, failure, and reinstatement cannot
create a new paid period. An explicit learner assignment remains a separate
requirement before any course grant.

Repository checks:

```bash
php -l web/modules/custom/commerce_lms_entitlements/src/ClickBankCoveragePolicy.php
php -l web/modules/custom/commerce_lms_entitlements/tests/check-clickbank-coverage-policy.php
php web/modules/custom/commerce_lms_entitlements/tests/check-clickbank-coverage-policy.php
composer validate --no-check-publish
git diff --check
```

Both PHP files passed lint and all 31 standalone synthetic coverage checks
passed. These include exact expiry, recovery after a gap, future/adjacent/
overlapping periods, historic full refunds with newer payments, partial returns,
chargebacks, and malformed/conflicting evidence. This is not a PHPUnit run or
a provider/Drupal integration test. The JSON inventory and local document links
were also validated. No YAML was changed.

Cancellation, a payment return, and learner assignment remain separate facts.
ClickBank's policy distinguishes cancelling future charges from returning a
payment. These choices define site access; they do not change provider policy
or issue a refund/cancellation. [ClickBank policy](https://support.clickbank.com/en/articles/10535349-clickbank-s-return-and-subscription-cancellation-policy)

## Fixture intake and coverage contract

The module's [fixture directory](../web/modules/custom/commerce_lms_entitlements/tests/fixtures/clickbank/README.md)
contains a machine-readable inventory of missing evidence, not fabricated
provider responses. For each captured case, record the endpoint/request shape
without credentials, response status and relevant pagination/freshness headers,
capture time, product settings, and the matching INS payload if available.
Use consistently pseudonymized test identifiers across all related records.

The contract to establish is:

1. **Identity:** provider/vendor + canonical subscription identity + unique
   payment identity. Show initial and renewal transactions referring to the same
   subscription without relying on buyer email or assumed receipt formatting.
2. **Commercial terms:** exact product/SKU, monthly/annual cadence, quantity one,
   expected price/currency, trial/duration settings, and approved offer mapping.
3. **Payment evidence:** successful initial/renewal payment, or a reversal linked
   to its affected payment. A notification, scheduled date, or total payment
   count alone is insufficient for a new grant.
4. **Coverage:** a justified start/end interval and timezone, including month-end,
   leap-day, failed retry, cancellation, and reinstatement behavior. Identify the
   exact source fields and transformation, then verify them against test results.
5. **Ordering/freshness:** ordering or version evidence for current subscription
   state; what happens when INS and APIs disagree or reports lag. Unknown facts
   must produce visible review and cannot extend verified coverage.

Public documentation examples can inform contract questions but do not count as
account fixtures. Synthetic test cases may later exercise approved internal
policy; label them separately from captured provider evidence. A test-only sample
does not establish that the same wire contract holds for live events.

## Exit criteria and next action

Step 1 completes when the user's policy answers are recorded; actual sanitized
examples establish subscription/payment correlation and verified coverage;
supported response shapes and permissions are documented; and unresolved cases
have explicit review outcomes. If a scenario cannot be reproduced in test mode,
obtain a supported documented contract or provider clarification and record its
limits rather than marking a capture passed.

Next, using `staging.suchimyjak.com` for the integration work:

1. Establish staging bootstrap, installed code/configuration, and private API
   read permissions. Bootstrap has passed in user-supplied output; the reported
   schema/deployed-class gaps and absent private settings remain unresolved.
   Inspect pending updates with the preflight guide's read-only command first.
   No staging shell or authenticated seller-account connection is available to
   this agent; distinguish user-supplied results from commands executed here.
2. Generate ClickBank test card data for `equipcath` through Vendor Settings →
   My Site → Testing Your Products. ClickBank documents test-card purchases
   before product approval; draft status alone does not require waiting for
   approval to test. Keep the card data out of chat, logs, and fixtures.
   [Test-payment guide](https://support.clickbank.com/en/articles/10535166-how-do-i-test-a-payment-link)
3. Prepare a staging evidence-capture path for recurring INS before expecting
   notifications from tests. The existing lifetime receiver is not a general
   recurring recorder. Verify delivery readiness without turning on production
   fulfillment or promising parent/learner emails.
4. Run lifetime/monthly test purchases and retain sanitized order/product/
   subscription responses and the corresponding notification evidence. Test
   renewal, cancellation, and returns through supported test facilities; record
   any provider limitation rather than fabricate a successful case. A test order
   can establish provider behavior even before site membership setup is built.
5. Complete the identity/coverage contract for monthly. Keep annual fixtures
   blocked until enabled and tested; an eventual monthly implementation may
   progress with annual disabled rather than treating annual acceptance as done.

The access-policy answers and seller setup are recorded. The next external
dependency is staging/test-provider evidence, not another policy decision.
Do not run a purchase, cancellation, refund, or live API mutation merely to fill
this inventory without the corresponding task authorization.

There is no database update or runtime integration in this slice. Rollback is
removal of the unreferenced evaluator, standalone checks, and preparation
documents/inventory; no existing table or financial record changes. Existing
runtime behavior and disabled defaults remain unchanged. PHPUnit/PHPCS and a
bootstrapped site are absent here; no real purchase or course-access test ran.
