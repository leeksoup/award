# Stage 1: optional VIP checkout refresh

Last updated: 2026-12-21 19:07:49 CST (America/Chicago).

Status: implemented and checked locally; staging browser and PayPal acceptance
pending. Lifetime behavior is unchanged by this delivery.

## Change

The VIP checkbox previously saved its selection only when the checkout step was
submitted. Changing it did not refresh the totals or campaign disclosure.

`VipUpgradePane` now processes checkbox changes before rebuilding checkout. It
saves the boolean selection, including unchecked, and explicitly requests
Commerce's normal draft-order refresh on save. Commerce's full-form AJAX helper
then replaces the checkout form, including the totals, campaign message, and
payment pane. No custom JavaScript or separate UI-only price calculation is used.

Checkbox refresh validates only the selection and does not submit checkout or
require unfinished learner/billing fields. Continue retains full validation;
normal submission also saves the selected tier through the same pricing path.
Completed orders and non-recurring/non-VIP offers are not modified by that path.

The checkbox description uses the currency formatter and shows combined
introductory/renewal prices when a campaign applies. Forced VIP stays selected
and disabled, and repeated refreshes reuse the existing fee/discount processors.
Final plan selection and existing checkout protections remain in place.

## Local verification

- Regression run: **228 tests, 816 assertions**, including the first ten new
  unit/kernel cases and existing campaign, plan catalog, access, financial,
  webhook, invitation, lifetime payment, and reconciliation suites.
- An additional valid-Continue kernel case was then added. The final kernel
  file passed **3 tests, 21 assertions**; the unit file passed **8 tests,
  105 assertions**.
- Unit tests use the real VIP fee processor, campaign promotion, price splitter,
  formatter, resolver, and campaign summary. Order persistence is simulated to
  run those processors, rather than connecting to an active site.
- Kernel tests run Drupal's Form API to check select/clear, preservation of
  unfinished input, required-field validation on Continue, and valid submission.
  The synthetic host form disables CSRF tokens and mocks persistent form cache
  because its PHPUnit doubles contain closures. Production token handling is
  unchanged; real browser/cached-form operation still needs staging validation.
- Runtime: isolated PHP 8.4/PHPUnit 9.6, Drupal 10.6.23, Commerce 3.4.0 source,
  and the locked commerceguys/intl 2.1.0 formatter. Root Composer files were not
  changed by this task. PHP lint, diff checks, and Composer validation passed.
  PHPCS is unavailable in this environment.

## Deploy and test on staging

Apply the delivery patch, deploy the custom module, then run:

```bash
drush cr
```

No database updates or config imports are needed for this change. Start a fresh
checkout after the rebuild to avoid using a previously cached checkout form.

1. With the introductory coupon applied, check and clear VIP before completing
   learner/billing fields. The selection should refresh without required-field
   errors, keep entered values, and stay on the same checkout step.
2. Monthly totals should switch between **$13.30 / $19.00 renewal** without VIP
   and **$21.70 / $31.00 renewal** with VIP. The introduction lasts 12 payments.
   Annual totals should switch between **$137.90 / $197.00 renewal** and
   **$226.80 / $324.00 renewal**, with one introductory annual payment.
3. Confirm the campaign summary, VIP description, and order total agree. Toggle
   repeatedly, then remove/reapply the coupon and confirm no duplicate fees or
   discounts. Without a coupon, monthly base/VIP should be $19/$31 and annual
   base/VIP $197/$324.
4. Continue with missing required learner/billing fields: checkout must still
   reject it. Complete them, then continue with VIP selected.
5. Complete one monthly and one annual VIP sandbox purchase, comparing the
   displayed introductory/renewal amounts against PayPal approval. Confirm the
   active entitlement, course access, VIP Hub access, and booking eligibility.
   Check/clear followed by a page reload or Back/Continue should retain the tier.
6. Recheck a no-VIP purchase and, if used, the older forced-VIP campaign. A forced
   VIP checkbox must remain selected/disabled. Do not change historical campaign
   prices or remote plans merely to create a test fixture.

Use the site's existing PHPUnit setup to run `VipCheckoutRefreshTest` (unit) and
`VipCheckoutFormTest` (kernel; requires the configured SIMPLETEST_DB), along with
the existing campaign and payment tests. Repository tests cannot replace the
two real sandbox approvals or verify the active site's checkout configuration.

## Rollback

Revert this delivery commit, deploy, and rebuild caches. This restores the old
checkbox behavior; it does not cancel or refund already completed payments.
Keep the promotion disabled on production until its intended VIP paths pass.
