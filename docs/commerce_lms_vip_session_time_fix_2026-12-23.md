# VIP booked-session timezone correction

Last updated: 2026-12-23 00:04:45 CST (America/Chicago).

The user reported different times between session selection and the booked
session table despite matching America/Los_Angeles user and site timezones.

The selector already used `VipBookingManager::startTimestamp()`, which explicitly
parses Drupal's stored datetime as UTC. The controller separately used
`strtotime()` without a timezone, interpreting the same stored UTC value in
PHP's default timezone before passing it to Drupal's date formatter.

The controller now uses the same UTC parser as selection, cutoff checks, and
booking. Drupal still formats that instant in the configured display timezone.
No stored event dates, user/site timezone settings, or existing bookings change.

Validation: **12 tests, 35 assertions** passed across the booking-policy kernel
suite and new timestamp unit cases. Coverage includes the real controller path,
UTC/Los Angeles/Tokyo PHP defaults, and winter/summer Pacific display. PHP lint,
diff checks, and Composer validation passed. PHPCS is unavailable.

Deploy on top of Stage 3, run `drush cr`, and reload the VIP booking page as the
learner. Confirm the booked time matches the selection for the same session;
do not change the site timezone or edit stored session dates to compensate.
No database updates are needed. To roll back, revert this commit and rebuild
caches; there are no data changes to reverse.
