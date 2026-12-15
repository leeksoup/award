# Move the custom Brevo handler out of Webform

The separate [SDK upgrade plan](webform_brevo_sdk_upgrade_plan.md) tracks the
planned SDK 1.x to 6.x migration. It has not been implemented.

## Webform 6.3.2 compatibility repair

Webform 6.3.2 adds a `void` return type to Remote Post's configuration validator.
The Brevo override must declare the same return type or PHP refuses to load
the class, preventing Drupal from bootstrapping. The updated parent validator
also requires Remote Post's `custom_options` form element, which the Brevo
form does not provide. Brevo now validates its own list ID without invoking
that Remote Post-only validation. API calls use the SDK adapter and do not
consume Remote Post custom HTTP options.

Deploy the updated `WebformBrevoHandler.php` before running `drush cr`.
No schema update, module reinstall, configuration import, or dependency
rollback is required for this repair. Existing file-based credential overrides
remain in place. Verify that Drupal loads, the Brevo settings form saves with
its externally managed key field blank/disabled, and a test submission still
creates or updates a contact. Confirm the stored key remains empty afterward.

The unit suite passed 29 tests and 113 assertions against both the released
Webform 6.3.2 source and the supplied 6.3.1 reference source, using Drupal
10.6.23 and Brevo SDK 1.0.2 in an isolated runtime with mocked HTTP. The tests
cover class loading, settings validation without the custom-options element,
invalid list IDs, external-key preservation, and contact delivery. These are
repository checks, not confirmation of deployment on the affected site.

On 2026-12-14 the site owner reported the compatibility repair's staging test
succeeded. The installed SDK remains 1.0.2; this does not validate the proposed
SDK 6.x migration.

## Deployment

This module replaces the custom `brevo` plugin previously placed at
`web/modules/contrib/webform/src/Plugin/WebformHandler/WebformBrevoHandler.php`.
The plugin ID stays `brevo`, so existing handler instances and settings remain
in place. No handler needs to be deleted or recreated.

1. Back up the database and active Webform configuration. Treat configuration
   backups as private: the existing handler stores its API key in configuration.
2. Deploy `web/modules/custom/webform_brevo`. Keep the previous custom plugin
   file in place for this first step. The root Composer requirement already
   includes `getbrevo/brevo-php`; use the normal Composer deployment if vendor
   dependencies are missing.
3. From the site root, enable the new module and rebuild caches:

   ```bash
   drush en webform_brevo -y
   drush cr
   ```

   Installation resaves Webforms containing a Brevo handler to recalculate the
   plugin's module dependency. Handler instance IDs and settings are preserved.
   A definition-alter hook selects the new implementation while both plugin
   files exist, regardless of discovery order.
4. Verify the selected definition; this prints no credentials:

   ```bash
   drush php:eval '$d = \Drupal::service("plugin.manager.webform.handler")->getDefinition("brevo"); print $d["class"] . PHP_EOL . $d["provider"] . PHP_EOL;'
   ```

   Expected output:

   ```text
   Drupal\webform_brevo\Plugin\WebformHandler\WebformBrevoHandler
   webform_brevo
   ```

5. Open each affected Webform's Settings → Emails / Handlers. Verify its
   existing handler instance, list ID, state checkboxes, and custom data.
   Verify the affected Webform's configuration now includes
   `webform_brevo` in `dependencies.module`. Do not publish an export containing
   its API key.
6. Move the old custom plugin file out of the Webform contrib directory to a
   backup outside the web root. This file was supplied as reference material
   and is not removed by this patch. Run `drush cr` and repeat the definition
   check and settings-page check. The new module now owns the plugin fully.
7. Include the enabled module and affected Webform dependency changes in the
   site's usual configuration deployment workflow. On another environment,
   deploy the module code before importing configuration that depends on it.

This is a new module installation; there is no update hook to run for this
change. Cache rebuild alone does not enable the module.

## Site validation

Use development or staging and a dedicated test form/contact.

1. Confirm both the handler list and its settings form open while the current
   API key is disabled. Rendering must not make a Brevo API call.
2. Activate or replace the disabled API key in Brevo, then configure the
   file-based override described below. The code change cannot enable a key
   rejected by Brevo. Inline key entry remains available for compatibility,
   but stores the credential in exportable configuration.
3. Submit a completed test submission. Confirm it is saved, the contact is
   created in the configured Brevo list, and mapped attributes are correct.
   Submit again for the same email and confirm an update succeeds.
4. Where used, verify custom field mappings and response tokens. A contact
   creation response can contain `id`; an update may return HTTP 204 without
   response data. Verify configured status-specific messages and error redirects.
5. Disable the Completed checkbox on the test handler and submit again.
   Confirm no Brevo contact is created or updated. Restore the intended states.
   Updated and Deleted only send requests when explicitly enabled. Deleted
   still upserts the contact; it does not delete the CRM contact.
6. On the test handler only, temporarily use an invalid key at its configured
   source (the external file when overridden). Submission should
   follow Webform's configured error message/redirect behavior, with a generic
   HTTP 401 log entry, and no PHP fatal error. Confirm the handler settings
   remain accessible. Restore the working key and turn debugging off.
7. If debugging is enabled for diagnosis, confirm ordinary submitters see no
   SDK debug output. Detailed response diagnostics require `administer webform`.

The unit suite can be run from the repository root:

```bash
vendor/bin/phpunit -c "$PWD/web/core/phpunit.xml.dist" web/modules/custom/webform_brevo/tests/src/Unit
```

No `SIMPLETEST_DB` is needed for these unit tests. Local verification used
Drupal 10.6.15, the supplied Webform 6.3.1 source, and Brevo SDK 1.0.2 in an
isolated test runtime with mocked HTTP. It does not establish successful live
contact delivery or validation of active site configuration.

## Credentials outside exported configuration

This follow-up requires deploying the changed module code and running
`drush cr`. There is no new update hook, schema change, or module to enable.
Existing overrides remain in place. No file path is stored by the handler.

1. Create a directory outside every public document root with permissions
   `0700`. Put only the Brevo API key in a file inside it with permissions
   `0600`. Ownership must allow both web PHP and Drush to read it. Verify
   through a web request with dummy content first; shell access alone does
   not establish web PHP access. Remove the diagnostic afterward.
2. Add the following inside the existing PHP section of the site's
   `settings.local.php`, if included by `settings.php`, or in `settings.php`
   after other settings includes. Replace `FORM_ID`, `HANDLER_ID`, and the
   example file path. Do not paste the actual secret into PHP or YAML.

   ```php
   $brevo_key_contents = @file_get_contents('/absolute/private/path/brevo-api-key');
   $config['webform.webform.FORM_ID']['handlers']['HANDLER_ID']['settings']['api_key']
     = $brevo_key_contents === FALSE ? '' : trim($brevo_key_contents);
   unset($brevo_key_contents);
   ```

   A failed read supplies an empty override and prevents fallback to an old
   database key. An unavailable secret produces a controlled HTTP 503 failure
   when a configured submission state attempts delivery. No other form or
   handler instance inherits this override automatically.
3. Rebuild caches. Verify the override without printing its value:

   ```bash
   drush cr
   drush php:eval '$c = \Drupal::config("webform.webform.FORM_ID"); echo $c->hasOverrides("handlers.HANDLER_ID.settings.api_key") ? "Override active\n" : "Override missing\n";'
   ```

4. Submit a test form through the browser and confirm contact delivery.
5. Clear any existing stored credential explicitly, rather than waiting for
   a future handler save:

   ```bash
   drush config:set webform.webform.FORM_ID handlers.HANDLER_ID.settings.api_key '""' --input-format=yaml -y
   drush cr
   drush config:get webform.webform.FORM_ID handlers.HANDLER_ID.settings.api_key
   ```

   The last command should show an empty value. Do not add
   `--include-overridden`, which would display the secret.
6. Open the handler's settings. The key field should be blank, disabled, and
   labeled as managed externally. Change an ordinary setting (such as the
   handler description/notes) and save. Confirm the settings save succeeds,
   the raw `config:get` check remains empty, and another test contact reaches
   Brevo. Revert the ordinary setting if it was only changed for this check.
7. Regenerate the site's usual configuration export. Confirm the affected
   Webform YAML contains `api_key: ''`, including after the settings save,
   and contains no actual key. Check all Brevo handlers separately, including
   disabled ones. Previously generated exports and backups are not cleaned
   automatically. Keep secret files and local settings out of Git.

The site owner confirmed browser delivery using the file-based override and
cleared the stored keys before this follow-up. The additional settings-save
and export checks above remain required on the deployed version. Unit tests
exercise real Drupal config override objects with settings, module, empty,
and unrelated overrides, as well as SDK delivery after a settings save.

## Rollback

Keep the database/configuration backup and the previous custom plugin file.
For a full rollback, restore that file and the pre-install database/configuration,
restore the matching code, and rebuild caches. Uninstalling the new module
directly is not a configuration-preserving rollback: Webforms now depend on its
handler provider, and dependency removal can remove handler instances.
