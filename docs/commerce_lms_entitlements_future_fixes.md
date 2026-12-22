# Commerce LMS entitlements future fixes

## Optional VIP checkout refresh

- Status: implemented locally on 2026-12-21; staging validation pending. See
  `commerce_lms_vip_checkout_refresh_2026-12-21.md` for deployment and checks.
  Originally deferred at the user's request on 2026-12-20.
- Reported during staging testing of the `intro_30_optional_vip` campaign:
  checking the optional VIP checkbox does not change the checkout totals or
  the subscription campaign message.
- Expected behavior: selecting or clearing VIP updates the displayed totals,
  introductory and renewal prices, and VIP inclusion message consistently.
  For this campaign, monthly pricing should switch between $13.30 introductory /
  $19.00 renewal without VIP and $21.70 introductory / $31.00 renewal with VIP.
- Investigation pending: determine when the checkbox selection is saved and
  when order prices and the campaign summary are rebuilt. This report does not
  establish whether the submitted payment uses the wrong tier or whether only
  the displayed values remain stale.
- Validation after a fix: check monthly and annual offers, selecting and
  clearing VIP, and confirm the submitted PayPal plan agrees with the displayed
  prices and selected tier.

The Stage 1 implementation adds checkbox-triggered checkout refresh and a
combined campaign VIP price description. Browser and PayPal sandbox acceptance
remain pending; repository tests do not establish staging purchase success.

## Lifetime VIP and checkout details

- Status: open; added at the user's request on 2026-12-20.
- Add support for including VIP with the Lifetime offer and displaying its
  details at checkout. Lifetime VIP is not supported by the current release.
- Requested customer-facing text:

  > One-time payment. Includes all Equipped bundle courses, future course additions, and VIP live sessions.

- Lifetime means access for as long as the operator continues to run Equipped;
  the user requested that this explanation not be appended to the text above.
- Implementation and validation must cover lifetime VIP eligibility, live-session
  booking, future bundle course access, and access removal after a guarantee
  refund, without introducing recurring billing.

No runtime changes were made for this request.
