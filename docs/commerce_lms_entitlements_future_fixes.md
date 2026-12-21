# Commerce LMS entitlements future fixes

## Optional VIP checkout refresh

- Status: open; deferred at the user's request on 2026-12-20.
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

No runtime changes were made for this report.
