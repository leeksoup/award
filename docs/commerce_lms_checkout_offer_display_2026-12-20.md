# Subscription campaign checkout display

Checkout previously displayed raw stored amounts such as `19.000000 USD`, used
`payment(s)` for both singular and plural periods, and repeated the pricing
summary beside the full campaign terms.

The subscription offer pane now uses the injected Commerce currency formatter
and singular/plural monthly or annual summaries. For example:

> $13.30/month for the first 12 payments, then $19.00/month. Add VIP using the checkbox below.

The invitation appears only when VIP is available and unselected. Selected or
campaign-included VIP displays **VIP included.** Offers without a VIP option
retain **VIP not included.**

The administrator-entered terms remain available in a collapsed **Offer terms**
section. Payment amounts, campaign selection, and billing plans are unchanged.

## Validation

- PHP syntax and `git diff --check` passed.
- `composer validate --no-check-publish` passed; existing unrelated Composer
  changes were preserved.
- A temporary smoke check using the locked commerceguys/intl 2.1.0 formatter
  and Commerce's formatter defaults confirmed `$13.30`, `$19.00`, `$197.00`,
  `$21.70`, and `$226.80`; the checkout pane class loaded successfully.
- No running Drupal site is available here. Staging browser validation remains
  required; no new PHPUnit tests were added for this display-only change.

## Deploy and verify

Apply the delivery patch, deploy the module, and run `drush cr`. No database
updates or configuration imports are required for this change.

On staging, refresh coupon checkout and confirm monthly and annual prices have
normal currency formatting, the introductory payment count is correct, and VIP
inclusion reflects the selected tier. Expand **Offer terms** to confirm the saved
terms are still available. Verify the annual single-payment wording separately.

To roll back, revert this commit, deploy, and rebuild caches.
