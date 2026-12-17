# ClickBank checkout review — 2026-12-17

## Assessment

The repository contains a disabled single-product lifetime-course integration in
`web/modules/custom/commerce_lms_entitlements`. Checkout compatibility is plausible,
but a working payment-to-course-access flow has not been demonstrated in this
environment. Keep production disabled until staging acceptance succeeds.

Reviewed the existing integration plan, module README and `docs/CLICKBANK.md`,
checkout form, controller, manager, decoder, queues, commands, configuration,
update 10020, and ClickBank entitlement activation/reversal methods. The current
HEAD at review start was `64cc5b9`. Existing changes to `composer.json` and
`composer.lock` were preserved. The local LMS info file reports 1.2.4; older
project context describing 1.1.18 must not be assumed to describe this checkout.

## Existing behavior

- The learner form creates a 24-hour server-side intent and redirects to the
  configured vendor's ClickBank order form with an opaque `v1` token.
- Buyer and learner can have different email addresses. The buyer does not
  need a Drupal account.
- INS v8 events are decrypted and saved. Queue processing independently checks
  the receipt with Orders API before granting an existing lifetime offer.
- Entitlements use the existing invitation and membership mechanisms without
  creating a Commerce order. Reversals are intended to remove owned access;
  browser returns do not grant access.
- Scope is one non-recurring product, quantity one. Recurring products, VIP,
  multi-item carts, and upsells are outside the pilot.
- Default configuration is disabled and empty. Active deployed configuration,
  secrets, delivery of mail, and cron operation were not inspected.

## The contributed clickbank_ipn module

The [project page](https://www.drupal.org/project/clickbank_ipn) lists no supported
stable releases. Its [release list](https://www.drupal.org/project/clickbank_ipn/releases)
contains Drupal 6/7 releases; 7.x-2.0 targets ClickBank INS v6. There is no listed
Drupal 10 release to install into this Drupal 10 project. Its account/role and
Rules workflow would also require adaptation to this site's learner selection
and LMS entitlement model.

The required Drupal MCP `search_code` call against `clickbank_ipn` returned
`not_indexed: clickbank_ipn`, with zero matching files. Compatibility assessment
therefore uses the published release metadata, not an MCP source-code record.
No modern port or supported API was verified. Do not replace the custom pilot
with this legacy module on the evidence available.

## Findings before launch

1. **Notification-to-queue recovery gap, confirmed by code inspection.**
   `ClickBankManager::acceptNotification()` inserts an event before creating its
   queue item. If queue insertion throws, the controller responds 503, but a
   repeated notification hits the unique event key and returns before enqueueing.
   The saved event can remain `queued` without work scheduled. The audit command
   counts only failed/review events, so that count does not expose this case.
   Receipt reconciliation is a separate possible recovery path. Add a focused
   failure/retry test and durable recovery before launch; no runtime fix was
   made in this review.
2. **Seller-variable response shape needs external confirmation.** A direct PHP
   probe of `sellerVariable()` returned the token for a map and an `item` list,
   but returned an empty string for
   `{"vendorVariables":{"item":{"name":"v1","value":"opaque"}}}`.
   This is a reproduced parser limitation, not proof that ClickBank returns
   that JSON shape. Obtain a sanitized Orders API response from a test order
   to establish the actual contract for seller variables, items, booleans,
   timestamps, and sale/reversal records before deciding on a parser change.
3. **Purchase/reversal coverage is missing.** The ClickBank-specific test file
   exercises the INS decoder. No ClickBank manager or end-to-end checkout tests
   were found. Purchase, duplicate/reordered events, API failures, invitation
   recovery, and refund access removal remain unverified.

ClickBank's [payment-link format](https://support.clickbank.com/en/articles/10535167-how-to-create-a-payment-link)
matches the redirect URL structure in the code. Its
[query-parameter guide](https://support.clickbank.com/en/articles/10535222-query-string-parameters)
documents custom seller variables. Its
[Orders API documentation](https://support.clickbank.com/en/articles/10535407-orders-api)
documents Order Read authorization and vendor-variable data. These support the
design, but do not establish a successful purchase or JSON fixture compatibility.

## Staging acceptance and deployment evidence

Use the existing module [setup and acceptance guide](../web/modules/custom/commerce_lms_entitlements/docs/CLICKBANK.md).
Confirm the approved vendor/product, exact lifetime offer, HTTPS notification
and thank-you URLs, private INS secret and Order Read API key, and both staging
test-transaction gates. Never send secrets or customer data in review requests.

Capture evidence of a HopLink purchase with separate buyer and learner emails,
affiliate attribution, one invitation/entitlement, and actual learner course
access. Repeat for an existing learner, duplicate and delayed INS, malformed INS,
wrong SKU/vendor, API outage and retry, missing/expired intent, and a missed INS.
Verify a test refund removes only owned access and a delayed sale cannot restore
it. Confirm pre-existing memberships survive and inspect failures after cron.
Retain sanitized response fixtures for automated regression tests.

This review changes documentation only and needs no database update or deployment.
For a future pilot rollout, keep rollback and access-remediation steps with the
ClickBank topic. Disabling checkout does not itself reverse existing entitlements;
coordinate event processing and receipt reconciliation before disabling fulfillment.

## Repository verification

- PHP lint passed for all nine ClickBank-named PHP files, including the test file.
- `composer validate --no-check-publish` passed against the existing working tree.
- The seller-variable probe described above ran without a Drupal bootstrap.
- PHPUnit and PHPCS are unavailable: no executables or `vendor/bin` directory.
  Ruby is also unavailable; no YAML files were changed.
- No bootstrapped Drupal, ClickBank purchase, refund, mail, or learner-access test
  was run. This document is an inspection report, not launch approval.
