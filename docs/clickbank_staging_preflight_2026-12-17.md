# ClickBank staging preflight — 2026-12-17

The user can run Drush on `staging.suchimyjak.com` and return sanitized output.
This check establishes staging readiness before collecting the actual provider
responses required by [implementation step 1](clickbank_step_1_contract_and_policy_2026-12-17.md).
It does not enable the integration or start a purchase.

## Run on staging

Put [scripts/clickbank-staging-preflight.php](../scripts/clickbank-staging-preflight.php)
on the staging server. From its project root, with the script in `scripts/`:

```bash
drush --uri=https://staging.suchimyjak.com php:script "$PWD/scripts/clickbank-staging-preflight.php"
```

If staging does not yet have this repository change, copy just that script to
`/tmp/clickbank-staging-preflight.php` on the server and run:

```bash
drush --uri=https://staging.suchimyjak.com php:script /tmp/clickbank-staging-preflight.php
```

Paste back the JSON report. The script reports only versions, configuration
machine IDs, module/table/field presence, schema version, and booleans indicating
whether the private INS secret/API-key settings are populated. It does not print
credentials, database connection details, customer records, event payloads, or
exception messages. Do not paste `settings.php` or a full configuration dump.
If Drush fails before the script starts, report the failing command and a
sanitized error summary rather than a full trace containing connection details.

## Reading the result

- `checks_completed: true` means the diagnostic completed, not that integration
  or checkout acceptance passed. No provider connection is made.
- A host mismatch means the Drush URI needs correcting; the script stops before
  checking settings and offers. Matching the requested host does not prove
  database separation from production; the operator must select the staging
  deployment/database.
- Missing tables/fields or a missing schema version identify deployment/update
  work to review before testing. This script runs no update hooks.
- `enabled: false` is expected during this preparation. A missing private setting
  is useful diagnostic output; no secret value is needed in chat.
- Offer IDs help map the reported `LIFETIME` and `MONTHLY` products later.
  This report does not validate target entities, prices, or PayPal plan IDs.
- Presence of the isolated coverage class only identifies part of the code
  delivery. It does not establish that purchaser-first setup is implemented.

After the output is reviewed, prepare private API settings and a staging-only
capture path suitable for recurring notifications, then collect test evidence.
The existing lifetime pilot must not be treated as a recurring recorder merely
because its INS route exists. Annual remains blocked pending seller enablement.

## First staging result supplied by the user

The user ran the script from `~/scripts/clickbank-staging-preflight.php` with
the expected staging URI and supplied its complete JSON report. This establishes
a successful bootstrapped diagnostic on that site, not provider acceptance.

| Check | Observed result |
| --- | --- |
| Drupal / PHP | 10.6.23 / 8.4.29 |
| Host / diagnostic completion | Expected host matched; checks completed |
| Required modules | Entitlements, Commerce PayPal, PayPal Subscriptions, LMS, Group enabled |
| Entitlement schema version | `10020` |
| Tables | All six checked entitlement/ClickBank tables present |
| Entitlement fields | `source` and `learner_email` present; `cancellation_requested` absent |
| ClickBank configuration | Disabled; test transactions disabled; vendor not matched; SKU/offer not configured as machine values |
| Private settings | INS secret and Orders API key absent; staging test gate false |
| Coverage evaluator | Class unavailable in staging |
| Offer candidates | `monthly`: variation 12; `annual`: variation 13; `lifetime`: variation 14; three targets each |

The repository's existing update `10021` adds `cancellation_requested`; the
reported database has not applied that update. Class unavailability also means
the new isolated policy is not available in the deployed runtime; this report
alone does not distinguish missing source from an autoload/deployment issue.
Copying the standalone preflight script does not deploy the module changes.

First inspect pending updates without running them:

```bash
drush --uri=https://staging.suchimyjak.com updatedb:status --format=json
```

If `10021` is listed, review the update list and deploy the matching code/schema
through the existing staging process. If it is absent despite schema `10020`,
inspect deployed module code before assuming that the repository's update is
available. Do not manually advance the recorded schema version. The
[Drush 13 command documentation](https://www.drush.org/13.x/commands/updatedb_status/)
confirms that `updatedb:status` lists pending updates.

Offer IDs are candidates for later SKU mappings, not proof that prices, targets,
or provider settings agree. In particular, an existing Drupal `annual` offer
does not mean annual billing has been enabled at ClickBank. Keep ClickBank
fulfillment disabled while resolving deployment, settings, and fixture intake.

## API confirmation and repository checks

Drupal MCP `search_code` confirmed the relevant facade methods in Drupal
`10.6.x` `core/lib/Drupal.php`, settings reads in
`core/lib/Drupal/Core/Site/Settings.php`, configuration listing in
`core/lib/Drupal/Core/Config/ConfigFactory.php`, and schema inspection in
`core/lib/Drupal/Core/Database/Schema.php`.

The MCP does not index Drush. Command behavior was additionally confirmed against
upstream Drush `13.x`, [src/Commands/core/PhpCommands.php](https://github.com/drush-ops/drush/blob/13.x/src/Commands/core/PhpCommands.php),
which defines `php:script` and accepts an existing script path.

Repository validation covers PHP syntax, the no-bootstrap refusal path,
document links, Composer validation, and diff whitespace. The first bootstrapped
staging result above was supplied by the user, not run by this agent.
PHPUnit/PHPCS are unavailable locally.
This read-only script requires no database update or configuration import;
rollback consists of removing the diagnostic script/document only.
