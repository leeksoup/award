# LMS Content Sync

This optional module teaches Single Content Sync how to handle LMS's
`lms_reference` field. A lesson export includes its referenced activities and
their content. Each reference keeps its original order and `data` map, such as
`max_score`. On import, references are resolved by entity UUID so activity IDs
may differ between sites. The same processor also handles the course-to-lesson
`lms_reference` field.

Enable `lms_content_sync` on both sites and enable the relevant entity types and
bundles in Single Content Sync settings. Export the lesson again after enabling
this module: earlier exports contain only numeric `target_id` values and are
intentionally rejected by this processor. Inspect a new lesson export for
`base_fields.activities` entries containing `entity`, `uuid`, `entity_type`,
`base_fields`, and `custom_fields`, alongside each item's `data`.
The course, its lessons, and their nested activities must each have a scalar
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

A full course export includes its lessons and activities. UUID matches update
existing entities; this is not an append-only lesson attachment operation. The
course lesson list is replaced with the exported list, preserving its order
and per-reference data. Omitting assets does not omit nested lesson/activity
payloads. Only omit assets if the destination already has the required files;
remote file retrieval can also require trusted-host configuration.

Test one course on a backed-up staging site first. Inspect the root
`entity_type: group` payload and scalar `base_fields.langcode`, then compare
course settings, ordered lessons, activities, reference data, file links, and
playback after import. Repeat the import to check UUID reuse. Memberships,
enrollments, commerce entitlements, and learner progress are not included in
this transfer workflow. Whole-course runtime validation remains pending;
the previously accepted runtime test covered a single lesson.

Import a newly exported lesson on a staging copy first. Single Content Sync
updates an existing referenced entity when its UUID matches and otherwise
creates it. This plugin does not export historical revisions. It rejects
missing references instead of creating placeholder activities or lessons.
