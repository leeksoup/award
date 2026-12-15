# Codex context: Anu LMS to Drupal LMS migration

## Course content-sync language fix (2026-12-14)

The operator's Test Course YAML import failed in Single Content Sync's
`prepareContentLanguage()` with an array-valued language code. Lessons and
activities already had a custom scalar-language exporter, but Group courses
still used the generic exporter. A new Group base-fields processor now reuses
`LmsBaseFieldsProcessor` to export scalar `base_fields.langcode`. This applies
to all Group bundles because processor selection is by entity type. No contrib
files or database schema are changed. Deploy on both sites, run `drush cr`,
and re-export the source course; old YAML is not repaired by deployment.

Whole-course import/reimport and playback validation remain pending on the
receiving site. The earlier confirmed lesson test is not evidence of a course
round trip. See the runbook's whole-course content-transfer section. The
operator also resolved bulk asset-import directory ownership issues and
reported successful-looking spot checks; exhaustive asset verification and the
origin of a possibly stale trusted-file-host warning were not established.

## Current entitlement security slice

On 2026-11-18 the site owner confirmed the Webform-recorded IP matches their
browser's public IP. That verifies the normal browser path; spoofed forwarding
headers and PayPal's delivery path are not independently verified. Security
item 8 now adds registrant entity access/presave/predelete enforcement for VIP
series, scoped internal writes for booking/revocation, and transactional booking
cancellation. New unit/kernel tests and the affected entitlement kernel suites
pass in an isolated Drupal 10.6.15 SQLite runtime: 55 tests/249 assertions.
The lifetime suite's stale schema fixture now includes `learner_email`.
Real native-route/API checks and MariaDB concurrency validation remain for
staging. Deployment needs `drush cr` and no schema updates. Item 9 financial
transition serialization is next; signed sandbox webhook redelivery and actual
tier-change renewal verification remain open. See the security plan and
production setup guide for the complete status and deployment checks.

## Current Webform Brevo side task

The site owner confirmed PHPUnit passes and real Brevo contact creation on
Dev, followed by successful browser delivery using a restricted file-based
configuration override. They report stored/exported keys have been cleared
for the affected handlers. The settings form now detects instance-specific
API-key overrides, hides/disables the key field, and leaves serialized settings
empty. Delivery reads the effective override after a settings save; an empty
override cannot fall back to an old stored key. The isolated unit suite passes
24 tests and 103 assertions. Deployed browser settings-save and clean-export
checks remain in `docs/webform_brevo_migration_runbook.md`.

## Purpose

This is the compact handoff for continuing the migration in Codex CLI. The
real-database procedure remains authoritative for execution and rollback:
`docs/anu_to_lms_real_database_runbook.md`.

## Target and source

- Target: vendored Drupal LMS 1.1.18 (`web/modules/contrib/lms`).
- Source: Anu LMS entities in the active Drupal database.
- Implementation: `web/modules/custom/anu_to_lms_migrate`.
- No historical learner progress or attempts are in scope.

## Confirmed real-data inventory

- 86 `lesson_checklist` source paragraphs were migrated and their formatted
  target bodies were audited successfully after fixing the literal `Array`
  value problem.
- 39 `module_lesson` nodes were migrated to LMS lessons.
- The source database contains no standalone assessment nodes to migrate, but
  lesson-embedded question paragraphs may produce question activity rows.
- There are 3 courses containing 39 distinct ordered lesson references:
  - course 870: 11 lessons
  - course 896: 15 lessons
  - course 905: 13 lessons
- Anu course modules are intentionally not preserved. Their lesson references
  are flattened in module-delta and lesson-delta order.

Do not put redacted course or lesson titles into committed documentation.

## Runnable migration dependency order

```text
anu_to_lms_paragraph_lesson_checklists
anu_to_lms_media_remote_videos
anu_to_lms_paragraph_lesson_sections
anu_to_lms_paragraph_assessment_questions
anu_to_lms_node_module_lessons
anu_to_lms_node_module_assessments          (currently zero source rows)
anu_to_lms_node_courses
```

The lesson-section activity migration currently supports text, approved
YouTube/Vimeo Remote Video media references, audio files, and checklist
references. Anu heading blocks are not standalone LMS activities; the nearest
immediately preceding heading is used as the migrated activity name/title for
the following supported activity.
Divider and currently unsupported image blocks are ignored for this heading
association, so a heading can still name the next text/checklist activity when
one of those blocks appears between them.
Text/content activity bodies are stored as `filtered_html` so existing Anu
paragraph tags render as paragraph breaks; Anu `minimal_html` strips `<p>` tags
and can make separate paragraphs run together.
Anu resource documents are appended inside the immediately preceding checklist
activity body using `RESOURCE_NAME: RESOURCE_DESCRIPTION`, with the resource
name linked to the document file. Unsupported providers and unresolved
required audio or resource files must fail with source context.
Checklist fallback names are shortened from the first four words of the first
checklist item when there is no preceding heading, except the first checklist
in a lesson is named `Ready Check`. The first checklist also receives
`Silence distractions` and `Have a pen ready` at the end of its body bullets.
Text/content fallback names are shortened from the first four source words
when there is no preceding heading. Video fallback names are `Video` when a
lesson has one video, or numbered per source lesson when a lesson has multiple
videos.
Update `10015` deletes unreferenced migrated activities from older
lesson-section test runs only when their source paragraph bundle is no longer
supported by the current migration.
The lesson-section activity source traverses current `module_lesson` and
`module_assessment` paragraph references. It intentionally ignores orphaned
paragraphs and paragraphs retained only by deleted parent content, so stale
parent metadata cannot block migration discovery with an unsupported media
error.
Question activity migration supports single/multiple-choice wrappers as LMS
`select` activities and short/long-answer wrappers as manually evaluated LMS
`free_text` activities. Scale and Likert questions remain deferred.
Adjacent short/long-answer question blocks in a lesson or assessment are
grouped into one LMS `free_text` activity keyed by the first source paragraph
ID, with each Anu prompt stored as an item in the LMS `questions` field. When
more than one prompt is grouped, the LMS activity name is `Questions`.
Question activity titles are shortened from the source prompt; the complete
Anu question prompt belongs in the LMS question/questions field, not in the
activity title.
If Drupal UI lesson edit forms warn about an undefined `free_text` array key in
the LMS reference-table widget, run update `10014`; it covers staged databases
that may have already executed an earlier cache-only `10013` before the
`free_text` bundle config was added.
If student/course playback reaches a `free_text` activity but renders only
Back/Submit buttons, re-run `anu_to_lms_paragraph_assessment_questions` with
`--update`, update `anu_to_lms_node_module_lessons`, and reset the test course
status. The missing answer widget means the active activity revision has an
empty LMS `questions` field.

## Course migration decisions

- Destination entity: Group bundle `lms_course`.
- Destination order: native unlimited `lessons` LMS reference field.
- Anu `field_course_linear_progress` is inverted into LMS
  `free_navigation`.
- Lesson references resolve through `anu_to_lms_node_module_lessons` with no
  stubs.
- Source publication, owner, and timestamps are preserved.
- Drupal LMS course routes continue to use Group `take`, `update`, and
  `results` entity access.

## Course access issue and current status

The generic `entity:group` migrate destination created course Group entities,
but it bypassed the normal Group creation form behavior that creates a creator
membership. This caused the Group and LMS administrative Views to hide the
courses and caused `/group/ID` and `/course/ID/start` to deny access.

The following repairs are committed:

- update `10007`: installs the missing LMS `courses_admin` View;
- update `10009`: adds missing owner memberships and restores Group query
  access rewriting;
- `hook_group_insert()`: adds owner memberships on future course inserts;
- update `10010`: installs `lms_teacher` and synchronized
  `lms_course-teacher`, assigns `lms_teacher` to course owners, and invalidates
  access caches;
- future course inserts also assign the owner the `lms_teacher` user role.
- `drush anu-to-lms:make-teacher USER_ID` grants an arbitrary user the global
  `lms_teacher` role and adds them as a member of every migrated course from
  `migrate_map_anu_to_lms_node_courses`.

The user confirmed owner memberships existed but had no roles before update
`10010`. Later staging output showed update `10010` installed the synchronized
roles and granted every migrated owner `view`, `take`, and `update` access.

Expected post-update conditions for every migrated course owner:

```text
owner membership exists
user has lms_teacher
membership roles include lms_course-teacher
course->access('view', owner) is allowed
course->access('take', owner) is allowed
course->access('update', owner) is allowed
```

Group query rewriting on `views.view.courses_admin` must be `false` for
`disable_sql_rewrite` (that is, rewriting remains enabled). Do not reintroduce
the temporary admin-View bypass from update `10008`.

## Validated behavior versus pending behavior

### Rubric coaching and partial credit (2026-11-09, pending kernel/staging validation)

The rubric widget now initially displays three rows with Add another check up
to five. New activities keep the three configured defaults; existing empty
rubrics remain blank and existing four/five-check activities show all saved
rows. This UI adjustment changes neither storage cardinality nor update hooks;
deploy and rebuild caches. Kernel coverage was extended for progressive rows,
the five-row cap, and preservation of existing values; runtime validation is
still pending in the full Drupal environment.

`lms_free_text_model` now adds up to five per-activity checks (three defaults on
new activities), phrase/regex selection, relative weights, plain-text nudges,
and an optional Require teacher review checkbox. Check Answer coaches without
saving or revealing model text, patterns, labels, or scores. Submit retains the
saved-answer review/Continue flow. Automatic evaluation is the default; teacher
review keeps the rubric score unevaluated as the initial suggested grade, scoped
to submission so later teacher edits are not overwritten.

Update `10002` adds field storage, bundle instances and displays without
populating old activities or rewriting answers. Empty rubrics, including those
on activities 467-469, retain minimum-length/full-credit behavior. New fields
are retained on rollback unless restoring the matching database backup; removing
their field-type code while installed is unsafe. The formatted-field experiment
remains stashed separately. Evaluator unit checks ran locally; new Drupal kernel
tests and staging verification remain pending because this checkout lacks core
and installed Composer dependencies. See the module README and runbook.

### Model response submission review (2026-11-09, pending staging validation)

The user confirmed the new Questions activity works after resetting stale test
progress. User 163 needed membership in course 15 in addition to `lms_teacher`
to obtain synchronized teacher access and the Reset for updates button.

Branch `model-response-after-submit` removes Check Answer from
`lms_free_text_model`. The normal LMS form saves the answer and advances the
attempt, then a custom callback redirects to an owner-only saved-answer review.
Continue uses the original LMS next/completion route from user-private
tempstore. Learner revisits are read-only; validation rejects stale cached
forms for an already submitted answer. Teacher grading and positive-score
requirements remain unchanged. Update `10001` only changes the field's authoring
hint. No field conversion or existing-answer rewrite is included. The unfinished
formatted-field work is stashed separately. Runtime validation of this new flow
is pending; syntax/config checks do not establish a real-site pass.

### Operator confirmation, 2026-11-07

The user confirmed that production recovery into an empty database and the
shared body/revision audits passed. They reported that all previous work except
content sync and ClickBank had been deployed and tested.

The user then validated a single-lesson production-to-dev transfer with
`lms_content_sync`: the lesson content, activity order, maximum scores, and
playback looked correct. Reimporting the same export also passed without
duplicate lessons or activities. This is operator-reported runtime evidence;
no site commands were run from this checkout. The supplied Composer lock now
specifies LMS 1.2.4 and Single Content Sync 1.4.18; installed runtime versions
were not independently checked.

An earlier test lesson had `max_score: 0` in its export. A second lesson
preserved its scores correctly, so no exporter defect or cause of the first
lesson's zeroes was established and no code fix was made. This acceptance
covers the tested lesson and repeat import, not whole-course transfers,
delegated permissions, or every activity/media type. ClickBank remains outside
this validation. See the runbook's single-lesson content-sync section.

The user confirmed on dev that a single Views field using
`lms_activity__body.body` displays both checklist and content activity text.
The old and new field instance labels were ambiguous in the picker; runtime
update `10002` changes both new instance labels to `Body`. This does not copy
historical revision values. Runtime update `10003` copies missing historical
revision values and formats into the same revision IDs while retaining any
existing nonempty `body` values. Audit revisions before deleting legacy fields.
A config import listed the same three shared `body` config entities in both
`Create` and `Delete`, and the activity bodies disappeared after import. This
is consistent with differing config-entity UUIDs. The affected environment
and backup state are pending confirmation. Runtime update `10004` and an
import validation subscriber guard future imports. Recovery must restore the affected data
before any further field purge or config import.
Production was restored from a backup preceding `lms_runtime` updates `10001`
through `10003`. The next config import failed deleting both legacy field
storages because `field_deleted_data_ca6c48c1a5` and
`field_deleted_data_7f401bc233` already existed. Drupal's field schema
deletion renames live field tables to these deleted-field names. A restore over
an existing database can leave tables not present in the backup; confirm the
restore method before retrying. Prefer a clean restore into an empty database
and verify the colliding tables are absent.

Validated from user-provided staging output:

- checklist and lesson plugin discovery;
- checklist activity import and formatted bodies;
- lesson import and ordered activity references;
- media slice after correcting one unsupported source video;
- course source inventory and flattened lesson counts/order;
- course migration programmatic audit before UI access was tested;
- missing LMS courses admin View repair;
- owner membership repair itself (`owner_member:yes`);
- synchronized teacher role configuration after update `10010`
  (`global_role: lms_teacher`);
- owner authorization after update `10010` for destination courses 10, 11,
  and 12: `member:yes`, `user_teacher:yes`,
  `group_roles:[lms_course-teacher]`, `view:yes`, `take:yes`, and
  `update:yes`.

Validated from user-provided browser feedback:

- courses appear through normal Group-filtered `/admin/group` and
  `/admin/lms/courses` listings;
- owner route access and course navigation appear to work;
- an unrelated account receives a "Page not found" response for migrated
  course access, which is acceptable if owner access to the same route works.

New staging blockers from browser UAT:

- lesson activities were not appearing in the correct Anu order;
- Anu heading blocks were incorrectly migrated as standalone activities instead
  of naming the following activity;
- student resource/worksheet document blocks must be inserted into the
  immediately preceding checklist activity rather than shown as activities.

Still pending explicit staging acceptance:

- updated lesson activity order after re-running section and lesson imports;
- heading-to-following-activity title behavior;
- resource document links inside checklist activity bodies;
- achievements/completion integration and Commerce enrollment.

## Deleted course progress recovery

Deleting and recreating LMS course Groups during staging recovery leaves any
existing `lms_course_status` records pointing to the deleted Group IDs. LMS
1.1.18 throws while checking that stale progress during lesson-form builds,
which can make `/admin/lesson/ID` fail with `The course doesn't exist anymore.`
Use `drush anu-to-lms:repair-orphaned-progress` to report the stale records,
then repeat it with `--delete` after review. The destructive form uses the LMS
entity deletion hooks and drains their cleanup queue, removing dependent
lesson statuses and answers without touching progress for existing courses.

## Immediate next action

Next deploy the checklist-resource slice, run database updates, update the
checklist and lesson migrations in place, and re-check browser lesson playback.
Only after lesson order, headings, and checklist resource links pass should
implementation continue to the next content-parity or achievements slice.

## Commerce LMS entitlement boundary

Commerce enrollment is a separate runtime slice. The custom
`commerce_lms_entitlements` module uses contributed Commerce PayPal checkout
and subscriptions modules, then maps verified purchases to administrator-
selected LMS Class memberships. It does not alter migration ordering or migrate
historical attempts or progress.

## Forum Prompt activity feature

The `lms_forum_prompt` module adds a reusable LMS `forum_prompt` activity type
for lesson prompts that send learners to a Drupal Forum topic. It is separate
from `anu_to_lms_migrate` because it is LMS runtime/authoring behavior, not
Anu-specific migration logic.

Forum Prompt activities use the LMS `no_answer` plugin with a default max
score of 10. Each `lms_course` has a `field_default_forum` term reference to
the Forum vocabulary. When a Forum Prompt activity can be resolved to a course,
the module creates one `node.forum` topic from the activity title and prompt
body, owned by the activity author, and stores it on
`field_forum_topic`. Later edits do not overwrite the linked topic.

Student activity pages show a `Go to discussion` link. The link records an LMS
answer with full score, advances the current lesson/course status using the
same flow as LMS no-answer submission, and redirects to the forum topic with a
safe `/course/{group}/start` return URL. The optional `Forum Prompt return
link` block displays that return link on forum pages when the `return` query
parameter starts with `/course/`.

## Discussion Prompt activity feature

The `lms_discussion_prompt` module adds a reusable LMS `discussion_prompt`
activity type for prompts backed by group-attached `discussion` nodes with
comments enabled. It reuses the Forum Prompt runtime pattern but avoids Drupal
Forum taxonomy entirely: each discussion node is attached to the containing
`lms_course` group through the Group 3 `group_node:discussion` relationship.

Discussion Prompt activities use the LMS `no_answer` plugin. Author-facing
fields store the prompt body and the desired discussion title; the internal
node reference is hidden from the activity form. When the activity is saved or
opened in course context, the module reuses a same-titled discussion already
attached to that course, or creates one and links it back to the activity.
The new Discussion Prompt body instance shares `lms_activity.body` storage
with Checklist and Content. Pending staging validation, update `10005` copies
current and historical `field_discussion_prompt_body` rows into matching
`body` rows, preserving IDs, translations, text formats, and revisions. The
legacy field remains until the runbook audits pass. A config import must keep
the UUID of the shared storage and each body instance; the runtime import
guard now covers the Discussion Prompt instance too. Existing linked
discussion node bodies are not changed by the field conversion.

Student activity pages show a `Go to discussion` link. The link records an LMS
answer with full score, advances lesson/course status, and redirects to the
discussion node with a safe return URL for the exact next LMS activity. If the
prompt finishes the course, the return URL points to the course page instead.
Discussion node pages show the return link after the prompt body and again near
the bottom of the page.

The module also owns a `course_discussions` View for
`/group/{group}/course-discussions`. Update `10002` repairs existing active
View config by replacing the mistaken LMS Classes contextual filter with the
Group relationship `gid` contextual filter, requiring `gc__node`, and filtering
to `lms_course-group_node-discussion` relationships for published
`discussion` nodes. Update `10003` broadens discussion view grants to every
non-anonymous LMS Course role that can already view or take the course, changes
the tab access check to `view group_node:discussion relationship`, and grants
course-editing roles `access group_node overview` for Group's generic
`/group/{group}/nodes` page. Update `10004` repairs activities whose
`field_discussion_node` points at a discussion node that was never attached to
the containing course as a `group_node:discussion` relationship. Rows require
that relationship plus the generated Group permissions
`view group_node:discussion relationship` and
`view group_node:discussion entity`; the UI label for the latter is
`Entity: View any node entities` or similar depending on Group's provider, not
necessarily `Entity: View any content item entities`.

`lms_course_discussions` update `10001` closes the corresponding LMS Classes
permission gap. It aligns relationship access for Class roles that already
have discussion entity access and maps the Class view/create permissions onto
the parent Course. Without this mapping, a Class-enrolled learner can view an
individual discussion node while the Course Discussions View returns access
denied and its local-task tab remains hidden.

## LMS Classes student management

The LMS `Students` tab is not part of the base Group members page. It is
provided by the optional `lms_classes` module as the
`lms_course_students` View at `/group/{group}/students`, with the Add student
action at `/group/{group}/students/add`.

Update `10018` in `anu_to_lms_migrate` repairs existing migrated courses after
`lms_classes` is enabled: it installs missing LMS Classes default config,
grants course teacher roles `view students` and `add students`, and creates a
default `lms_class` child group for migrated courses that do not already have
one. This is needed because the migrated courses bypassed the normal LMS course
creation workflow that can create a default class for new courses. The
rerunnable `drush anu-to-lms:repair-students` command can also target a
non-migrated LMS Course with `--course-id=ID`, or all LMS Courses with
`--all-courses`, when test/manual Course groups have no target classes.

## Group 3 upgrade audit

Some staging databases may have needed a manual Group 2 to Group 3 repair
before Group's own update hooks ran cleanly. The read-only
`drush group3-schema-repair:audit [USER_ID]` command reports likely leftovers:
stale `group_content` config/View references, malformed `group.role.*` config,
missing `group_relationship.group_roles` field storage or membership field
instances, orphan rows in `group_relationship__group_roles`, and migrated LMS
course owner/user membership access. Use it to identify exact drift before
adding any repair command or update hook. If stale View references are the only
reported issue, `drush group3-schema-repair:repair-views` rewrites Views config
from Group 2 `group_content` references to Group 3 `group_relationship`
references using the same replacement pattern as Group's update hook.

On staging, Group update `10305` also aborted with
`Attempt to create a field without a field_name`. Diagnostics showed
`group_update_10300_detected_legacy_version = 1`, no old
`group_update_10300_detected_version` value, and Drupal's last-installed
schema repository still had `group_content fields=14` with
`group_relationship fields=0`. That means `10305` was running as if the Group
2 to 3 legacy path had completed, but the installed field-storage definitions
had not been copied to `group_relationship`. The standalone
`group3_schema_repair` module has no Anu or LMS dependency and provides
`drush group3-schema-repair:repair-repository`, which copies only those
missing installed definitions and refuses to overwrite existing
`group_relationship` definitions. Run it only in that exact
old-present/new-empty state, then run `drush updb -y`, `drush cr`, and
`drush group3-schema-repair:repair-group-roles-storage` if enabling LMS fails
because `field.storage.group_relationship.group_roles` is missing. Once
`anu_to_lms_migrate` is available, `drush group3-schema-repair:audit USER_ID` may
still report active-config/data drift. Use
`drush group3-schema-repair:repair-group-roles-instances` for missing
membership `group_roles` field instances and
`drush group3-schema-repair:repair-group-roles-table` for role-reference rows
attached to non-membership relationships.
`drush group3-schema-repair:repair-stale-config` handles the known remaining
Group 2 config names from Group update `10300`: `group.content_type.*`,
`field.storage.group_content.*`, `field.field.group_content.*`, and
`core.entity_*_display.group_content.*`.
It also repairs `dependencies.config` entries in other active configuration,
such as Pathauto patterns that still depend on a renamed
`group.content_type.*` object. The audit reports those dependencies before a
config import is attempted.

## Known documentation debt

Some older milestone/next-action prose in
`docs/anu_to_lms_migration_plan.md` predates the now-runnable media,
assessment, and course slices. Treat this handoff and the real-database runbook
as the current operational status, and correct the plan when the access gate is
validated.

## Anu LMS decommission

`anu_lms_decommission` is a standalone maintenance module for post-acceptance
removal of Anu LMS. Its commands inventory source nodes, paragraphs, terms,
ECK checklist results, Anu-owned config, external config dependencies,
source-referenced files, and target migration-map health before any destructive
action. `purge-content`, `remove-config`, and `uninstall` each require a
different literal confirmation token. The source purge retains every managed
file; file deletion must be a separately audited decision because target LMS
audio can still refer to the original file entity.

`lms_runtime` owns the live LMS activity bundles, fields, displays, roles, and
future LMS-course owner setup. Video activities reference Drupal core Remote
Video media entities; no custom video formatter is required. Its configuration
is optional so it can be enabled alongside the active migrated configuration
without recreating it. It is the runtime replacement for
`anu_to_lms_migrate`; the migration module is now only needed to operate or
inspect its migrations. Do not uninstall the migration module until
`lms_runtime` has been enabled and browser UAT has confirmed video playback,
activity editing, and course-owner access.

`lms_runtime` also contains a narrow compatibility override for LMS 1.1.18's
backwards-navigation calculation. Without it, opening a first activity in a
later lesson can emit an undefined `activity` delta warning when the prior
lesson status is initialized on demand.

The early `anu_checklist` target bundle is retired. Update `10003` converted
existing activities to the reusable `checklist` bundle while preserving their
IDs and lesson references, then removed the old bundle, field, and display
configuration. The obsolete defaults are no longer shipped, so a fresh
installation cannot recreate that bundle.

The decommission helper preserves the generic Document media type, its file
field, and its form/view displays. Although Anu LMS ships default definitions
for those objects, an existing site may own them and migrated resource links or
other content can still depend on them.

Malformed legacy Anu Assessment field-storage config is removed only after the
helper derives its identity from the config name and verifies that no active
field instance still uses it.

The decommission inventory and purge also include Anu Assessment Question and
Question result ECK entities. They are source-only historical assessment data
and remain out of migration scope.

For recovery after a failed uninstall, the helper treats an optional Anu ECK
entity type with no remaining base table as empty and removes only its stale
field config records rather than querying or recreating that table. Before
uninstall, it also clears orphaned deleted-field metadata for such missing
tables through Drupal's Field API repository service.

If a failed uninstall removes a static Anu content-entity table first, the
guarded command recreates its empty schema through Drupal's entity-definition
update API immediately before Core validates and completes the uninstall. This
applies to every missing static content-entity table provided by an anu_lms
module.

The related Commerce entitlement security work is tracked in the
[remediation plan](commerce_lms_entitlements_security_remediation_plan.md).
The PayPal plan policy tests passed locally, and the site owner reported
5 passing subscription kernel tests with 23 assertions and 3 controller
kernel tests with 5 assertions. The site owner also confirmed sandbox
checkouts and both tier-change redirects. Renewal verification remains open.

Browser testing exposed an undefined `dateFormatter()` call when the
subscription page contains a paid-through date. The controller now injects
`date.formatter`, and the site owner confirmed that the page works. The
populated-row regression in `EntitlementControllerCacheTest` passed in the
site owner's kernel run.

Tier-change browser testing then exposed Drupal's external redirect rejection.
`ChangeTierForm` now returns a `TrustedRedirectResponse` for the approval URL
received from PayPal. A fifth test in `SubscriptionReconciliationTest` covers
the form submission and response and passed in the site owner's kernel run.
That run reported a request-without-session deprecation. The test now attaches
a mock session before pushing its request, following Drupal's documented fix.
The site owner confirmed that the staging rerun is clean.

The site owner selected live bundle reconciliation with automatic enrollment
for security remediation item 6. The implementation now reconciles the current
base and VIP target sets, including lifetime purchases and paid-through
cancellations. The site owner reported that `EntitlementMembershipManagerTest`
and `SubscriptionReconciliationTest` both pass on staging. Using a labeled
development test entitlement on the lifetime reconciliation path, the site
owner also confirmed that adding a Course/Class target grants learner access
and removing it revokes that access after reconciliation. The production
setup guide documents adding new courses to offers, removal, and rollback.

Security remediation item 7 now distinguishes verified event duplicates from
backend failures, bounds request bodies at 1 MiB, and applies Drupal flood
control to signature verification at 120 requests per minute per source IP.
Event storage and database queue creation share a transaction. New
`PayPalWebhookTest` kernel coverage awaits execution on a bootstrapped site.
The test uses a simulated verifier and can run on dev without a sandbox
checkout. The sandbox PayPal MCP remained unavailable with HTTP 404, so the
official webhook integration documentation was used alongside Drupal MCP API
checks.
