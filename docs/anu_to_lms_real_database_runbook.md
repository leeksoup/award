# Anu LMS → Drupal LMS real-database runbook

## Purpose and current scope

This runbook began with the validated checklist-first migration slice and now
also covers the media/resource lesson-content slice:

1. Anu `lesson_checklist` paragraphs become Drupal LMS `checklist` activities.
2. Anu `module_lesson` nodes containing those checklists become Drupal LMS
   lessons with ordered activity references.
3. Approved YouTube/Vimeo section blocks become core Remote Video media
   entities, then text, video references, and audio blocks become `content`,
   `video`, and `audio` display activities. Resource document blocks are
   appended as links inside the immediately preceding checklist activity body.
   Heading blocks are used as names/titles for the immediately following
   supported activity; they are not standalone LMS activities. Divider and
   currently unsupported image blocks are ignored for heading adjacency.

This is a staging/verification procedure, not a production cutover runbook.
Commerce LMS entitlement setup is a separate operational slice: it uses
Commerce PayPal and PayPal subscription checkout for billing, and creates LMS
Class memberships only after verified purchase/subscription state. It does not
change this migration's import order or progress scope.
Images, scale/Likert questions, and complete learning paths are not runnable
yet. Single/multiple-choice and short/long-answer questions are available as a
staging slice. Treat all new activity types as requiring staging validation
before production use.

The source and destination are in the same active Drupal database. Always take
a restorable backup before running database updates or migrations.

Lesson-section activity discovery follows current lesson and assessment
paragraph references rather than paragraph parent metadata. Deleting a lesson
can retain its paragraphs in Drupal; those orphaned paragraphs are not
migration source rows and cannot block the import because of unsupported media.

## Preconditions

- Deploy the current repository revision.
- Confirm `web/modules/contrib/lms/lms.info.yml` reports LMS 1.1.18.
- Confirm `anu_to_lms_migrate`, `lms`, `migrate_plus`, `migrate_tools`, and
  `paragraphs` are enabled.
- Run this first on a recent staging copy of the real database.
- Ensure no content editors are changing lessons during the run.

Record the expected source totals before changing anything:

```bash
drush php:eval 'echo "lesson_checklist: ", \Drupal::entityQuery("paragraph")->accessCheck(FALSE)->condition("type", "lesson_checklist")->count()->execute(), PHP_EOL;'
drush php:eval 'echo "module_lesson: ", \Drupal::entityQuery("node")->accessCheck(FALSE)->condition("type", "module_lesson")->count()->execute(), PHP_EOL;'
```

The lesson migration intentionally includes only lessons that contain at least
one checklist, so its total can be lower than the total `module_lesson` count.

## 1. Back up the database

Create a timestamped dump outside the web root:

```bash
mkdir -p ../backups
drush sql:dump --gzip --result-file=../backups/pre-anu-to-lms-$(date +%Y%m%d-%H%M%S).sql
```

Verify that the dump exists and is nonempty before proceeding:

```bash
find ../backups -maxdepth 1 -name 'pre-anu-to-lms-*.sql.gz' -type f -size +0 -print
```

## 2. Enable maintenance mode

```bash
drush state:set system.maintenance_mode 1
drush cr
```

Keep the shell session open until maintenance mode has been disabled at the end
of the procedure.

## 3. Install code updates and rebuild caches

```bash
drush en anu_to_lms_migrate -y
drush updb -y
drush cr
```

Update `anu_to_lms_migrate_update_10003` converts target-facing names from the
earlier test bundle/field (`anu_checklist` and
`field_anu_checklist_body`) to reusable LMS names (`checklist` and
`field_checklist_body`). It preserves activity IDs so existing lesson
references and migration map entries remain valid.
Update `10015` removes stale migrated LMS activities from older lesson-section
test runs when their source paragraph bundle is no longer migrated and no
current LMS lesson references the activity. It intentionally does not delete
author-created LMS activities or currently supported migrated activities.
Update `10016` clears cached migration definitions so adjacent short/long
answer questions are discovered as grouped LMS `free_text` activities.
Update `10017` clears cached migration definitions so Anu text blocks migrate
to LMS Content activities using `filtered_html`; this preserves stored `<p>`
paragraph tags that Anu `minimal_html` strips at render time.
`lms_runtime` update `10001` creates the shared `lms_activity.body` storage,
copies checklist and content activity values with their text formats, and
switches their form/view displays. It retains the old fields for audit and
historical revisions. `anu_to_lms_migrate` update `10019` refreshes cached
migration definitions so any future checklist/content import writes `body`.
`lms_runtime` update `10002` labels both bundle instances `Body` so Views lists
the shared field consistently. After `drush updb -y` and `drush cr`, use the
Views field whose configuration is `table: lms_activity__body` and
`field: body`; `field_content_body` and `field_checklist_body` are the legacy
fields. This label update does not change activity values or revisions.
`lms_runtime` update `10003` copies legacy checklist and content values into
matching historical `body` revisions, preserving their revision IDs, languages,
and text formats. It does not replace an existing nonempty `body` value, so
edits made after update `10001` stay intact. Keep the legacy fields installed
until the revision audit below passes.
Update `10004` rejects a UUID mismatch between active and sync configuration
for the shared body storage and its two field instances. The runtime config
import subscriber rejects a plan that deletes shared body storage or any of
its field instances. A delete/create pair for the same field can detach
its data, even when the revision audit passed before import. On sites where
update `10001` has not run, it now gives newly created body config entities
the UUIDs already present in sync configuration.

The runtime module is already a dependency of the migration module, so its
field storage is installed before a fresh import. A post-migration site does
not need to rerun the Anu migrations for this change.

Before importing configuration that removes the legacy fields, review the
import preview. The shared `body` config names must **not** appear under
`Delete`. If they do, stop. Compare their `uuid` values in active
and sync configuration and reconcile them on a database copy before importing.
Do not solve the mismatch by allowing the body storage to be deleted. Run
`drush updb -y` before `drush cim -y`, and repeat both body audits below on
the target database before the import. If an import has already replaced the
body storage, stop cron/field purge, snapshot the affected database, and prefer
restoring a pre-import database backup into an **empty database**. Importing a
backup over an existing database can leave `field_deleted_data_*` and
`field_deleted_revision_*` tables from the failed import. A later import may
then fail when Drupal tries to rename a legacy field table to one of those
existing names. Drupal can purge deleted field tables during cron, so preserve
the failed database for investigation before replacing it. After the clean
restore, confirm the colliding deleted-field table names are absent before
running updates or importing configuration. Do not drop individual tables on
the live, partially imported database as a substitute for a clean restore.
The same database can be reused by taking the site offline, verifying the
target connection and backup, running `drush sql:drop -y` to remove **all**
tables, and then importing the pre-update backup. `sql:drop` leaves the
database itself in place.

On a staging copy of a post-migration site, back up the database, deploy the
code, then run `drush updb -y` and `drush cr`. The runtime update stops with an
activity ID and language code if an existing `body` conflicts with the old
field or an activity has no body. Resolve that content before retrying the
update. Do not run `migrate:import --update` for this field conversion.

Audit every current translation after the update. This command must print
`missing:0`; old fields remain installed until this has been checked. An edited
`body` value may legitimately differ from the retained legacy value:

```bash
drush php:eval '
$storage = \Drupal::entityTypeManager()->getStorage("lms_activity");
$missing = 0;
foreach (["checklist" => "field_checklist_body", "content" => "field_content_body"] as $bundle => $old_field) {
  $ids = $storage->getQuery()->accessCheck(FALSE)->condition("type", $bundle)->execute();
  foreach ($storage->loadMultiple($ids) as $activity) {
    foreach (array_keys($activity->getTranslationLanguages()) as $langcode) {
      $translation = $activity->getTranslation($langcode);
      if (!$translation->get($old_field)->isEmpty() && $translation->get("body")->isEmpty()) {
        echo "missing body activity:", $activity->id(), " language:", $langcode, PHP_EOL;
        $missing++;
      }
    }
  }
}
echo "missing:", $missing, PHP_EOL;
'
```

Also open checklist and content activity edit/playback pages and verify their
text and formatting. The old field storage is intentionally retained, including
historical revision values. Discussion Prompt still uses its own prompt field;
its conversion is a separate slice.
Update `10001` copied only the then-current activity revision. The LMS revision
history page can still show earlier revisions because the entity and old fields
remain revisionable. Update `10003` fills historical `body` rows from those old
fields. Audit the result before deleting either legacy field.

For one representative checklist or content activity, inspect the actual values
on each revision. Replace `ACTIVITY_ID` with its numeric ID:

```bash
drush php:eval '
$id = ACTIVITY_ID;
$storage = \Drupal::entityTypeManager()->getStorage("lms_activity");
$vids = \Drupal::database()->select("lms_activity_revision", "r")
  ->fields("r", ["vid"])
  ->condition("id", $id)
  ->orderBy("vid")
  ->execute()
  ->fetchCol();
foreach ($vids as $vid) {
  $activity = $storage->loadRevision((int) $vid);
  $old_field = $activity->bundle() === "checklist" ? "field_checklist_body" : "field_content_body";
  echo "revision:", $vid,
    " body:", ($activity->get("body")->isEmpty() ? "empty" : "set"),
    " legacy:", ($activity->get($old_field)->isEmpty() ? "empty" : "set"),
    PHP_EOL;
}
'
```

For every checklist and content revision, the `body` value should now be set
whenever the corresponding legacy value is set. A newer revision may legitimately
have a different `body` value because update `10003` preserves existing body
edits rather than replacing them with a stale legacy value.

Audit all historical revisions and translations before removing the old fields.
This command must print `missing:0`:

```bash
drush php:eval '
$storage = \Drupal::entityTypeManager()->getStorage("lms_activity");
$vids = \Drupal::database()->select("lms_activity_revision", "r")
  ->fields("r", ["vid"])
  ->execute()
  ->fetchCol();
$missing = 0;
foreach ($vids as $vid) {
  $activity = $storage->loadRevision((int) $vid);
  $old_field = match ($activity->bundle()) {
    "checklist" => "field_checklist_body",
    "content" => "field_content_body",
    default => NULL,
  };
  if ($old_field === NULL) {
    continue;
  }
  foreach (array_keys($activity->getTranslationLanguages()) as $langcode) {
    $translation = $activity->getTranslation($langcode);
    if (!$translation->get($old_field)->isEmpty() && $translation->get("body")->isEmpty()) {
      echo "missing body activity:", $activity->id(), " revision:", $vid, " language:", $langcode, PHP_EOL;
      $missing++;
    }
  }
}
echo "missing:", $missing, PHP_EOL;
'
```

Verify that there are no pending database updates:

```bash
drush updatedb:status
```

### Optional: audit Group 3 upgrade state

If the site needed manual intervention during the Group 2 to Group 3 upgrade,
run the read-only audit before repairing course access or memberships:

```bash
drush group3-schema-repair:audit
drush group3-schema-repair:audit USER_ID
```

The optional `USER_ID` form also reports that user's membership, explicit
Group roles, and `view`/`take`/`update` access on each migrated course. The
audit checks for stale Group 2 config references, malformed Group role config,
missing `group_roles` field storage or instances, orphan role-reference rows,
and migrated-course owner membership/access drift.

If the only reported issue is stale `group_content` references in Views, repair
those Views with:

```bash
drush group3-schema-repair:repair-views
drush cr
drush group3-schema-repair:audit USER_ID
```

If the Group 2 to Group 3 update is stuck at `group_update_10305` with
`Attempt to create a field without a field_name`, first confirm the installed
field definition repository is in the failed middle state:

```bash
drush php:eval '$repo = \Drupal::service("entity.last_installed_schema.repository"); echo "group_content fields=", count($repo->getLastInstalledFieldStorageDefinitions("group_content")), PHP_EOL; echo "group_relationship fields=", count($repo->getLastInstalledFieldStorageDefinitions("group_relationship")), PHP_EOL;'
```

If that prints old `group_content` definitions and zero `group_relationship`
definitions, repair the missing installed Group 3 definitions before rerunning
updates:

```bash
drush en group3_schema_repair -y
drush cr
drush group3-schema-repair:repair-repository
drush updb -y
drush cr
drush group3-schema-repair:repair-group-roles-storage
drush en anu_to_lms_migrate -y
drush cr
drush group3-schema-repair:repair-views
drush group3-schema-repair:repair-stale-config
drush group3-schema-repair:repair-group-roles-instances
drush group3-schema-repair:repair-group-roles-table
drush cr
drush group3-schema-repair:audit USER_ID
```

Do not run this repair when `group_relationship` installed definitions already
exist; the command refuses that state to avoid overwriting a partially repaired
schema repository. The `group3_schema_repair` module intentionally has no Anu
or LMS dependency, so it can be enabled on a restored pre-migration database
before `anu_to_lms_migrate` is available.

If the audit still reports stale non-View Group 2 config names after
`repair-stale-config`, inspect the exact config names before deleting them. Do
not delete broad `group_content` config blindly; confirm whether each object
has a valid Group 3 replacement or belongs to a module that should be upgraded
or disabled.

### Optional: enable LMS student management

The LMS `Students` tab and `Add student` action are provided by the optional
`lms_classes` module. Enable it before expecting course-level student
management UI:

```bash
drush en lms_classes -y
drush updb -y
drush cr
```

Update `10018` grants migrated course teacher roles the LMS Classes student
permissions and creates one default class for each existing migrated course
that has no class yet. Without a class, the course can show Group's generic
Members page but cannot use the LMS Students workflow.

If `lms_classes` was enabled after update `10018` already ran, use the
rerunnable repair command instead:

```bash
drush anu-to-lms:repair-students
drush cr
```

### Optional: clean progress from deleted staging courses

Do not delete and recreate migrated course groups on a database that contains
learner progress. LMS progress entities retain the original Group ID, so a
deleted course can cause a lesson edit form to fail with `The course doesn't
exist anymore.` This recovery discards only progress for Groups that no longer
exist or are no longer LMS Courses. Review the report before running the
destructive form:

```bash
drush anu-to-lms:repair-orphaned-progress
drush anu-to-lms:repair-orphaned-progress --delete
drush cr
```

The command deletes the orphaned course statuses through LMS's entity APIs and
drains the LMS cleanup queue, which removes their lesson statuses and answers.

For LMS Course groups that were not created by the Anu migration, pass a
specific course ID or repair every LMS course:

```bash
drush anu-to-lms:repair-students --course-id=13
drush anu-to-lms:repair-students --all-courses
drush cr
```

### Optional: enable Forum Prompt activities

The reusable Forum Prompt feature lives in `lms_forum_prompt`, not in the Anu
migration module:

```bash
drush en lms_forum_prompt -y
drush cr
drush config:get lms.lms_activity_type.forum_prompt
drush config:get field.field.group.lms_course.field_default_forum
```

After enabling it, edit any course that will contain Forum Prompt activities
and choose a Default forum. If no forum terms exist yet, create one at
`/admin/structure/forum`. Place the `Forum Prompt return link` block on forum
topic pages if students should see the return link after following a prompt.

### Optional: enable Discussion Prompt activities

The reusable Discussion Prompt feature lives in `lms_discussion_prompt`. It
creates LMS `discussion_prompt` activities backed by group-attached
`discussion` nodes with comments enabled:

```bash
drush en lms_discussion_prompt -y
drush updb -y
drush cr
drush config:get lms.lms_activity_type.discussion_prompt
drush config:get group.relationship_type.lms_course-group_node-discussion
drush config:get views.view.course_discussions
```

The module grants LMS Course insider/individual roles permission to view
discussion group-node relationships and entities. Roles that can edit the
course or administer members also receive create/update/delete permissions for
discussion group-node content.
Update `10002` installs or repairs the Course Discussions tab at
`/group/{group}/course-discussions`. The View uses
`group_relationship_field_data.gid` as the course contextual filter, requires
the `gc__node` relationship, and filters to
`lms_course-group_node-discussion` relationships for published `discussion`
nodes.
Update `10003` grants discussion relationship and entity view permissions to
non-anonymous LMS Course roles that can already view or take the course, and
uses the relationship permission for the tab access check. Course-editing roles
also receive `access group_node overview`, which controls Group's generic
`/group/{group}/nodes` page.
Update `10004` repairs existing Discussion Prompt activities whose linked
discussion node exists but is missing the required `group_node:discussion`
relationship to the containing course. Without that relationship, both
`/group/{group}/nodes` and `/group/{group}/course-discussions` can load but
show no rows.

Update `10005` adds the Discussion Prompt `Body` instance on the existing
shared `lms_activity.body` storage. It copies every current and historical
`field_discussion_prompt_body` value and text format into the matching entity
and revision rows. It stops on a conflicting nonempty body, reporting the
activity and revision. It then changes the form and view displays and makes
the legacy prompt field optional. The legacy field remains available for an
audit; do not delete it before the audit passes. The module now depends on
`lms_runtime`, which owns the shared field storage.

On a staging copy, back up the database, deploy the code, then run:

```bash
drush updb -y
drush cr
drush config:get field.field.lms_activity.discussion_prompt.body
drush sql:query "SELECT COUNT(*) AS missing_or_changed FROM lms_activity__field_discussion_prompt_body src LEFT JOIN lms_activity__body dest ON dest.entity_id = src.entity_id AND dest.revision_id = src.revision_id AND dest.langcode = src.langcode AND dest.delta = src.delta AND dest.deleted = 0 WHERE src.bundle = 'discussion_prompt' AND src.deleted = 0 AND (dest.entity_id IS NULL OR NOT (dest.body_value <=> src.field_discussion_prompt_body_value AND dest.body_format <=> src.field_discussion_prompt_body_format))"
legacy_revision_table=$(drush php:eval '$s = \Drupal\field\Entity\FieldStorageConfig::loadByName("lms_activity", "field_discussion_prompt_body"); echo \Drupal::entityTypeManager()->getStorage("lms_activity")->getTableMapping()->getDedicatedRevisionTableName($s);')
body_revision_table=$(drush php:eval '$s = \Drupal\field\Entity\FieldStorageConfig::loadByName("lms_activity", "body"); echo \Drupal::entityTypeManager()->getStorage("lms_activity")->getTableMapping()->getDedicatedRevisionTableName($s);')
drush sql:query "SELECT COUNT(*) AS missing_or_changed FROM ${legacy_revision_table} src LEFT JOIN ${body_revision_table} dest ON dest.entity_id = src.entity_id AND dest.revision_id = src.revision_id AND dest.langcode = src.langcode AND dest.delta = src.delta AND dest.deleted = 0 WHERE src.bundle = 'discussion_prompt' AND src.deleted = 0 AND (dest.entity_id IS NULL OR NOT (dest.body_value <=> src.field_discussion_prompt_body_value AND dest.body_format <=> src.field_discussion_prompt_body_format))"
```

Both audit counts must be `0`. Review a current Discussion Prompt and an old
revision in the UI, and confirm a newly created prompt and its linked
discussion render the same formatted text. The linked discussion node's own
`body` field is separate; this update does not rewrite existing nodes.
Drupal hashes the long legacy revision-table name, so use the table mapping
above instead of assuming the name is
`lms_activity_revision__field_discussion_prompt_body`.

Before `drush cim -y`, preview the import and compare the active and sync
UUIDs for `field.storage.lms_activity.body` and all three `body` instances:

```bash
drush config:status
drush php:eval '$a = \Drupal::service("config.storage"); $s = \Drupal::service("config.storage.sync"); foreach (["field.storage.lms_activity.body", "field.field.lms_activity.checklist.body", "field.field.lms_activity.content.body", "field.field.lms_activity.discussion_prompt.body"] as $name) { $active = $a->read($name); $sync = $s->read($name); echo $name, " active=", $active["uuid"] ?? "(absent)", " sync=", $sync["uuid"] ?? "(absent)", PHP_EOL; }'
```

Each shared body field must be present in both active and sync configuration
with the same UUID. The import must not list any shared body field under
`Delete`; the runtime import guard rejects that plan. Export configuration
from the updated staging site before deploying it to production. After the
audits and config import, the legacy prompt field can be
removed through the UI and configuration exported. Re-run the audits before
that removal, as deleting its field storage also removes its old revisions.

The optional `lms_course_discussions` module adds the Discussions tab and the
group-scoped **Start a discussion** action. Its update `10001` repairs access
for learners enrolled through LMS Classes: it aligns each eligible Class
role's discussion relationship permissions with its existing entity
permissions, then merges the view/create permissions into
`lms_classes.settings:course_permission_mappings`. This is required because
LMS otherwise inherits only `view group` and `take course` from Class
membership to the parent Course. Run `drush updb -y` and `drush cr` after
deploying the update.

If the tab is still empty after updates, compare raw relationships with access
checks:

```bash
drush php:eval '$gid = 13; $uid = \Drupal::currentUser()->id(); $group = \Drupal::entityTypeManager()->getStorage("group")->load($gid); echo "user:$uid relationship_perm:", $group->hasPermission("view group_node:discussion relationship", \Drupal::currentUser()) ? "yes" : "no", PHP_EOL; echo "entity_perm:", $group->hasPermission("view group_node:discussion entity", \Drupal::currentUser()) ? "yes" : "no", PHP_EOL; $ids = \Drupal::entityQuery("group_relationship")->accessCheck(FALSE)->condition("gid", $gid)->condition("type", "lms_course-group_node-discussion")->execute(); echo "raw_relationships:", count($ids), PHP_EOL; foreach (\Drupal::entityTypeManager()->getStorage("group_relationship")->loadMultiple($ids) as $relationship) { $node = $relationship->getEntity(); echo "relationship:", $relationship->id(), " node:", $relationship->getEntityId(), " published:", ($node && $node->isPublished() ? "yes" : "no"), " node_access:", ($node && $node->access("view") ? "yes" : "no"), PHP_EOL; }'
```

### Optional: validate a single-lesson content transfer

On 2026-11-07, the operator confirmed a production-to-dev lesson transfer and
repeat import without duplicates. Content, activity order, maximum scores, and
playback were reported correct for the accepted lesson. This was not a
whole-course or exhaustive activity/media test.

For another transfer, use trusted administrators and enable `lms_content_sync`
with Single Content Sync on both sites. Back up the destination database before
importing: matching UUIDs update existing content, including referenced
activities that other lessons may share.

1. On the source, open `/admin/config/content/single-content-sync` and enable
   export for the lesson and activity entity types and relevant bundles.
2. Open the source lesson at `/admin/lms/lesson/LESSON_ID/edit` and use its
   Export tab/action to generate a fresh export with the custom module enabled.
3. Inspect `base_fields.activities`: each reference must retain its `data`
   map, including the source `max_score`. Retain a record of source activity
   order and settings for comparison. Keep exports private; they can include
   referenced user information.
4. On the separate destination site, upload the export at
   `/admin/content/import`.
5. Compare activity order, maximum scores, formatted bodies, media, and learner
   playback. Reimport the same file and confirm that existing UUIDs are reused
   without duplicate lessons or activities.

An initial lesson exported zero scores; a second lesson passed. The cause of
the first lesson's zeroes was not established. If repeated, compare saved source
reference values with the export before attributing the result to the importer.
No historical revisions are transferred. Keep import/export permissions with
trusted administrators; the outstanding access concerns are documented in
`docs/lms_content_sync_security_review.md`.

### Optional: validate a whole-course content transfer

On 2026-12-14, a Test Course YAML import failed in
`ContentImporter::prepareContentLanguage()` because the generic Group exporter
emitted an array-valued `base_fields.langcode`. The custom Group base-fields
processor now uses the scalar-language normalization already used for lessons
and activities. Deploy the updated `lms_content_sync` on both sites, run
`drush cr`, and re-export the source course. No database update is required.
The old YAML remains invalid even after deploying the fix on the destination.

Enable **Group → LMS course** in Single Content Sync settings, in addition to
the lesson/activity bundles. Group relationships are not needed for the course
lesson list. Back up the destination before importing at `/admin/content/import`.
The course payload includes nested lessons and activities, which may update
existing UUID matches, and replaces the course's ordered lesson list. Omitting
assets does not turn it into a reference-only import. Confirm required files
already exist if assets are omitted.

Inspect a fresh export for scalar language codes on the course, lessons, and
activities. After import, compare course settings, lesson/activity order,
per-reference data, media links, and playback; repeat the import to check UUID
reuse. Course memberships, enrollment, entitlements, and learner progress are
outside this workflow. The course fix has not yet passed a live-site round trip.
Retain a matching pre-import database/files backup for rollback of content and
asset changes; do not assume a failed batch rolls back earlier imports.

### Optional: deploy model-response rubric checks and saved-answer review

Back up the target database, deploy `lms_free_text_model` code and run:

```bash
drush updb -y
drush cr
```

Update `10001` changes the Model response field hint. Update `10002` installs
`rubric_checks` (maximum five custom field items) and `require_teacher_review`
(boolean), adds them to the authoring form, and hides them in all existing
activity view displays. It preserves storage and config IDs and uses sync UUIDs
for new fields when available. No field conversion or answer migration is
included. Export updated staging configuration and review it before production
import; old configuration must not remove the new fields. The separate
formatted-field experiment is not included.

The rubric authoring widget now starts with three rows and offers Add another
check until five are visible. Deploying this widget adjustment after update
`10002` only requires `drush cr`; field cardinality and stored data are unchanged.
Existing four/five-check activities show all their saved rows when edited.

The update does not add checks to saved activities or rescore answers. Three
prefilled checks apply only to newly created activities. Existing Questions
activities with no rubric values, including 467, 468, and 469, retain full
credit when minimum length is met. New submissions auto-evaluate unless the
author checks Require teacher review; this keeps the rubric score as the initial
unevaluated grade for Details > Evaluate. Historical evaluation flags are not
changed. LMS always evaluates activities with a zero maximum score.

On staging, verify the new defaults, valid/invalid regex authoring, five-item
limit, weighted partial scores, blank-pattern skipping, and teacher review.
Check Answer must show only plain-text nudges (or readiness), with no model,
private labels/patterns, or score in either the page or AJAX response. Submit
must validate minimum length even without Check Answer, save/score the answer,
and then reveal the model. Continue must work within lessons, across lessons,
and on course completion. Teacher grading must retain manually changed marks.
The module README contains the full checklist and kernel/unit test commands.

Review access requires the answer owner, matching course, this plugin, and
normal Group take access. Another account or a mismatched course must not gain
access. Refresh/back must not submit again, and old forms must not overwrite a
saved response after its model is shown. Anonymous attempts, if enabled, require
separate-session access tests. No kernel or staging pass is claimed from syntax
or evaluator-only tests.

Editors need course membership and an authorized synchronized Group role with
course update access for Reset for updates. `lms_teacher` alone is insufficient.
Reset only an editor's own test progress when needed; it deletes that user's
saved course answers. Do not reset student progress to deploy this feature.

Rollback requires the pre-deployment database backup and matching code. Do not
remove the custom rubric field-type implementation while its storage/config
remains installed, and do not delete field tables manually. Saved answers and
course progress must be accounted for before restoring an older database.

## 4. Verify target configuration

```bash
drush config:get lms.lms_activity_type.checklist
drush config:get field.storage.lms_activity.body
drush config:get field.field.lms_activity.checklist.body
drush config:get field.field.lms_activity.content.body
```

The activity type must use `pluginId: no_answer`. The field must be a
single-value `text_long` field attached to the `checklist` activity bundle.

## Runtime handoff after migration acceptance

The completed migration's learner-facing configuration and custom runtime code
are owned by `lms_runtime`, not `anu_to_lms_migrate`. The latter contains only
migration definitions and historical update hooks after this handoff.

On staging, before disabling the migration module:

```bash
drush en lms_runtime -y
drush cr
drush config:get core.entity_view_display.lms_activity.video.default
```

Video activities must reference Drupal core Remote Video media entities and
render through the referenced media display. In the learner-facing course flow,
test at least one YouTube and one Vimeo video, edit/save each LMS activity
bundle, and create a new LMS course with a non-administrator owner. Confirm the
owner has a Group membership, `lms_teacher`, and course `view`, `take`, and
`update` access.

Also open the first activity of a later lesson before its preceding lesson has
been started. `lms_runtime` fixes the LMS 1.1.18 backwards-navigation warning
that otherwise occurs while that preceding lesson status is initialized.

Export and commit the resulting configuration before retiring the migration
module. Only after those checks pass may an operator run:

```bash
drush pm:uninstall anu_to_lms_migrate -y
drush cr
```

Run the video and course-owner checks again after uninstall. Migration map
tables remain as historical database provenance, but the Migrate definitions
and commands are no longer available.

If this database contains activities imported under an earlier test revision,
verify the bundle rename:

```bash
drush php:eval '
echo "checklist: ", \Drupal::entityQuery("lms_activity")->accessCheck(FALSE)->condition("type", "checklist")->count()->execute(), PHP_EOL;
echo "anu_checklist: ", \Drupal::entityQuery("lms_activity")->accessCheck(FALSE)->condition("type", "anu_checklist")->count()->execute(), PHP_EOL;
'
```

`anu_checklist` must be zero and `lms_activity_type.anu_checklist` must be
absent after updates `10003` and `10013` complete:

```bash
drush config:get lms.lms_activity_type.anu_checklist
```

The last command should report that the configuration does not exist.

## 5. Verify active migration definitions

The expected plugin pairs are:

- `anu_lesson_checklist` → `entity:lms_activity`
- `anu_checklist_lesson` → `entity:lms_lesson`

Inspect the active definitions:

```bash
drush php:eval '$m = \Drupal::service("plugin.manager.migration")->createInstance("anu_to_lms_paragraph_lesson_checklists"); var_export([$m->getSourceConfiguration()["plugin"] ?? NULL, $m->getDestinationConfiguration()["plugin"] ?? NULL]); echo PHP_EOL;'
drush php:eval '$m = \Drupal::service("plugin.manager.migration")->createInstance("anu_to_lms_node_module_lessons"); var_export([$m->getSourceConfiguration()["plugin"] ?? NULL, $m->getDestinationConfiguration()["plugin"] ?? NULL]); echo PHP_EOL;'
```

Stop if either definition reports an empty source/destination plugin or an
`embedded_data` source. Rebuild caches and resolve plugin discovery before
importing anything.

## 6. Check migration status

```bash
drush migrate:status anu_to_lms_paragraph_lesson_checklists
drush migrate:status anu_to_lms_media_remote_videos
drush migrate:status anu_to_lms_paragraph_lesson_sections
drush migrate:status anu_to_lms_node_module_lessons
```

On a first run, both migrations should be `Idle`, with zero imported rows and a
nonzero total when corresponding source content exists.

## 7. Import or update checklist activities

For a database where the checklist migration has never run:

```bash
drush migrate:import anu_to_lms_paragraph_lesson_checklists -y
```

For a database containing activities from an earlier test run, update them in
place instead. This retains destination IDs:

```bash
drush migrate:import anu_to_lms_paragraph_lesson_checklists --update -y
```

Require zero failed and zero ignored rows before continuing.

## 8. Audit checklist bodies

The following audit must produce no output:

```bash
drush php:eval '
$storage = \Drupal::entityTypeManager()->getStorage("lms_activity");
$ids = \Drupal::entityQuery("lms_activity")->accessCheck(FALSE)->condition("type", "checklist")->execute();
foreach ($storage->loadMultiple($ids) as $activity) {
  $body = $activity->get("body")->value;
  if ($body === NULL || $body === "" || $body === "Array" || is_array($body)) {
    echo $activity->id(), ": ";
    var_export($body);
    echo PHP_EOL;
  }
}
'
```

Spot-check at least three activities at `/admin/lms/activity`. Confirm that:

- the checklist body contains the expected source text;
- list items retain their source order;
- resource documents following a checklist appear as links in that checklist
  body using the resource name as the link text followed by the resource
  description;
- the checklist body text format is `filtered_html`;
- there is no literal `Array` value;
- paragraph markup is not wrapped in invalid `<strong><p>…</p></strong>`
  markup;
- advancing the activity provides the intended v1 whole-activity completion
  behavior. LOL, you can't advance an activity until it's inside a lesson!

## 9. Import section activities and lessons

Import supported non-checklist section activities first:

```bash
drush migrate:import anu_to_lms_media_remote_videos -y
drush migrate:import anu_to_lms_paragraph_lesson_sections -y
```

If this migration has already run on the staging database, update the existing
activities in place so preceding Anu headings become activity names without
changing existing destination IDs and text Content bodies switch to
`filtered_html`:

```bash
drush migrate:import anu_to_lms_media_remote_videos --update -y
drush migrate:import anu_to_lms_paragraph_lesson_sections --update -y
```

The import stops on unsupported video providers or missing audio files. Resolve
every reported source paragraph before continuing.

Audit the created media activities before importing/updating lessons:

The following content-format audit must return an empty array after the
section migration update:

```bash
drush php:eval '
$storage = \Drupal::entityTypeManager()->getStorage("lms_activity");
$ids = \Drupal::entityQuery("lms_activity")->accessCheck(FALSE)->condition("type", "content")->execute();
$issues = [];
foreach ($storage->loadMultiple($ids) as $activity) {
  if ($activity->hasField("body") && !$activity->get("body")->isEmpty()) {
    $format = $activity->get("body")->format;
    if ($format !== "filtered_html") {
      $issues[] = [$activity->id(), $format];
    }
  }
}
var_export($issues);
echo PHP_EOL;
'
```

```bash
drush php:eval '
$storage = \Drupal::entityTypeManager()->getStorage("lms_activity");
$issues = [];
foreach (["video", "audio"] as $bundle) {
  $ids = \Drupal::entityQuery("lms_activity")->accessCheck(FALSE)->condition("type", $bundle)->execute();
  foreach ($storage->loadMultiple($ids) as $activity) {
    if ($bundle === "video" && $activity->get("field_remote_video")->isEmpty()) {
      $issues[] = ["video", $activity->id(), "missing Remote Video media reference"];
    }
    if ($bundle === "audio" && ($activity->get("field_audio_name")->isEmpty() || $activity->get("field_audio_file")->isEmpty())) {
      $issues[] = ["audio", $activity->id(), "missing name or file"];
    }
  }
}
var_export($issues);
echo PHP_EOL;
'
```

The audit must return an empty array. At `/admin/lms/activity`, spot-check at
least three videos across the providers present in the source and three audio
activities. Confirm iframe playback, audio controls, keyboard operation, and
that no player autostarts.

On a first run:

```bash
drush migrate:import anu_to_lms_node_module_lessons -y
```

If the lesson migration has already run and its process mapping changed:

```bash
drush migrate:import anu_to_lms_node_module_lessons --update -y
```

Run the lesson update after deploying the heading/checklist-resource slice so
existing LMS lessons drop old standalone heading or resource references and
preserve Anu source order. Require zero failed and zero ignored rows.
Checklist fallback names are shortened from the first four words of the first
checklist item when no preceding heading is available, except the first
checklist in each lesson is named `Ready Check`. The first checklist also gets
`Silence distractions` and `Have a pen ready` at the end of its body bullets.
Text/content fallback names are shortened from the first four source words
when no preceding heading is available. Video fallback names are `Video` when
there is only one video in a source lesson, or numbered within the source
lesson (`Video 1`, `Video 2`, and so on) when there are multiple videos. Re-run
the checklist and section migrations with `--update` after deploying this
naming behavior.

## 10. Audit lesson activity references

The following audit must return an empty array:

```bash
drush php:eval '
$activity_storage = \Drupal::entityTypeManager()->getStorage("lms_activity");
$lesson_storage = \Drupal::entityTypeManager()->getStorage("lms_lesson");
$lesson_ids = \Drupal::entityQuery("lms_lesson")->accessCheck(FALSE)->execute();
$missing = [];
foreach ($lesson_storage->loadMultiple($lesson_ids) as $lesson) {
  foreach ($lesson->get("activities")->getValue() as $delta => $reference) {
    $target_id = $reference["target_id"] ?? NULL;
    if (!$target_id || !$activity_storage->load($target_id)) {
      $missing[] = [$lesson->id(), $delta, $target_id];
    }
  }
}
var_export($missing);
echo PHP_EOL;
'
```

The following audit lists migrated activities that are not referenced by any
current LMS lesson. After update `10015`, expected remaining rows should be
limited to deliberately standalone LMS-native activities or migrated activities
whose dependent lessons have not yet been updated:

```bash
drush php:eval '
$referenced = [];
$lesson_storage = \Drupal::entityTypeManager()->getStorage("lms_lesson");
foreach ($lesson_storage->loadMultiple(\Drupal::entityQuery("lms_lesson")->accessCheck(FALSE)->execute()) as $lesson) {
  foreach ($lesson->get("activities") as $item) {
    if (!$item->isEmpty()) {
      $referenced[(int) $item->target_id] = TRUE;
    }
  }
}
$activity_storage = \Drupal::entityTypeManager()->getStorage("lms_activity");
$ids = \Drupal::entityQuery("lms_activity")->accessCheck(FALSE)->execute();
foreach ($activity_storage->loadMultiple($ids) as $activity) {
  if (!isset($referenced[(int) $activity->id()])) {
    echo $activity->id(), " ", $activity->bundle(), " ", $activity->label(), PHP_EOL;
  }
}
'
```

Spot-check at least three lessons at `/admin/lms/lesson`. Confirm checklist
activities and text/media activities appear in the same page/block order as the
Anu lesson. Confirm resource documents appear inside the immediately preceding
checklist activity, and confirm Anu heading text appears as the following
activity's name/title rather than as its own activity, including when a divider
or currently unsupported image block appears between the heading and activity.

## 11. Record final status and logs

```bash
drush migrate:status anu_to_lms_paragraph_lesson_checklists
drush migrate:status anu_to_lms_media_remote_videos
drush migrate:status anu_to_lms_paragraph_lesson_sections
drush migrate:status anu_to_lms_node_module_lessons
drush migrate:messages anu_to_lms_paragraph_lesson_checklists
drush migrate:messages anu_to_lms_media_remote_videos
drush migrate:messages anu_to_lms_paragraph_lesson_sections
drush migrate:messages anu_to_lms_node_module_lessons
drush watchdog:show --severity=Error --count=100
```

Save the commands, totals, migration messages, warnings, and representative UI
screenshots with the staging test record.

## 12. Disable maintenance mode

```bash
drush state:set system.maintenance_mode 0
drush cr
```

Confirm the site is reachable before ending the maintenance window.

## Anu LMS decommission

Only begin this procedure after target LMS migration acceptance, browser UAT,
and a current staging rehearsal. Do not run `drush pmu anu_lms` directly: Anu
LMS 2.11.2 removes only part of its configuration and its uninstall hook also
deletes source Course nodes.

Keep `anu_to_lms_migrate` enabled during this procedure. It owns active LMS
activity configuration and migration-map provenance; moving that configuration
to a neutral runtime module is a separate follow-up.

Enable the standalone decommission helper and inspect the complete inventory:

```bash
drush en anu_lms_decommission -y
drush cr
drush anu-lms-decommission:audit
```

The audit must show no migration-map rows with missing destinations. It also
reports Anu Assessment Question and Question result entities; those historical
source entities are intentionally purged because attempts/results are out of
scope. Review all reported external configuration dependencies and shared config
candidates before continuing. Create a database/files backup and a JSON
inventory outside the web root:

```bash
mkdir -p ../backups/anu-lms-decommission
drush sql:dump --gzip --result-file=../backups/anu-lms-decommission/pre-purge-$(date +%Y%m%d-%H%M%S).sql
drush anu-lms-decommission:archive --directory=../backups/anu-lms-decommission
```

Copy the protected files directory using the site's normal backup process. The
inventory records source file IDs, but `purge-content` deliberately retains all
managed files because migrated LMS audio and unrelated content can share them.

With maintenance mode enabled and the archive verified, run each destructive
phase separately:

```bash
drush anu-lms-decommission:purge-content --confirm=PURGE-ANU-SOURCE
drush anu-lms-decommission:remove-config --confirm=REMOVE-ANU-CONFIG
drush anu-lms-decommission:uninstall --confirm=UNINSTALL-ANU-LMS
drush cr
drush cron
drush anu-lms-decommission:verify
```

`remove-config` preserves generic image styles, the embedded node form mode,
and Document media configuration by default. Document media can predate Anu
LMS and can still be used by migrated resources or unrelated site content.
Remove shared candidates only after checking they have no unrelated consumers:

```bash
drush anu-lms-decommission:remove-config --confirm=REMOVE-ANU-CONFIG --include-shared
```

Some legacy Anu Assessment field-storage config records can lack the Field API
metadata required to load them as field-storage entities. The helper derives
their identity from the canonical config name and removes them only after it
confirms no active field instance uses that identity. It does not delete field
tables directly.

If a prior failed uninstall removed an optional Anu ECK entity table, the
helper treats a temporarily restored entity definition with no base table as
empty during recovery. It removes only stale field config records for that
missing storage and never queries or recreates the table. Before the guarded
uninstall runs, it also clears only deleted Field API definitions whose entity
type has no base table, preventing cron-purge metadata from blocking the Anu
uninstall hook. Static Anu content-entity types can also lose their tables
during a failed uninstall before Core's content validator runs. The guarded
command restores empty schema for every missing static content-entity table
provided by an anu_lms module through Drupal's entity-definition update API;
Core then validates the tables as empty and removes them during uninstall.

After verification, export and validate active configuration using the site's
normal configuration-management workflow. Re-run target LMS course, lesson,
file, teacher, and learner-access smoke tests before disabling maintenance
mode. If any phase reports an unexpected dependency or shared resource, stop
and restore the pre-purge database/files backup rather than deleting database
tables manually.

## Rollback and recovery

### Migration rollback

Rollback dependent lessons before activities:

```bash
drush migrate:rollback anu_to_lms_node_module_lessons -y
drush migrate:rollback anu_to_lms_paragraph_lesson_sections -y
drush migrate:rollback anu_to_lms_media_remote_videos -y
drush migrate:rollback anu_to_lms_paragraph_lesson_checklists -y
drush cr
```

Migration rollback does not reverse completed Drupal database update hooks or
restore removed legacy field configuration.

### Database restore

If `drush updb` fails, bundle/field counts do not reconcile, activity IDs
change unexpectedly, or the audits find corrupt content, stop and restore the
pre-run database dump. Database restoration is the authoritative rollback for
update-hook failures.

Do not continue to video/audio, assessment, or course migrations until the
checklist and lesson audits in this runbook pass cleanly.

## Assessment staging slice

After the lesson-content gates pass, run the supported question and assessment
migrations in dependency order:

First inventory the active source rows. These commands distinguish an empty
source database from a source-discovery problem:

```bash
drush php:eval 'echo "module_assessment: ", \Drupal::entityQuery("node")->accessCheck(FALSE)->condition("type", "module_assessment")->count()->execute(), PHP_EOL;'
drush php:eval 'foreach (["question_single_choice", "question_multi_choice", "question_short_answer", "question_long_answer"] as $type) { echo $type, ": ", \Drupal::entityQuery("paragraph")->accessCheck(FALSE)->condition("type", $type)->count()->execute(), PHP_EOL; }'
```

The question source follows the current `field_module_assessment_items`
references from assessment nodes and the ordered `field_lesson_section_content`
references from lesson sections rather than relying on paragraph parent
metadata alone. Consequently, orphaned question paragraphs are intentionally
not migrated.

```bash
drush en lms_answer_plugins -y
drush updb -y
drush cr
drush config:get lms.lms_activity_type.free_text
drush migrate:import anu_to_lms_media_remote_videos -y
drush migrate:import anu_to_lms_paragraph_lesson_sections -y
drush migrate:status anu_to_lms_paragraph_assessment_questions
drush migrate:status anu_to_lms_node_module_assessments
drush migrate:import anu_to_lms_paragraph_assessment_questions -y
drush migrate:import anu_to_lms_node_module_lessons --update -y
drush migrate:import anu_to_lms_node_module_assessments -y
```

The slice supports `question_single_choice`, `question_multi_choice`,
`question_short_answer`, and `question_long_answer`. Choice questions preserve
option order and correctness flags. Short/long-answer questions become
manually evaluated `free_text` activities. Adjacent short/long-answer question
blocks in the same lesson or assessment are grouped into one LMS `free_text`
activity keyed by the first source paragraph ID; each Anu prompt is stored as
one item in the LMS `questions` field. Grouped activities with more than one
prompt are named `Questions`. Assessment text and heading blocks are
resolved through the section-activity migration. Do not treat an assessment
containing scale or Likert question bundles as complete; inventory those
bundles before UAT.
Migrated question activity names are intentionally short titles derived from
the first words of the Anu question prompt. The full Anu prompt is stored in
the LMS `question` field for select activities and the LMS `questions` field
for free-text activities.

If the Drupal UI reports `Undefined array key "free_text"` from
`LMSReferenceTable`, the active site has `free_text` activities but is missing
the matching `lms.lms_activity_type.free_text` bundle configuration. Deploy the
revision containing update `10014`, then run `drush updb -y` and `drush cr`.
The `drush config:get lms.lms_activity_type.free_text` command above must show
`pluginId: free_text` before reopening lesson edit forms.

If a free-text activity loads in student/course playback with only Back/Submit
buttons and no answer field, its `questions` field is empty in the active
activity revision. This can happen when the question migration was first run
before the `free_text` field configuration existed. Re-run the question and
lesson migrations in update mode, then reset the affected test course progress
so LMS recreates lesson statuses from the current activity list/revisions:

```bash
drush migrate:import anu_to_lms_paragraph_assessment_questions --update -y
drush migrate:import anu_to_lms_node_module_lessons --update -y
drush migrate:import anu_to_lms_node_module_assessments --update -y
drush lms:reset-course COURSE_ID USER_ID
drush cr
```

Use `drush lms:reset-course COURSE_ID` only on staging when all course
progress/answers for that course can be discarded.

Spot-check all imported question activity bundles at `/admin/lms/activity` and
assessment lessons at `/admin/lms/lesson`. Confirm radio buttons for single
choice, checkboxes for multiple choice, text entry for free-text questions,
correct option order, scoring/manual-evaluation behavior, and assessment item
order. Roll back dependent lessons before question activities:

```bash
drush migrate:rollback anu_to_lms_node_module_assessments -y
drush migrate:rollback anu_to_lms_node_module_lessons -y
drush migrate:rollback anu_to_lms_paragraph_assessment_questions -y
```

## Course staging slice

The course migration intentionally discards Anu module titles and boundaries.
It traverses modules in field order, flattens their lesson references in field
order, and writes that sequence to the native LMS course `lessons` field. Run
it only after the lesson migration has completed successfully.

```bash
drush updb -y
drush cr
drush migrate:status anu_to_lms_node_module_lessons
drush migrate:status anu_to_lms_node_courses
drush migrate:import anu_to_lms_node_courses -y
```

The expected source total is three courses. Audit destination counts, ordered
lesson IDs, broken references, and navigation settings:

```bash
drush php:eval '
$lookup = \Drupal::service("migrate.lookup");
$course_storage = \Drupal::entityTypeManager()->getStorage("group");
$lesson_storage = \Drupal::entityTypeManager()->getStorage("lms_lesson");
$source_ids = \Drupal::entityQuery("node")
  ->accessCheck(FALSE)
  ->condition("type", "course")
  ->sort("nid")
  ->execute();

foreach ($source_ids as $source_id) {
  $destinations = $lookup->lookup("anu_to_lms_node_courses", [$source_id]);
  $destination_id = $destinations[0]["id"] ?? NULL;
  if (!$destination_id || !($course = $course_storage->load($destination_id))) {
    printf("ERROR source course %d has no destination course\n", $source_id);
    continue;
  }

  $lesson_ids = [];
  $broken = [];
  foreach ($course->get("lessons") as $item) {
    $lesson_ids[] = (int) $item->target_id;
    if (!$lesson_storage->load($item->target_id)) {
      $broken[] = (int) $item->target_id;
    }
  }

  printf(
    "source:%d destination:%d lessons:[%s] free_navigation:%d broken:[%s]\n",
    $source_id,
    $course->id(),
    implode(",", $lesson_ids),
    (int) $course->get("free_navigation")->value,
    implode(",", $broken),
  );
}
'
```

Confirm that the three destination courses contain 11, 15, and 13 lessons in
the same order as the source audit. Spot-check guided/free navigation in the
course UI at `/admin/lms/courses`.

If that URL is missing, verify and install its default View through the module
update before treating it as a migration failure:

```bash
drush config:get views.view.courses_admin status
drush updb -y
drush cr
drush config:get views.view.courses_admin status
```

The final command must report `true`. The listing requires the current user to
have the `create lms_course group` permission. A missing or inaccessible View
does not mean that the migrated group entities are absent; use the entity and
migration-map audit above as the authoritative data check.

If the page loads but its table is empty, deploy the current migration module
and run its View access update:

```bash
drush updb -y
drush cr
drush config:get views.view.courses_admin display.default.display_options.query.options.disable_sql_rewrite
```

The final value must be `false`. Update `10009` adds the missing owner
memberships and restores Group access query rewriting so the listing follows
normal Group row-level access. Do not reintroduce the temporary
`disable_sql_rewrite: true` admin listing bypass from update `10008`.

Course owners also require an authorized insider Group role. Update `10010`
installs the synchronized `lms_teacher` user role and `lms_course-teacher`
Group role, then assigns the user role to every migrated course owner:

```bash
drush updb -y
drush cr
drush config:get user.role.lms_teacher status
drush config:get group.role.lms_course-teacher status
drush config:get group.role.lms_course-teacher global_role
drush config:get group.role.lms_course-teacher permissions
drush php:eval '$ids = \Drupal::entityQuery("group")->accessCheck(FALSE)->condition("type", "lms_course")->execute(); foreach (\Drupal::entityTypeManager()->getStorage("group")->loadMultiple($ids) as $course) { $owner = $course->getOwner(); $member = $owner ? $course->getMember($owner) : NULL; $roles = $member?->getRoles() ?? []; printf("course:%d owner:%s member:%s user_teacher:%s group_roles:[%s] view:%s take:%s update:%s\n", $course->id(), $owner?->id() ?? "none", $member ? "yes" : "no", $owner?->hasRole("lms_teacher") ? "yes" : "no", implode(",", array_keys($roles)), $owner && $course->access("view", $owner) ? "yes" : "no", $owner && $course->access("take", $owner) ? "yes" : "no", $owner && $course->access("update", $owner) ? "yes" : "no"); }'
```

Every owner must report `user_teacher:yes`, include
`lms_course-teacher` in `group_roles`, and report
`view:yes take:yes update:yes`.

To grant a specific Drupal user teacher access to all migrated courses, run:

```bash
drush updb -y
drush cr
drush anu-to-lms:make-teacher USER_ID
```

The command grants the global `lms_teacher` user role, adds the user as a
member of every destination course in `migrate_map_anu_to_lms_node_courses`,
and prints per-course `view`/`take`/`update` access results.

Roll back courses before rolling back lessons:

```bash
drush migrate:rollback anu_to_lms_node_courses -y
drush cr
```
