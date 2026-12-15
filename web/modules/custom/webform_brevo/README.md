# Webform Brevo

Provides the `brevo` Webform handler outside the Webform contrib module.
Requires Webform 6.3 and `getbrevo/brevo-php` 1.x; the repository already
requires the SDK through its root Composer manifest.

The plugin ID, handler instance IDs, list ID, API key, custom data, excluded
fields, response messages, and submission state settings remain compatible
with the site's previous custom handler. Summary and settings rendering do
not contact Brevo. Only enabled submission states send requests.

The handler's validator supports Webform 6.3.2's `void` return type and validates
the Brevo form directly. Remote Post's custom HTTP options validator expects
fields that this form does not expose; SDK requests do not use those options.

The handler extends Webform's maintained Remote Post implementation for
data mapping, tokens, and controlled error messages. The SDK adapter catches
`Brevo\Client\ApiException`, reads its supported response body/header methods,
and supplies a real HTTP response to those helpers. Connection failures also
follow the controlled error path. Debug output requires `administer webform`
and never includes the API key or contact request body.

See [deployment and validation](../../../../docs/webform_brevo_migration_runbook.md)
before enabling the module or removing the previous custom plugin file.

The [SDK upgrade plan](../../../../docs/webform_brevo_sdk_upgrade_plan.md)
records the deferred migration from SDK 1.x to 6.x, implementation scope,
security priority, tests, and coordinated deployment/rollback requirements.

## Externally managed credentials

Use a Drupal configuration override for
`webform.webform.FORM_ID.handlers.HANDLER_ID.settings.api_key` to supply the key
from a restricted file outside the web root or another external secret source.
The form and handler instance IDs must match the configured instance.

With an override, the API-key field is blank, disabled, and no longer required.
Saving the handler clears its stored key, and serialized handler configuration
also leaves the key empty. Delivery reads the effective override even when
the editable Webform was loaded without overrides. An explicitly empty
override does not fall back to a stored credential.

Without an override, the legacy inline API-key field remains required and its
value is exportable. The module does not remove credentials from old exports,
backups, or repository history. See the runbook for safe migration and checks.

## Contact mapping

Use an `email` element or map another element to `email` with custom data.
`firstname`/`first_name` and `lastname`/`last_name` map to `FIRSTNAME` and
`LASTNAME`. Included submission metadata maps `sid`, `completed`, `uri`, and
`remote_addr` to `SID`, `SUBMIT_DATE`, `FROM_FORM`, and `USER_IP` respectively.
Excluded metadata stays excluded. The corresponding custom attributes must
exist in Brevo, as with the previous handler.

The Deleted checkbox retains the previous contact upsert behavior. It does
not delete a Brevo contact. Leave it disabled unless that behavior is wanted.

## Tests

From the project root, with development dependencies installed:

```bash
vendor/bin/phpunit -c "$PWD/web/core/phpunit.xml.dist" web/modules/custom/webform_brevo/tests/src/Unit
```

These unit tests use the actual SDK with mocked HTTP responses and require
neither a database nor Brevo credentials. They cover rendering, API failures,
successful delivery, state selection, and installation handover. Browser and
active-configuration checks are documented in the runbook.
