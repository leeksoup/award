# Stage 3: implementation and staging checks

Last updated: 2026-12-22 00:50:32 CST (America/Chicago).

Status: implemented. The user confirmed both recurring-refund/Lifetime-retained
and Lifetime-refund/recurring-retained access and booking cases on staging.
Other acceptance cases below remain pending. A booked-session timezone display
issue is addressed in `commerce_lms_vip_session_time_fix_2026-12-23.md`.

## Behavior

Booking cleanup now uses actual remaining VIP Hub membership after
ownership-aware revocation. Lifetime Hub mappings, another recurring VIP
purchase, manual Hub membership, and paid-through cancellation/quarantine can
preserve a booking. A refunded/pending-refund/expired purchase's stale ledger
support is revoked before checking access. Removing the last Hub mapping or VIP
tier also cleans unsupported bookings when membership targets are reconciled.
Unrelated course memberships do not support VIP booking.

The new `VipBookingCleanupInterface` service coordinates cleanup and serializes
membership grant/revoke and booking operations with a shared learner access lock.
Cleanup also takes the existing monthly booking lock, rechecks access, reloads
the current booking, and deletes registrants through the native mutation guard.
Failures leave the work retryable; no extra refund or remote call is introduced.
Membership and booking entity caches are refreshed before access decisions.

The existing subscription disclosure pane is now labeled **Offer details** and
also displays Lifetime purchases, with or without a coupon. It uses the current
order total, skips subscription-plan validation for Lifetime, and shows course
benefits plus VIP wording only when the offer maps the configured Hub pair.
Recurring campaign validation and one-time fully-paid activation remain intact.
The display services use protected properties for cached-form restoration.

## Deployment

1. Apply the delivery patch and deploy to staging, then run `drush cr`.
   No database update hook is required: there is no database schema change, and
   the new optional config property defaults to an empty string for old offers.
2. Edit **Commerce → Configuration → LMS offers → Lifetime**. Set **Lifetime
   course benefits description** to the following, without a final period:

   ```text
   all Equipped bundle courses, future course additions
   ```

   Keep its tested VIP Hub Course/Class mapping. Leave the recurring VIP upgrade
   setting disabled. The resulting description is:

   > One-time payment. Includes all Equipped bundle courses, future course additions, and VIP live sessions.

3. Verify **Offer details** is placed in the active checkout flow's order
   information step. Its plugin ID is unchanged, so an existing enabled
   subscription offer pane retains its placement. An administrator's custom
   display label can override the new default label.
4. Start fresh checkouts with and without the coupon. Confirm the actual total
   and description; remove the Hub mapping on a disposable test offer to verify
   the VIP clause disappears. The description grants no access by itself.
5. Export/review the intended offer configuration if using config deployment.
   Preserve the destination's live/sandbox gateway and plan IDs; do not import
   the entire staging offer/campaign configuration blindly.

## Staging refund and booking checks

Use disposable sandbox purchases. For overlap tests, both purchases must name
the same learner. Use the purchaser account for cancellation/refund controls
and the learner account for access and booking checks.

- Recurring VIP plus Lifetime VIP: book a session, refund the recurring purchase,
  and verify Lifetime access and the existing booking remain.
- Repeat with a fresh pair and refund Lifetime instead; the recurring VIP access
  and booking must remain. Two Lifetime purchases should behave the same way.
- With only one supporting VIP purchase, book a session and refund it. Owned
  course/VIP access and the managed booking must be removed; new booking is denied.
- Run reconciliation again and confirm it neither restores refunded access nor
  deletes a booking that another purchase still supports. Preserve legitimate
  manual membership and ordinary cancelled subscriptions' paid-through access.
- Verify removing the last Hub mapping or VIP benefit cleans bookings on
  reconciliation and preserves unrelated course access. Restore test mappings
  afterward if necessary.

Do not report refund tests as passed merely because payment/access tests passed.
With one session available, verify booking/cancellation/rebooking; session-switch
acceptance requires another available session. Multi-process MariaDB concurrency
has not been tested here; local contention and interleaving tests are simulated.

## Repository validation

The final relevant unit/kernel suite passed **273 tests, 1,023 assertions**.

New tests cover overlap in both directions, two Lifetime purchases, last-access
revocation, manual Course/Class membership, stale records, paid-through access,
Hub/tier removal, lock contention, nested operations, retryable deletion failure,
and the real managed-registrant mutation guard. Disclosure tests cover conditional
VIP, generic copy, current discounted totals, escaped text, no subscription plan
validation for Lifetime, and actual serialization of the pane.

Existing entitlement activation tests use a cleanup interface double; dedicated
cleanup kernel tests exercise the real service with real ledger transactions.
No active site's database or PayPal was used for repository validation.

PHP lint, diff checks, YAML parsing (Python PyYAML; Ruby unavailable), and Composer
validation passed. PHPCS is unavailable. Tests use the existing isolated Drupal
10.6.23/Commerce 3.4.0/PHPUnit 9.6 runtime and locked currency formatter.

## Production and rollback

Keep Lifetime VIP sales staging-only until these checks pass. After acceptance,
back up database/config, deploy code and rebuild caches, then add/review the
production Lifetime Hub mapping and description. There is no historical-sales
backfill. No new recurring billing or automatic course-selection rule is added.

Reverting code does not reverse payments or refunds. Pause affected sales if
rollback is required, preserve already-purchased benefits, and review mapping
changes before reconciliation because removing a mapping can revoke access.
