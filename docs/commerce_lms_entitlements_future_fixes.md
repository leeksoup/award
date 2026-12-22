# Commerce LMS entitlements future fixes

## Optional VIP checkout refresh

- Status: implemented and user-confirmed on staging; monthly and annual VIP
  prices, course access, and booking passed. See
  `commerce_lms_vip_checkout_refresh_2026-12-21.md` for deployment and checks.
  Originally deferred at the user's request on 2026-12-20.
- Reported during staging testing of the `intro_30_optional_vip` campaign:
  checking the optional VIP checkbox does not change the checkout totals or
  the subscription campaign message.
- Expected behavior: selecting or clearing VIP updates the displayed totals,
  introductory and renewal prices, and VIP inclusion message consistently.
  For this campaign, monthly pricing should switch between $13.30 introductory /
  $19.00 renewal without VIP and $21.70 introductory / $31.00 renewal with VIP.
- Investigation complete: selection was saved only at checkout submission;
  AJAX refresh was added, followed by a cached-callback service restoration fix.
- Validation after a fix: check monthly and annual offers, selecting and
  clearing VIP, and confirm the submitted PayPal plan agrees with the displayed
  prices and selected tier.

The Stage 1 implementation adds checkbox-triggered checkout refresh and a
combined campaign VIP price description. The user confirmed sandbox acceptance;
production deployment is intended but has not been confirmed.

## Lifetime VIP and checkout details

- Status: Lifetime offer mapping grants VIP; user-confirmed access and booking
  on staging. Refund/overlap cleanup and checkout details are implemented locally,
  with staging acceptance pending; see
  `commerce_lms_vip_stage3_implementation_2026-12-22.md`.
- Reuse the existing VIP Hub Course/Class mapping, with no new Lifetime VIP
  flag or historical-sales backfill. There are no actual production lifetime
  sales. Keep this mapping staging-only until Stage 3 acceptance.
- Requested customer-facing text:

  > One-time payment. Includes all Equipped bundle courses, future course additions, and VIP live sessions.

- Lifetime means access for as long as the operator continues to run Equipped;
  the user requested that this explanation not be appended to the text above.
- Implementation and validation must cover lifetime VIP eligibility, live-session
  booking, future bundle course access, and access removal after a guarantee
  refund, without introducing recurring billing.

Stage 3 runtime changes are ready for staging validation.
