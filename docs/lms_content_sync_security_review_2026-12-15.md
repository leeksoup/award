# LMS Content Sync: Single Content Sync 1.4.19 advisory review

Reviewed: 2026-12-15. Custom module baseline: commit `804c770`.

## Conclusion and scope

No custom implementation or bypass of the two vulnerabilities disclosed with
Single Content Sync 1.4.19 was found in `lms_content_sync`. With the patched
upstream module installed, custom nested-reference imports retain its file
validation and Layout Builder import protections. No production-code change
is required for these two advisories based on this review.

This conclusion is about the inspected source and tested dependency version,
not a guarantee that the module/site has no security issues. The existing
permission/access concerns in the
[October review](lms_content_sync_security_review.md) are separate and remain
relevant. No deployed site's installed files, roles, or update history were
inspected here.

The working lock file contains Single Content Sync 1.4.19. The official release
archive used for inspection/testing has SHA-1
`c97c5bb07d1644ad9f711a5939a8cec1791b2bd8`, matching that lock entry. The root
Composer constraint is `^1.4`; the custom module declares a dependency on
Single Content Sync without a security-specific minimum. The custom module
therefore does not itself enforce the fixed version. Both exporting and
importing installations must retain a security-supported upstream release;
for these advisories the fixed baseline is 1.4.19.

## Official disclosures

The [1.4.19 release](https://www.drupal.org/project/single_content_sync/releases/1.4.19)
lists two critical fixes, affecting versions before 1.4.19:

| Advisory | Disclosed issue | Result for the custom module |
| --- | --- | --- |
| [SA-CONTRIB-2026-274 / CVE-2026-118561](https://www.drupal.org/sa-contrib-2026-274) | Insufficient validation of imported file sources/destinations, allowing unsafe file writes, local-file disclosure or server-side requests | File and ZIP handling remains in patched upstream services; no custom bypass found |
| [SA-CONTRIB-2026-275 / CVE-2026-118562](https://www.drupal.org/sa-contrib-2026-275) | Untrusted imported data can reach PHP-object deserialization | Custom code does not deserialize PHP objects or override layout imports; nested content retains the upstream fix |

Both advisories require `import single content` permission. The release directs
operators to run database updates and rebuild caches after upgrading, restrict
that permission to highly trusted roles, and explicitly configure trusted
hosts if remote downloads are required. A custom-module cache rebuild alone is
not a substitute for completing the upstream upgrade's updates.

## File source/destination validation: trace

The custom module consists of the LMS reference field processor, scalar-language
base-fields processors for lessons/activities/Groups, and their tests. It adds
no upload form, route, archive extraction, HTTP client, file writer, file
base-fields processor, or service replacement.

`LmsReference::importFieldValue()` checks the referenced entity type against the
field's target type and requires a UUID and an array-valued `data` map. A
crafted file entity cannot be substituted directly for a lesson/activity
reference without failing that check. Full referenced entities are passed to
upstream `ContentImporter::doImport()`; reference-only entries are looked up by
UUID. The custom code does not call file storage directly or bypass field
processors while importing nested lesson/activity content.

In upstream 1.4.19:

- `ContentImporter::importBaseValues()` chooses the applicable base-fields
  processor, and `setFieldValue()` chooses the applicable field processor.
- `Plugin/SingleContentSyncBaseFieldsProcessor/File.php` validates the
  destination before checking for an existing file or downloading a missing
  one. File existence is not a bypass of destination validation.
- `ImportFileManager` validates public/private URIs, path segments, extensions,
  configured local storage, and symlinks. Remote retrieval requires an exact
  trusted hostname, HTTP/HTTPS, standard ports, and no credentials/fragments;
  redirects are disabled, content is inspected, and downloads are size-limited.
- `ContentImporter::importFromZip()` checks archive member paths and symlinks
  before extraction. `importAssets()` uses the same destination/content
  protections before moving a ZIP asset.

The custom base-fields processors inherit
`GenericContentEntity::mapBaseFieldsValues()`, which delegates to upstream
`setFieldValue()`. Their only export override normalizes the language code.
They do not replace the file processor or its security checks. No other custom
module service/hook override for these import paths was found in the repository
search performed for this review.

The trusted-host and HTTP-200 errors seen during recent imports are consistent
with these upstream checks executing. They are not evidence of a custom bypass,
nor are they sufficient proof that all files/entities imported successfully.
The upstream batch's misleading completion message is a separate correctness
issue: it catches individual failures and may still announce completion.

## Object deserialization: trace

The release's Layout Builder fix removes imported `block_serialized` values
before storing inline-block configuration. Core's inline-block reader must not
receive an attacker-supplied serialized block object from an import. The
upstream layout processor supports current section arrays and its older section
representation while stripping that configuration in both cases.

No custom processor overrides the `layout_section` field type. Full nested
lesson/activity payloads pass through upstream field processing and retain that
protection. Reference-only course lesson entries do not import their lesson
content at all. Older hierarchical course imports also use upstream
`doImport()` and the same field processors.

The custom `LmsReference` code contains no `unserialize()`, `eval()`, executable
include of imported content, or alternative YAML decoder. It requires reference
`data` to be an array before assigning it. LMS's vendored `LMSReferenceItem`
does have a serialized-string compatibility branch, but custom imports reject
string-valued `data` before reaching it; that LMS branch additionally sets
`allowed_classes => FALSE`. Ordinary database serialization of the accepted
map is not the disclosed Layout Builder PHP-object injection path.

The export-side upstream layout processor still has restricted deserialization
for locally stored layout data. This review distinguishes that from passing
untrusted imported `block_serialized` into the core inline-block importer.

## Verification actually run

An isolated Drupal 10.6.23 / PHPUnit 9.6.39 SQLite environment was used, with
the unmodified official Single Content Sync 1.4.19 source. Upstream tests used
mock HTTP responses; no real external requests or customer data were used.

| Suite | Tests | Assertions | Coverage relevant here |
| --- | ---: | ---: | --- |
| Upstream `ImportFileSecurityTest` | 16 | 162 | Unsafe destinations/sources, disabled downloads, allowed hosts, redirects/non-200 responses, content checks, ZIP preflight/assets, symlinks, configured storage |
| Upstream `LayoutSectionImportTest` | 6 | 140 | Serialized-block canary remains inert, inline-block round trips and full imports, current/legacy section formats |
| Custom `LmsReferenceTest` | 8 | 21 | Course references, full exports/imports for other paths, UUID lookup, missing references and hierarchical-import compatibility |
| **Total** | **30** | **323** | **Passed** |

The upstream security suites exercise upstream processors. The custom unit
suite uses mocked persistence; it is not a combined full-site LMS/Group
security test. Custom-to-upstream delegation and metadata validation were also
traced statically. No live-site permission audit, browser penetration test, or
real-database LMS import is claimed. PHPCS is unavailable in this environment.
Temporary test dependencies/bootstrap files under `/tmp` are not deployment
artifacts.

## Remaining operational conditions and separate findings

- Install 1.4.19 or a subsequent security-supported release on every relevant
  site and complete that upstream release's database updates/cache rebuild.
- Keep import permission with highly trusted administrators. The earlier
  finding that nested imports lack per-entity create/update authorization is
  not resolved by these file/deserialization fixes. The earlier export/view
  authorization concern also remains outside this advisory review.
- Trust only the exact source hosts under the operator's control; a configured
  trusted source is an intentional remote-download capability. Prefer packaged
  assets where remote access is unnecessary or private files need credentials.
- Neither the course-reference-only change nor these upstream fixes guarantees
  transactional import rollback, eliminates sensitive data in exports, or
  imposes custom payload/depth limits. These are separate issues from the two
  disclosed critical vulnerabilities.
