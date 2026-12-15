# LMS Content Sync

This optional module teaches Single Content Sync how to handle LMS's
`lms_reference` field. A lesson export includes its referenced activities and
their content. Each reference keeps its original order and `data` map, such as
`max_score`. On import, references are resolved by entity UUID so activity IDs
may differ between sites. The same processor also handles the course-to-lesson
`lms_reference` field, exporting only lesson UUID references for LMS courses.

Enable `lms_content_sync` on both sites and enable the relevant entity types and
bundles in Single Content Sync settings. Export the lesson again after enabling
this module: earlier exports contain only numeric `target_id` values and are
intentionally rejected by this processor. Inspect a new lesson export for
`base_fields.activities` entries containing `entity`, `uuid`, `entity_type`,
`base_fields`, and `custom_fields`, alongside each item's `data`.
Full course, lesson, and activity payloads must each have a scalar
`base_fields.langcode` such as `en`. Re-export after installing this update;
older exports with a list under `langcode` cannot be imported safely.

## Course transfers

LMS courses are Group entities. Enable export for **Group** and the LMS course
bundle (`lms_course`), along with the lesson and activity bundles. Group
relationships are not required for the course's `lessons` field. The Group
base-fields processor uses the same scalar-language correction as lessons and
activities. Its language normalization applies to all exported Group bundles
because Single Content Sync selects this processor by entity type.

After deploying this processor, run `drush cr` on both sites and generate a
**fresh course export on the source**. No database update is required. Existing
course YAML with an array-valued `base_fields.langcode` must be re-exported;
clearing caches on the destination alone does not repair that file. The earlier
failure occurs in `ContentImporter::prepareContentLanguage()` before base-field
mapping, so changing only import field mapping cannot fix it.

Course exports contain course settings and **references to existing lessons**,
not nested lesson/activity payloads. This applies only to the `lessons` field
of an LMS `CourseInterface` entity targeting `lms_lesson`. Other reference fields
retain their full-content export behavior. Each course lesson entry retains
its `data` map, order, and repeated references, and has this shape:

```yaml
entity:
  uuid: 12345678-1234-4234-8234-123456789abc
  entity_type: lms_lesson
  bundle: lesson
data: { }
```

The `bundle` and `data` values reflect the actual source lesson and reference
settings. Reference entries omit `base_fields` and `custom_fields`. The exporter
does not visit lesson content or gather lesson assets through these entries.
Standalone lesson exports still include full activities and optional assets.
Course-owned fields, such as an image, can still reference files or other
content; this change does not make every course field reference-only.

**Import lessons first, then courses.** The importer resolves each lesson UUID
to its existing destination ID without importing or saving that lesson. A
missing lesson raises an error naming its UUID and reference position; no
placeholder is created. Matching a course UUID updates that course. Its lesson
list is replaced with the exported list, preserving order and per-reference
data; it is not appended to the destination list. A course with no lessons
exports an empty list, still subject to LMS's normal course constraints.

Re-export courses to obtain the smaller reference-only format. Older
hierarchical exports remain importable and can still update nested lesson and
activity content. Selecting or omitting assets does not change which reference
format is used. Missing files referenced by other course fields can still
require a ZIP containing assets or trusted-host configuration.

Test one course on a backed-up staging site first. Inspect the root
`entity_type: group` payload, scalar `base_fields.langcode`, and reference-only
`base_fields.lessons` entries. After importing the lessons, import the course
and compare course settings, ordered lesson UUIDs, reference data, and playback.
Confirm lesson content/revisions are unchanged by the course import, and
repeat it to check UUID reuse. Test a missing lesson UUID on staging and confirm
the import fails clearly without creating a placeholder lesson. Memberships,
enrollments, commerce entitlements, and learner progress are not included in
this transfer workflow. Whole-course runtime validation remains pending;
the previously accepted runtime test covered a single lesson.

Import a newly exported lesson on a staging copy first. Single Content Sync
updates an existing referenced entity when its UUID matches and otherwise
creates it. This plugin does not export historical revisions. It rejects
missing references instead of creating placeholder activities or lessons.

## Processor tests

In a checkout with Drupal's development/test dependencies installed:

```bash
vendor/bin/phpunit -c web/core web/modules/custom/lms_content_sync/tests/src/Unit
```

Coverage includes reference-only course exports, order and per-reference data,
repeated references, full exports for other fields, destination UUID resolution,
missing source/destination lessons, and older hierarchical course imports.
These tests exercise the processor with mocked entity storage; they do not
establish a live whole-course import pass.
