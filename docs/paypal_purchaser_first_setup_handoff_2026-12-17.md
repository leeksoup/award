# PayPal handoff: purchaser-first membership setup

## User-approved change

Move learner selection out of checkout and into account setup after payment.
Apply this to PayPal lifetime and recurring purchases, including existing VIP
and campaign checkout paths. ClickBank will use the same setup experience; see
the [ClickBank plan](clickbank_recurring_subscription_plan_2026-12-17.md).
This handoff requests implementation in the PayPal session; this session has
changed documentation only.

1. Collect the purchaser's contact email during checkout. Do not require a
   learner email or account signup before payment.
2. Once payment is independently verified, record the purchase and send the
   purchaser **Set up your membership** with a site claim link.
3. They create a parent/manager account or sign in to their existing account.
   Confirm the intended role's documented machine name and permissions; do not
   grant an administrative role. A purchase is not authentication.
4. In setup, choose **I'm also the learner** or enter another learner's email.
   Self-learning gives the same account purchaser and learner roles. Otherwise,
   invite the new learner, or grant eligible access to an existing learner.
5. Persist purchaser–learner–purchase links for updates and membership management.
   Support one purchaser with multiple learners. Only the assigned learner gets
   course access; the purchaser does not get it automatically.

## Implementation boundaries

Keep verified billing state separate from setup state: **awaiting purchaser
claim**, **awaiting learner assignment**, **learner assigned**. Unfinished setup
does not block payment completion, renewal processing, cancellation, or refunds.
Course grants require explicit assignment and current access eligibility. Never
default an empty learner email to the purchaser. Billing starts with the purchase,
not the setup date; explain this in the invitation. Renewals reuse the relationship
and do not send fresh account invitations. Preserve purchase history on expiry.

Use the purchase-bound Commerce contact/ownership data for the purchaser claim.
Inspect how that address relates to provider payer details; do not silently
replace ownership because a wallet email differs. Existing accounts log in
normally. Use separate purchaser and learner claim purposes; accepting the
parent invitation must not assign them as learner until they choose that option.
Retry email delivery without duplicating claims, accounts, or entitlements.

Start in `web/modules/custom/commerce_lms_entitlements`:

- `src/Plugin/Commerce/CheckoutPane/LearnerPane.php`: remove required learner
  collection from new checkout; retain compatibility for earlier selections.
- `src/EntitlementManager.php`: decouple verified billing activation from learner
  resolution/invitation/grants; add purchaser setup/assignment handling and ensure
  cron and claim paths honor assignment and eligibility.
- `src/Form/ClaimInvitationForm.php`, `src/Mailer/`, and customer controllers:
  implement purchaser claim/setup and role-specific messages alongside learner
  invitations; scope every operation to the actual purchaser and purchase.
- `src/EventSubscriber/PayPalPlanSubscriber.php`, `src/SubscriptionCheckoutSnapshot.php`,
  and `src/SubscriptionCheckoutRecovery.php`: preserve sealed price, plan, gateway,
  quantity, coupon/VIP selection, and `custom_id` protections. Learner setup must
  not alter the approved payment or create another charge/subscription.

Coordinate shared schema, claim/mail services, and assignment semantics with the
ClickBank work. Preserve existing purchaser/learner links, invitation tokens,
entity IDs, and active access. Do not reset existing purchases to unfinished
setup. Inspect the highest update hook before allocating the next number; it
was `10021` here. Follow repository API-check requirements, including Drupal MCP
and the appropriate PayPal MCP before changing APIs. The prior sandbox MCP call
required authentication, and contributed PayPal modules/vendor dependencies were
absent here; verify installed code and patches in the implementation environment.

## Acceptance and delivery

Test self-learning, separate emails, existing accounts, multiple learners,
duplicate webhooks/claims, failed email delivery, interrupted setup, and
refund/expiry before setup or learner claim. Test billing before assignment,
renewals without reassignment, purchaser authorization, and unchanged old access.
Run the existing PayPal checkout, webhook, reconciliation, invitation, membership,
VIP, campaign, and guarantee regressions. Verify monthly/annual and lifetime
flows on a bootstrapped sandbox site; no such purchase tests ran in this session.

Deploy with backward-compatible storage and a staged setup-flow switch. Rollback
must preserve paid unassigned purchases and keep billing/reconciliation working.
Document recovery for unsent invitations or unfinished setup. Commit only the
task's changes and deliver a format-patch per AGENTS.md.
