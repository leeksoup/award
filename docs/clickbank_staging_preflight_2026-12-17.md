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
document links, Composer validation, and diff whitespace. A bootstrapped
staging run is pending the user's output. PHPUnit/PHPCS are unavailable locally.
This read-only script requires no database update or configuration import;
rollback consists of removing the diagnostic script/document only.
