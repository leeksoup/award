# One coupon for subscriptions and lifetime — 2026-12-20

## Intended offer and implemented support

The requested coupon discounts the first 12 monthly payments by 30%, or the
first annual payment by 30%, including optional VIP for the same introductory
period. Renewal uses the normal selected-tier price. Lifetime gets a one-time
30% discount. VIP remains a recurring-only feature; lifetime VIP is not added.

The existing `launch_30_vip` campaign is different: it discounts the base
subscription while including VIP free during the introductory period. Its
production diagnostic mapped only monthly/annual offers, and its Commerce
promotion was disabled. Preserve that configuration and its existing PayPal
plans; create a new campaign/promotion for the new optional-VIP terms.

The existing **LMS subscription campaign** promotion offer now has optional
**Eligible lifetime offers** and **Lifetime percentage off** fields. Defaults
leave existing promotions subscription-only. It retains its plugin ID and
existing recurring campaign/PayPal plan selection. Lifetime discounting is
explicitly scoped to selected LMS offer IDs, one item at quantity one, and one
coupon belonging to that exact enabled promotion. The linked campaign must
also be enabled. Other lifetime offers and unrelated products are not included.

Lifetime uses Commerce decimal arithmetic, currency rounding, and its native
price splitter to attach a promotion adjustment to the order item. Positive
payment is retained; this feature does not create free/negative checkouts.
Existing paid-order fulfillment checks, membership authorization, and payment
handling remain authoritative. Promotion configuration stores the fraction
`0.3` for 30%; the admin form displays/accepts `30`.

## 1. Deploy to staging and confirm current prices

Apply the delivery patch to the separate checkout, deploy the module to staging,
and run `drush cr`. No update hook, database change, or configuration import is
required for this extension. The new opt-in settings are stored on Commerce
promotion content entities, not in a new exported configuration entity.

Use this read-only command on staging before entering prices:

```bash
drush php:eval '
$etm = \Drupal::entityTypeManager();
foreach (["monthly", "annual", "lifetime"] as $id) {
  $offer = $etm->getStorage("commerce_lms_offer")->load($id);
  if (!$offer) { echo $id . ": MISSING" . PHP_EOL; continue; }
  $variation = $etm->getStorage("commerce_product_variation")->load($offer->getVariationId());
  $price = $variation ? $variation->getPrice() : NULL;
  $gateway_id = $offer->getPurchaseType() === "recurring" ? $offer->getActivePayPalGatewayId() : $offer->getPaymentGatewayId();
  $gateway = $gateway_id ? $etm->getStorage("commerce_payment_gateway")->load($gateway_id) : NULL;
  echo json_encode([
    "offer" => $id, "variation" => $offer->getVariationId(),
    "price" => $price ? $price->getNumber() : NULL,
    "currency" => $price ? $price->getCurrencyCode() : NULL,
    "vip_enabled" => $offer->isVipEnabled(),
    "vip_surcharge" => $offer->getVipSurchargeNumber(),
    "checkout_environment" => $offer->getPayPalEnvironment(),
    "gateway" => $gateway_id,
    "gateway_mode" => $gateway ? ($gateway->getPluginConfiguration()["mode"] ?? NULL) : NULL,
  ]) . PHP_EOL;
}
'
```

For sandbox tests, recurring offers must use the sandbox checkout environment
and their sandbox gateway; the lifetime offer must select a test-mode Checkout
gateway. Confirm this on staging's LMS offer forms before enabling checkout.
Do not change production's active checkout environment as part of staging setup.

## 2. Create a disabled subscription campaign

Open `/admin/commerce/config/lms-subscription-campaigns/add` on staging.

- Name: **30% Introductory Offer — Optional VIP**.
- Machine name: `intro_30_optional_vip`.
- Enabled: unchecked.
- Campaign behavior: **Introductory discount: preserve the customer-selected tier**.
- Customer-facing terms: **30% off your first 12 monthly payments or first
  annual payment, including an optional VIP upgrade. Renewals after the
  introductory period use the normal price for your selected tier.**

Include monthly with **Introductory payments = 12** and annual with
**Introductory payments = 1**. Configure both base and VIP introductory prices.
VIP introductory price is 70% of the complete base-plus-VIP price, not merely
70% of the surcharge. Leave all PayPal plan IDs blank and save the disabled draft.

The earlier production terms imply these example amounts; confirm them against
staging's current prices before using them:

| Offer/tier | Normal price | Introductory amount |
| --- | ---: | ---: |
| Monthly base | USD 19.00 | USD 13.30 |
| Monthly with VIP | USD 31.00 | USD 21.70 |
| Annual base | USD 197.00 | USD 137.90 |
| Annual with VIP | USD 324.00 | USD 226.80 |

Lifetime does not appear in this campaign's recurring-offer mapping. Its
percentage is configured on the promotion in step 4.

## 3. Provision and verify sandbox plans

Preview first; this does not mutate PayPal or Drupal:

```bash
drush commerce-lms-entitlements:create-campaign-plans intro_30_optional_vip
```

Expect four entries when monthly and annual both enable VIP: base and VIP for
each offer. Review the introductory amount, payment count, and regular renewal
amount. Then create/validate/save the missing sandbox plans:

```bash
drush commerce-lms-entitlements:create-campaign-plans intro_30_optional_vip --apply
```

Reopen the campaign, verify the four sandbox IDs, enable it, and save. Run
`drush commerce-lms-entitlements:audit`; classify any unrelated old findings
separately instead of silently treating the complete audit as clean. The
sandbox MCP was consulted but returned HTTP 404. The existing plan generator
and validation implementation supply the module-specific behavior.

## 4. Create one Commerce promotion and coupon

Open `/admin/commerce/promotions` and add a new promotion. Keep it disabled
while preparing its configuration.

- Offer type: **LMS subscription campaign**.
- Subscription campaign: **30% Introductory Offer — Optional VIP**.
- Eligible lifetime offers: select only the intended bundle lifetime offer.
- Lifetime percentage off: **30**.
- Set the intended stores, dates, compatibility, and usage limits.
- Add one coupon code to this promotion. All three purchase options use that
  same coupon entity and therefore the same promotion/coupon usage limits.

Do not create another coupon with the same code or reuse a standard percentage
promotion for the recurring path. The campaign-backed PayPal pricing still
needs to match the recurring checkout total exactly. Save and enable this
promotion only on staging for the controlled tests. Verify the Coupon redemption
and Subscription offer panes are present in the checkout flow.

## 5. Sandbox acceptance and production follow-up

Test the same code on separate quantity-one purchases:

1. Monthly base: 30% off for 12 payments, then normal base renewal.
2. Monthly optional VIP: 30% off the combined price for 12 payments, then normal
   combined renewal. The coupon must not force VIP when it was not selected.
3. Annual base: 30% off one annual payment, then normal annual renewal.
4. Annual optional VIP: 30% off one combined annual payment, then normal combined
   renewal.
5. Lifetime: 30% off its one-time price, no subscription plan or VIP upgrade,
   and access only after the discounted order is fully paid.

Verify displayed totals, the buyer's PayPal approval amount/schedule, saved
orders and entitlement status, and learner access. Lifetime checkout must show
one one-time discount. Remove the coupon and check that full pricing returns;
try an unselected product and confirm it receives no lifetime discount. Confirm
an unpaid/abandoned checkout grants no access. Native Commerce limits remain
responsible for shared coupon usage, dates, and compatibility.

After acceptance, provision/review separate live campaign plans using the
module README's live procedure. Export/import the campaign configuration and
recreate the promotion/coupon as content on production, including its selected
lifetime offers and percentage. Verify production entity/variation references;
configuration import does not transfer Commerce promotions/coupons. Keep old
campaigns and their purchased subscription plan mappings intact.

## Validation and rollback

The new offer suite passed 31 tests / 64 assertions. The combined campaign,
plan, lifetime/payment, webhook, VIP, financial, invitation, and cache selection
passed **218 tests / 694 assertions** in isolated Drupal 10.6.23/Commerce 3.4.0
with SQLite. Tests use real decimal pricing, rounding, and splitting, with
mocked entity storage. The plugin's factory/form, percent persistence, lifetime
scope, unrelated/stacked coupons, currency rounding, invalid inputs, cart limits,
old defaults, forced-VIP behavior, and all four recurring pricing/plan choices
are covered. PHP lint, root Composer validation, and whitespace checks passed;
PHPCS is unavailable locally. They do not establish real sandbox purchases, native promotion
usage concurrency, or renewal execution. Staging setup/testing is pending.

Drupal MCP confirmed the native percentage offer and price-splitter service.
No new PayPal API implementation or contrib/core modification was introduced.
Existing payment security checks are preserved. Disabling the new promotion
stops future redemptions; existing paid purchases retain their entitlements.
For code rollback, disable the new promotion first and restore the prior code
with `drush cr`. Historical subscriptions still need their saved campaign and
plan mappings; do not delete them to roll back this UI extension.
