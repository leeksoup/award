# equippedcatholic.com cutover and Drupal 11 plan

Prepared December 24, 2026. Finish both releases by **January 10, 2027**.
You manage hosting, DNS, certificates, and provider dashboards. No hosting
provider details are needed to follow this plan.

## Scope and sequence

First make `https://equippedcatholic.com` the primary address of the existing
site, on the same hosting account. Then deploy the Drupal 11 upgrade as a
separate release. Use your existing **dev site for the first upgrade test**,
then rehearse deployment on staging before production. Dev upgrade preparation
can begin immediately while the domain move is being prepared.

The new domain currently sends per-page **302 redirects to suchimyjak.com**.
Remove that direction before introducing redirects in the opposite direction.
Use the same production database and files throughout the domain move; do not
create two independently writable production sites.

| Target dates | Work | Required result |
| --- | --- | --- |
| Dec 24–28 | Inventory, backups, domain preparation; start upgrade rehearsal | New host ready; restore procedure verified; integration URL inventory complete |
| Dec 29–30 | Domain cutover on Drupal 10 | New domain works; old public links redirect; checkout and notifications verified |
| Dec 31–Jan 4 | Finish Drupal 11 rehearsal and staging acceptance | Exact release artifact and deployment sequence tested |
| Jan 5–7 | Production Drupal 11 release | Application tests and operational checks pass |
| Jan 8–10 | Monitor and resolve defects | Both changes accepted, with recovery time before the deadline |

These are target windows, not evidence that the site is ready. If a gate fails,
resolve it before proceeding. Do not combine the two production releases to
make up time.

## Baseline and limitations

The Composer files supplied from the site lock Drupal and core-dev to
`10.6.24`, LMS to `1.2.9`, Group to `3.3.6`, Commerce to `3.4.0`, and Drush to
`13.8.1`. Repository `composer validate --no-check-publish` passed. These files
are user changes and are excluded from this plan's commit.

The site's current LMS version is **1.2.9**, as confirmed by the refreshed
lockfile and the user. This records the current version, not a version pin or
an upgrade requirement. Reconstruct installed dependencies from that lockfile
in an isolated copy before drawing runtime conclusions from this checkout.

Production PHP/database versions, enabled extensions, active configuration,
redirect rules, and integration registrations have not been inspected here.
No bootstrapped site upgrade or production acceptance test has run here.

Drupal 10 has reached end of life. The `10.6.24` security backport is a bridge,
not continuing Drupal 10 support. Target a supported, security-patched Drupal
11 release: `11.5.1` is available at preparation time; recheck releases before
locking the upgrade artifact. The older [upgrade handoff](drupal_11_upgrade_handoff.md)
contains stale versions, patch assumptions, and deployment guidance; use this
plan for sequencing rather than running that document verbatim.

## 1. Establish the baseline and recovery points

- [ ] Reserve separate domain and core-upgrade windows. Avoid unrelated feature
  releases during either window.
- [ ] Back up production database, public/private/protected files, code and
  Composer files, configuration, host settings, redirects, and scheduled jobs.
  Store backups outside the public web root. Verify a restore on an isolated
  copy, including protected-file access.
- [ ] Record existing errors, pending database updates, configuration drift,
  enabled modules/themes, PHP versions for both CLI and web requests, and the
  database version. Resolve or explicitly account for pending work before the
  upgrade. Do not import a configuration export over unexplained drift.
- [ ] Establish anonymous, learner, teacher, administrator, and purchaser test
  cases. Record a small set of existing course/progress/order examples for
  before/after comparison without putting customer data in this document.
- [ ] Verify that your existing dev site is isolated from production. Bring its
  code, database, and files to a representative baseline, preserving any dev
  work before refreshing it. Prepare staging for the later deployment rehearsal.
  Disable real outgoing email, live payment actions, provider
  notifications, and production cron/queue jobs on the copy. Use sandbox
  integrations for tests. A different hostname alone does not isolate data.

Read-only baseline commands, run from the correct site's project root using
its installed Drush (examples below use `vendor/bin/drush`):

```bash
composer validate --no-check-publish
vendor/bin/drush --uri=https://suchimyjak.com status
vendor/bin/drush --uri=https://suchimyjak.com updatedb:status
vendor/bin/drush --uri=https://suchimyjak.com config:status
vendor/bin/drush --uri=https://suchimyjak.com pm:list --type=module --status=enabled
```

Selecting `--uri` supplies the host context; it does not prove which database
the checkout uses. Verify the deployment/database before any write command.

## 2. Prepare the domain without changing public traffic

- [ ] Choose `https://equippedcatholic.com` as canonical and decide how `www`
  should redirect. Inventory redirects at every layer: registrar forwarding,
  proxy/CDN, web server, `.htaccess`, Drupal, and custom code.
- [ ] Save the current per-page 302 rules. Record any intentional path changes
  so that specific mappings survive the switch; do not assume every source
  path has the same destination path.
- [ ] Point/configure the new hostname to serve the same production document
  root and arrange HTTPS for both domains and any used `www` names. Keep the
  old domain registered and its HTTPS certificate valid for future redirects.
  DNS changes alone do not remove an HTTP redirect.
- [ ] If DNS changes are needed, lower the affected web-record TTL ahead of
  time. Preserve email and domain-verification records. No database or files
  migration is required simply to change the primary hostname.
- [ ] Review Drupal `trusted_host_patterns`, multisite selection if applicable,
  custom cookie-domain settings, proxy settings, command-line URI defaults,
  cron URLs, and absolute-link generation. Permit only the intended production
  hosts. Preserve access to the existing site until cutover is verified.
- [ ] Audit active configuration and content for absolute old-domain links,
  canonical/metatag URLs, menus, images/downloads, email templates, and custom
  code. Review each occurrence. Do not run a blind SQL replacement or edit
  historical orders merely because they contain the old domain.
- [ ] Inventory external URLs: payment return/cancel URLs and notifications,
  subscription notifications, ClickBank links/notifications if active, login
  callbacks if used, CAPTCHA allowed domains, video/embed allowlists,
  analytics, Search Console, email services, monitoring, and scheduled tasks.
  Mark each integration active/inactive and record its validation test.
- [ ] For each active integration, establish whether the new hostname must be
  registered before cutover and how the old callback endpoint will keep
  working. Existing subscriptions may continue to send notifications to an
  old URL. Keep credentials and customer payloads out of notes and patches.
- [ ] Prepare and test direct POST handling for old notification endpoints.
  Exclude these endpoints from blanket public-page redirects as needed.
  Do not rely on a provider following a redirect or preserving a POST body.
  Provider-specific changes require a separate review against the applicable
  sandbox/live PayPal MCP and Drupal MCP before implementation.
- [ ] Preview the new host through your hosting tools or a local hosts override
  where possible. Remove/bypass its current 302 only in the private preview
  path. Verify that the preview reaches the intended database/files.

**Gate:** HTTPS and application host handling are ready, old redirect rules are
saved, and every active integration has a cutover and fallback strategy.

## 3. Switch to equippedcatholic.com on Drupal 10

1. Take a fresh recovery snapshot and pause administrative/content changes.
   Use a brief maintenance window if the switch cannot be performed cleanly
   while users are active. Account for payment notifications during the window.
2. **Remove the equippedcatholic.com → suchimyjak.com 302 rules** at their actual
   source. Remove corresponding `www` rules if present. Do not add reverse
   redirects yet. Purge affected redirect/proxy caches.
3. Activate the prepared new-host application settings and integration changes.
   Rebuild Drupal caches using the correct production deployment and new URI.
4. Verify the new domain directly: homepage, representative deep links,
   images/downloads, login/logout/password-reset, forms, learner/teacher course
   access, checkout returns, and absolute links in newly generated email.
   Users may need to log in again on the new domain; existing cookies do not
   transfer between these two domains. Check cart behavior as well.
5. Confirm that callback delivery and processing work under the agreed strategy,
   including a notification sent to an old URL where still required. Use a
   controlled transaction through the established payment verification process.
6. Once direct operation passes, redirect old **public** URLs to their new
   destinations. Preserve path and query string for matching routes, retaining
   intentional per-page mappings. Use temporary redirects during the brief
   validation period, then make them permanent after acceptance. Keep required
   old callback endpoints available without a public-page redirect.
7. Test all used HTTP/HTTPS and `www` variants for loops and unintended chains.
   Check sensitive query strings only with synthetic test values.
8. End maintenance, resume operations, and monitor logs, checkout, notifications,
   and support reports for at least a day before the production core upgrade.

Copyable HTTP checks (replace the example path with real public pages):

```bash
curl -sS -o /dev/null -D - https://equippedcatholic.com/
curl -sS -o /dev/null -D - 'https://suchimyjak.com/example-path?cutover_test=1'
curl -sS -L --max-redirs 5 -o /dev/null -w '%{http_code} %{url_effective}\n' 'https://suchimyjak.com/example-path?cutover_test=1'
```

Also test with a clean browser session. The old page should resolve to its
intended new equivalent, not indiscriminately to the homepage. A header check
does not establish successful login, payment processing, or content access.

After acceptance, update sitemaps/canonical URLs, submit the new site and domain
move through the applicable search-engine tools, and update marketing/profile
links. Keep the old public redirects and domain active for at least a year,
preferably longer. Keep callback exceptions as long as integrations need them.

**Domain rollback:** remove old→new redirects first, restore the old primary
host and integration configuration, then restore new→old temporary redirects
only once the old site is working. Normally keep the current database/files;
restoring a pre-cutover database would discard intervening orders and activity.
Reconcile payment notifications and orders before declaring recovery complete.

## 4. Test Drupal 11 on your existing dev site first

This can start during steps 1–2. Complete the first upgrade and acceptance tests
on dev, then repeat deployment on staging. Refresh either environment after the
domain release when needed, preserving environment isolation and sandbox settings.

1. Build the Drupal 10 baseline from the supplied lockfile using Composer in
   the isolated copy. Inventory all enabled modules/themes and custom code,
   including the actual production theme, which is not present under
   `web/themes/custom` in this checkout. Record local changes to scaffold files
   such as `.htaccess`, including the new domain redirect rules.
2. Verify the selected Drupal 11 release's platform requirements for both web
   and CLI PHP, extensions, Composer, and database. Current general minima are
   PHP 8.3 and MySQL 8.0 or MariaDB 10.6; confirm requirements for the exact
   resolved packages rather than relying on the older handoff's host versions.
3. Install a compatible stable Upgrade Status release on the development copy
   while still on Drupal 10. Scan enabled contributed projects, all custom
   modules, and the active theme/templates/JavaScript. Resolve blocking findings
   and review warnings. Keep analysis tooling out of the production artifact
   unless intentionally retained.
4. Resolve `drupal/variationcache:1.5.0`, whose declared core constraint excludes
   Drupal 11. Audit enabled dependents, configuration, and custom code before
   uninstalling anything. The custom
   `lms_free_text_model/tests/src/Kernel/RubricActivityTest.php` explicitly names
   it; review and adjust the test with the dependency removal. Verify Group
   access behavior without weakening access enforcement. If a required
   dependent cannot be upgraded or safely changed, this is a blocker.
5. Prepare a tested **Drupal 10 prerequisite release** that uninstalls
   VariationCache while its code is still available, then removes its Composer
   requirement and captures the intentional configuration changes. Record this
   sequence for staging and production. If it is not enabled, no uninstall is
   needed. Do not remove code from an enabled module first.
6. Review other extensions removed from core. Keep the required contributed
   Book and Forum replacements. Keep Group on stable 3.x for this task.
7. Review the existing Commerce subscription checkout patch against the target
   package. Remove it only if the upstream fix is confirmed and checkout tests
   pass; otherwise verify or refresh it in the project patch workflow. Do not
   edit core or contributed module source directly.
8. Change all three production core constraints together, and change
   `drupal/core-dev` if retaining it. Resolve compatible stable contributed
   dependencies and Drush. Review the dry run, including any LMS version change,
   before the actual update.

On the isolated development copy only, **after prerequisite work**, these
commands start the core constraint change. Recheck the target minor first;
`^11.5` allows later 11.x versions, so inspect the version actually resolved.

```bash
composer require 'drupal/core-recommended:^11.5' 'drupal/core-composer-scaffold:^11.5' 'drupal/core-project-message:^11.5' --no-update
composer require --dev 'drupal/core-dev:^11.5' --no-update
composer update --with-all-dependencies --dry-run
```

If core-dev is intentionally removed instead, omit its require command and
remove its old constraint through Composer. A dry run must not remove required
LMS, Group, Commerce, Book, Forum, Webform, or theme functionality, or introduce
unreviewed prereleases. Once resolution is approved, run the actual Composer
update, validate/audit dependencies, and record the resulting exact lockfile.

9. Run database updates, rebuild caches, inspect the status report and logs,
   and capture only intentional configuration changes. Establish whether the
   site uses configuration synchronization and its correct environment-specific
   settings; do not assume this checkout contains a complete export.
10. Build a deployable artifact with the tested code, matching Composer pair,
    patches, intentional configuration, and preserved host/scaffold changes.
    Once dev acceptance passes using the checklist below, repeat the deployment
    on staging from a fresh production copy. Record the
    actual prerequisite uninstall, update, and configuration-import order that
    succeeds there. A successful Composer resolution alone is not acceptance.

## 5. Accept the upgrade on dev, then staging, before production

Run this checklist first on dev. Once it passes, rehearse the tested release on
staging and repeat the checklist there before scheduling production deployment.

- [ ] Public pages, old-domain redirects, canonical links, media, and protected
  downloads work; restricted resources remain restricted.
- [ ] Login, reset links, forms, mail generation, and account setup work.
- [ ] Learners can view/take only authorized courses; teachers have the correct
  Group membership, synchronized role, and editing access. Test these separately.
- [ ] Lessons, all used activity types, rubric/free-text answers, discussions,
  scores, completion, and existing progress behave correctly. Do not rerun the
  completed Anu migration or migrate historical attempts as part of this work.
- [ ] Theme layout and JavaScript work on mobile/desktop: menus, dialogs, forms,
  CKEditor, Book navigation, forums, and administration pages.
- [ ] Commerce products/cart/checkout, pricing and optional VIP selection,
  subscription/account setup, entitlements, and notifications pass the
  established sandbox tests. Check configured ClickBank flows only if active;
  do not enable an unfinished integration for this release.
- [ ] Cron, queues, cache rebuilds, and backups work. No new PHP errors,
  entity/field definition errors, unexplained configuration drift, or pending
  database updates remain. Required project tests pass with dependencies present.

## 6. Deploy Drupal 11 to production

1. Confirm domain acceptance, staging acceptance, and a viable restore point.
   Prepare the tested artifact before entering maintenance; do not run a broad
   dependency update on production.
2. Enter maintenance and stop writes, scheduled jobs, and workers as appropriate.
   Arrange notification delivery/retries for the window. Maintenance mode alone
   does not stop queues, cron, or every external writer.
3. Take a fresh consistent database/files/code/settings snapshot **before any
   prerequisite uninstall or schema update**. This is the upgrade rollback point.
4. Apply the tested Drupal 10 prerequisite release while required module code
   remains available, including the approved VariationCache uninstall sequence.
5. Deploy the exact staged Drupal 11 artifact. If installing dependencies on the
   server, use `composer install --no-dev --optimize-autoloader` with the tested
   lockfile, never `composer update`. Preserve host-specific settings and rules.
6. Run the same database-update and configuration-import sequence proven on
   staging. The normal order starts with database updates on the new code,
   imports the intended configuration when applicable, and rebuilds caches;
   include any additional staged ordering requirements. Do not blindly reuse
   the older handoff's import-before-update recipe.
7. Confirm no pending updates, review the status report/logs, and smoke-test the
   staging checklist's critical paths on `equippedcatholic.com`. Recheck old-host
   callbacks and redirects after scaffold deployment.
8. Resume jobs and public writes only after acceptance. Check delayed/retried
   notifications, orders, entitlements, and subscriptions for omissions or
   duplicate processing. Monitor through January 10 and keep backups available.

**Upgrade rollback:** keep writes stopped and restore matching pre-upgrade
code/lockfile, database, files, and settings together. Do not downgrade Composer
alone after schema updates. Keep the accepted new domain primary. If writes or
payments occurred after the snapshot, reconcile them before restoring service;
an old database restore alone would lose those records.

## 7. Evidence to retain

Keep a short dated record of the two release commits/artifacts, backup/restore
identifiers, redirect mappings and callback exceptions, integration tests,
platform versions, staging results, production smoke tests, and unresolved
issues. Exclude secrets, customer data, and notification payloads. January 10
acceptance means both releases passed their gates, not just that deployments ran.

## Sources and verification

- [Drupal 10 to 11 upgrade guide](https://www.drupal.org/docs/upgrading-drupal/upgrading-drupal/how-to-upgrade-from-drupal-10-to-drupal-11)
- [Drupal 11.5.1 release and security coverage](https://www.drupal.org/project/drupal/releases/11.5.1)
- [Database platform requirements](https://www.drupal.org/docs/getting-started/system-requirements/database-server-requirements)
- [Google guidance for a site move with URL changes](https://developers.google.com/search/docs/crawling-indexing/site-move-with-url-changes)

Drupal MCP `search_code` was consulted on December 24 for
`trusted_host_patterns` against Drupal `10.6.x` and the Upgrade Status analyze
command. The MCP does not index Drush; verify installed command help and the
[Drush 13 command reference](https://www.drush.org/13.x/commands/all/) before running
site commands. This plan does not change application or provider APIs.

Plan delivery checks: `git diff --check` and
`composer validate --no-check-publish`. PHP/YAML lint and runtime tests are not
applicable to this documentation-only change. Site acceptance above remains
operator work; repository validation does not substitute for it.
