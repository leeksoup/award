# Webform Brevo SDK upgrade plan

Recorded: 2026-12-14.
Status: planned; SDK migration has not been implemented.

## Purpose and priority

Migrate `webform_brevo` from `getbrevo/brevo-php` 1.x to the current SDK
generation without changing how existing Webforms enroll or update contacts.
This is an SDK migration: the contact endpoint remains `POST /v3/contacts`.

The proposed target is SDK 6.1.0, published on 2026-12-14. Recheck the current
release, advisories, dependencies, and migration notes when resuming; use a
reviewed Composer constraint and lock the exact tested release.

The direct Packagist security-advisory query on 2026-12-14 returned no published
advisories for `getbrevo/brevo-php`. This is not a security audit or proof that
1.0.2 has no vulnerabilities. Brevo's published support statement says the
legacy 1.x line receives critical security fixes only, with no new features.
Remaining temporarily on the installed SDK is therefore a maintenance choice,
not a response to a presently identified SDK vulnerability. A new advisory or
support-policy change requires reassessing this priority.

Relative to the [entitlement security remediation plan](commerce_lms_entitlements_security_remediation_plan.md):

| Work | Priority relative to this SDK upgrade |
| --- | --- |
| Known Drupal/module vulnerabilities and the Webform compatibility repair | First: preserve a working, security-updated site. |
| Item 8: staging validation and deployment of VIP entity protection | Higher when VIP registration is exposed; validate before relying on that boundary. |
| Item 9: staging validation and deployment of financial transition protection | Higher: concurrent requests can have financial and authorization effects. |
| Item 5: actual renewal-boundary verification | Higher when due; resolve failures affecting paid access promptly. |
| Exposed production credentials or unresolved live payment/access incidents | Higher; address confirmed exposure or customer impact immediately. |
| Restricted admin permissions, generic unexpected-error messages, HTTP timeouts | Useful hardening; small fixes can precede or accompany the next security slice. |
| Retention/minimal-payload work, sandbox record cleanup, unused campaign configuration | Schedule according to exposure and operational impact; these need not all finish before this migration. |
| Order-deletion lifecycle | Prioritize before ordinary deletion of subscription-backed orders; do not substitute blind cleanup for it. |

Default sequence: complete the security-update deployment, validate and deploy
items 8 and 9, and schedule this migration as a separate release. Perform
renewal checks when their billing boundary becomes available. The SDK upgrade
does not need to wait for every lower-priority retention or cleanup task.

## Verified starting point

- Root and module Composer manifests currently require SDK `^1.0`; the working
  lock file selects 1.0.2.
- The inspected working dependency set contains Drupal 10.6.23 and Webform
  6.3.2. Preserve the site owner's in-progress Composer changes rather than
  including them silently in the SDK patch.
- Commit `a9394ce` repairs the Webform 6.3.2 validator signature and avoids
  calling Remote Post's custom-options validator for absent Brevo form fields.
- That repair passed 29 tests/113 assertions against Webform 6.3.1 and 6.3.2
  using an isolated runtime. The site owner subsequently reported the staging
  test succeeded. These results cover the current SDK, not SDK 6.x.
- The actual credential is supplied from a restricted file outside the web
  root using per-form/per-handler overrides in local settings. Applicable
  stored/exported key values were cleared by the site owner.
- Local source search found legacy Brevo SDK usage in this custom module,
  its tests, and the old ignored reference handler. Recheck the deployed
  codebase and installed dependency graph before replacing the package.

## Behavior to preserve

- Plugin ID `brevo`, handler instance IDs, Webform IDs, list IDs, and field
  mappings remain stable; no handler recreation is intended.
- Existing contacts are updated using `updateEnabled: true`; new contacts are
  created in the configured list. Do not enable contact merging or change
  subscription/consent fields as part of this migration.
- Preserve first/last name aliases, metadata exclusions, custom-data mapping,
  submission-state controls, and the current Deleted-state upsert behavior.
- Summary/settings rendering makes no Brevo API calls.
- Each handler uses its own effective API key, with empty overrides failing
  closed instead of falling back to an old stored key.
- Externally managed key fields stay blank/disabled; settings saves and
  serialized/exported configuration contain no external secret.
- Webform receives meaningful HTTP responses for its status-specific messages,
  redirects, debugging, and response tokens. HTTP 204 remains an empty success.
- Logs and ordinary submitter output contain neither credentials nor contact
  request bodies. Detailed debugging remains restricted to administrators.
- Native Symfony Mailer/SMTP delivery is outside this task.

## Implementation sequence

### 1. Establish the dependency baseline

Inspect `git status`, current commits, Composer manifests/lock, PHP version,
and the deployed Webform release. Reconcile the site owner's dependency-update
baseline before generating a focused SDK diff. Do not commit unrelated updates.
Review any remaining old contrib handler copies or other code using
`Brevo\Client\...`; Composer installs only one version of this package.

Use a disposable runtime to resolve the target SDK with the project's PHP,
Drupal/Guzzle, and PSR versions. SDK 6.1 requires PHP 8.1+, a PSR-18 HTTP client,
PSR-17 factories, HTTP discovery, and a multipart helper. The currently
inspected PHP 8.4/Guzzle 7/PSR HTTP Message 2 combination appears compatible,
but a real Composer resolution check remains required. The SDK's own PHPUnit
12 development requirement does not require upgrading this project's PHPUnit.

### 2. Prove HTTP and SDK behavior before adapting production code

Use the published SDK release and mocked HTTP; no real credentials are needed.
Verify request serialization and handling of 201 JSON, 204 empty, 400/401,
429, 5xx, redirects, malformed bodies, and connection failures.

The SDK's public `contacts->createContact()` returns
`?Brevo\Contacts\Types\CreateContactResponse`, not the legacy
`[model, status, headers]` tuple. Its implementation reads the response stream.
Prototype a small transport adapter that preserves the actual PSR response,
including a readable body after SDK parsing, for the module's existing
`ResponseInterface` contract. Do not infer all success statuses from whether
the SDK returned an object or NULL.

The SDK also treats some 3xx statuses as success. Preserve the custom module's
strict 2xx rule and do not follow redirects with the API credential.

### 3. Update the contact adapter and request boundary

Keep SDK types inside `BrevoContactClient`. The handler should pass its contact
payload (email, attributes, list IDs, update flag), and the adapter should build
`Brevo\Contacts\Requests\CreateContactRequest` internally. This removes the
legacy `CreateContact` import from the handler and confines future SDK changes.

Use API-key authentication with the handler's effective secret. SDK 6.x uses
`Brevo\Brevo` and named constructor options. Its constructor can also discover
OAuth credentials from environment variables; verify that ambient server
settings cannot silently change which credentials/account this integration
uses. Introducing OAuth is not part of this task.

Reuse Drupal's injected HTTP client. Add explicit connect/total timeouts at the
transport layer and set SDK `maxRetries` to zero initially, preserving the
existing number of delivery attempts during an interactive submission. SDK
6.1 otherwise defaults to two retries. Test HTTP error handling with timeouts
enabled: its Guzzle timeout path uses `send()`, whose default `http_errors`
behavior can otherwise turn an API error into a transport exception. Ensure
normal 4xx/5xx responses remain available for accurate status handling.

No new queue, automatic retry workflow, public endpoint, or request-options
configuration is required by this migration. Do not patch the vendor SDK.

### 4. Adapt failures without exposing secrets

- Catch `Brevo\Exceptions\BrevoApiException`; obtain HTTP status through
  `getCode()` and the response body through `getBody()`.
- Handle `Brevo\Exceptions\BrevoException` with its previous exception to
  distinguish wrapped network failures from response-deserialization failures.
- Preserve actual HTTP error statuses and raw responses where available.
  Use controlled 503 responses for connectivity/missing-key failures and a
  controlled upstream-error response for malformed success bodies.
- Treat provider error bodies as opaque data. SDK 6.1 changes one 500-error
  model's fields; avoid depending on a universal `message`/`code` shape.
- Never log full exception strings or request headers/bodies containing the
  API key or personal data.

### 5. Update dependency declarations and installation checks

Update the root `composer.json`, module `composer.json`, and root lock file
together. Keep the change restricted to the SDK and required dependencies.
Change `webform_brevo_requirements()` to recognize the new SDK class instead
of the removed `Brevo\Client\Api\ContactsApi` class. Review the supported
Webform/PHP constraints and update the README/runbook to match tested support.

The proposed change requires no schema update, configuration rename, new
permission, or change to the private secret file. Confirm that remains true
after the implementation rather than adding a migration hook unnecessarily.

### 6. Regression and staging validation

Retain the existing 29-case regression baseline, adapting SDK-specific tests
and adding coverage for:

- New contact creation and repeated upsert with exact outgoing payload/list.
- Numeric/string/date attribute serialization and excluded metadata.
- Original HTTP status, headers, body, and Webform response tokens/messages.
- Empty 204 responses, unexpected redirects, and malformed JSON.
- Invalid/missing keys, 429/5xx, timeouts, and wrapped connection failures.
- Exactly the intended number of requests with automatic retries disabled.
- Distinct handler credentials, including empty-override failure and no
  accidental authentication from unrelated environment variables.
- Offline settings rendering and externally managed settings saves with
  clean exports; no SDK deprecations under the site's PHP 8.4 runtime.
- Existing Webform 6.3.2 validation compatibility and the supported release
  available when implementation resumes.

Repository checks include `git diff --check`, PHP lint, Composer validation,
Composer advisory audit, applicable coding standards, and PHPUnit. Unit tests
do not require a database or Brevo credentials. With installed dependencies:

```bash
vendor/bin/phpunit -c "$PWD/web/core/phpunit.xml.dist" web/modules/custom/webform_brevo/tests/src/Unit
composer validate --no-check-publish
composer audit --locked
```

On staging, use the actual external-key override and a dedicated contact to
verify creation, repeated update, list membership, and attributes. Save an
ordinary handler setting; confirm the stored/exported key remains empty and
another submission succeeds. Test configured response tokens/messages where
used. Confirm no console output, secret disclosure, or PHP errors.

## Delivery, deployment, and rollback

Deliver focused commits, an external `git format-patch` file, and copyable
application instructions, following the repository workflow. Update this
plan's status with actual dependency versions and test results.

Deploy module code, `composer.json`/lock, and the matching vendor dependencies
as one coordinated release, then rebuild Drupal caches. No module reinstall
is intended. Avoid running a new SDK with the old handler/adapter or the new
module with the old SDK. Verify availability on the real deployment path before
restoring normal submissions.

Retain the previous tested code and Composer lock. Roll back the code and
dependencies together and rebuild caches; configuration and secret-file paths
should not require rollback. Contacts already delivered to Brevo remain there.

Acceptance: all regressions pass on the target dependency set, staged browser
delivery and settings saves pass, secrets stay out of exports/logs, and the
deployment/rollback instructions are reviewable. None of those SDK 6.x
acceptance checks are claimed complete by this planning document.

## Sources checked on 2026-12-14

- [Brevo PHP SDK and migration guidance](https://developers.brevo.com/guides/php).
- [SDK changelog, including 6.1.0](https://developers.brevo.com/guides/php/changelog).
- [Published Composer package metadata](https://repo.packagist.org/p2/getbrevo/brevo-php.json).
- [SDK support statement](https://github.com/getbrevo/brevo-php#migration-from-v1x).
- [Contact endpoint and API-key authentication](https://developers.brevo.com/reference/create-contact).
- [Released ContactsClient source](https://github.com/getbrevo/brevo-php/blob/781bf1b2463966069e8c5ae93d455c6f4f0c76c7/src/Contacts/ContactsClient.php).
- [Released retry/timeout implementation](https://github.com/getbrevo/brevo-php/blob/781bf1b2463966069e8c5ae93d455c6f4f0c76c7/src/Core/Client/RetryDecoratingClient.php).
- [Packagist advisory query](https://packagist.org/api/security-advisories/?packages%5B%5D=getbrevo%2Fbrevo-php).
