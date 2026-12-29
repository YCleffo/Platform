# Education backend and installation

[Русский](EDUCATION_BACKEND.md) · English

Education operates as a Yii module with its own PostgreSQL schema and Core accounts.

## Boundaries and owners

Core owns Account, Person, Organization, memberships, RBAC and authentication. Education uses their public application interfaces. The composition root wires the modules together so the Core domain can run independently. Commercial holds no learning tables and does not issue Education accounts.

`EducationAccess` checks the active account, its owner, permissions, and membership in the selected organization through Core. Account locks also apply to previously resolved scopes. Teachers need an Education assignment. Group and lesson access depends on ownership, teacher assignment, and permission for the operation. Student portal selection requires `education.student.use`, an active student link, and permitted data processing. Each [family relationship](EDUCATION_PARENT.en.md) is verified separately.

| Data | Owner and behavior |
| --- | --- |
| Learning profile | Education uses the local profile name when set and otherwise displays the name from Core Person. The avatar is optional. |
| Groups and students | Education selects students from active people in the Core organization. |
| Lessons and attendance | Education records each lesson’s participants when it creates the lesson. New enrollments update the rosters of future lessons. |
| Lesson reports and results | Education stores one report per lesson with the topic, material covered and a comment. Each student has a separate result on an extensible, non-numeric scale. Attendance is recorded separately. |
| Group journal and student record | Both views use recorded lessons, attendance and results. The server filters by date range, student, curriculum in the snapshot and result status. Totals cover the displayed page and count attendance records. |
| Student accounts | An invitation links a student to a Core account. Revoking the link preserves learning history. Core manages passwords and sessions. |
| Activities and attempts | [Activity](ACTIVITY_ENGINE_V3.en.md) owns activities, versions, assignments, attempts, and grading. Education checks the learning context and owns journal projections, homework results, and achievements |
| Schedule and timeline | Saved lessons and events ordered by time and ID. |
| Needs attention | Lessons with recorded absences on the preceding local day. The section is hidden if there are none. |
| Messaging and notifications | [Chat](CHAT_ARCHITECTURE.en.md) owns conversations, messages, and read positions. [Notifications](NOTIFICATIONS.en.md) owns the shared inbox and delivery. Education supplies the learning or family context |
| Materials and avatars | Education stores metadata in PostgreSQL and files in private storage outside the web root. |
| Computers and sessions | DeviceManagement (`device_management`) manages per-device keys, single-use enrollment codes, ordered session transitions and one active session per device. |
| Student documents | Storage (`storage`) manages versions, manifests, conflicts and short-lived tickets. File contents live outside PostgreSQL. |

Organizations, lessons, materials and events have separate empty states. Errors remain visible. Production never creates demo data. The test tools create synthetic accounts and Core rosters only after verifying that the environment is disposable.

## Application Services

`EducationService` dispatches reads and writes within a verified scope. `EducationLessonService` handles lessons, attendance, the journal, and materials. `EducationRosterService` handles groups, people, invitations, and profiles. `EducationStudentService` handles student workspaces, `EducationFileService` handles files, and `EducationPage` builds paginated projections. `EducationActivityService` preserves learning-specific checks and compatibility for `/api/education` routes and delegates commands to `ActivityEngineService`. History reads and personal-data operations still account for older Education activity records.

## HTTP and Interface

The [parent workspace architecture](EDUCATION_PARENT.en.md) describes family relationships, invitations and the separate parent access scope.

[Education](../../contracts/openapi/education.yaml), [Homework](../../contracts/openapi/homework.yaml), and the [parent workspace](../../contracts/openapi/education-parent.yaml) define the active APIs. For organization-scoped requests the client passes the UUID in `X-Platform-Organization`. The server also accepts `X-Education-Organization` for compatibility. Conflicting IDs across headers, query or body return `400`. The `organizationId` parameter alone cannot replace a required header. The server rechecks access and returns personal responses with `Cache-Control: no-store`. Collections with `nextOffset` return up to 50 records per page. The teacher schedule accepts up to 93 inclusive local calendar days and rejects a query if it matches more than 500 lessons or 500 events. Student and parent schedules accept up to 31 inclusive days and return up to 100 lessons. The parent API reports truncation with `truncated`. Day boundaries follow the IANA time zone and daylight saving transitions.

A teacher’s personal notes are schedule events with `kind: note`. Teachers can create notes using the button or by clicking an empty time slot, open them in a dialog, and move them by dragging or changing the start in the dialog. The grid snaps to 15-minute intervals. Moving a note in month view preserves the local time. Creating a note via `POST /api/education/events` and moving it via `PUT /api/education/events/{id}/time` require `education.schedule.manage`. The server checks ownership, organization and access restrictions, preserves duration and compares `previousStartsAt` with the current start. Repeating a move to the saved start returns the record. A conflicting move returns `409`.

Teachers open the schedule at `/calendar` and manage groups, students, and lessons through `/people` and record details. The roster and device assignment dialog send `q` to `GET /api/education/students` and load results one page at a time. The group roster uses the same parameter with `GET /api/education/groups/{id}/students`. Both endpoints search all pages for partial student names and student IDs regardless of case. Queries can contain up to 160 characters. The offset counts accessible matches after the organization, teacher scope, student membership, and processing restrictions are checked. The student workspace at `/student/*` includes the schedule, diary, homework, activities, progress, and documents. The parent workspace at `/parent/*` shares the learning components and has its own access scope. Both workspaces and the teacher schedule use `AppCalendar` within their respective API constraints. The schedule includes lessons that overlap the selected dates, including those that started the day before. A lesson ending at the start of the period belongs to the preceding period. Student and parent calendars request activity progress for the visible dates. Core authenticates users. Students and parents activate their workspaces using one-time invitations. The [frontend documentation](../frontend/README.en.md) describes the shared layouts, tables, and navigation.

The journal and group activities use the same paginated student search. History filters also offer participants whose results the teacher can already see for the selected period. A past result alone does not qualify a student for a new assignment. The assignment list loads on demand. For `GET /api/education/activities/assignments?groupId=…`, the server verifies teacher access to the group and selects group assignments and individual assignments for its current students before pagination. Visible individual assignments in this mode include `studentName`.

Activity progress and attempt history have independent pages. In `GET /api/education/groups/{id}/activity-progress`, `studentId` filters the current roster before applying `offset`. The `nextOffset` field identifies the next page or contains `null`. Former members remain available in authorized attempt history.

The teacher profile opens with data already loaded for the header. When the result of a save is uncertain, manual reconciliation reads `GET /api/education/profile` once for the current organization and updates both the header and the form.

### Lifecycle rules

`GET /api/workspace/dashboard?view=student` confirms the current student binding and returns the learning blocks for its current organization. The completed session journal includes accepted checks related to associated homework. The check record remains in Homework, while the journal shows its allowed projection. The parent receives the result through his verified child context.

The teacher workspace requests `/api/education/today/header?includeUnread=0`. The shared notification center provides the unread count, so a notification failure leaves the header and learning sections usable. The route still checks the session, organization and teaching role.

#### Attempts, results and updates to learning records

Education gets results, summaries and attempt counts through [ActivityOverview](../../apps/backend/src/Activity/Application/ActivityOverview.php). For history, assignments, journal, homework and achievements that require joins to learning data, [ActivityReadProjection](../../apps/backend/src/Activity/Application/ActivityReadProjection.php) provides parameterized subqueries with a mandatory organization. Activity controls the projected fields and result visibility. Education applies student, group and teacher access checks in the same statement before sorting and limiting the page. The subqueries exclude the `answers` field.

The group history endpoint `GET /groups/{id}/activity-results` accepts the `activity` code, optional `from` and `to` dates, a `studentId` filter and an `offset`. The server scopes results to an authorized group in the current organization and filters before paging, returning up to 50 attempts. A student outside the group yields an empty list. An inaccessible group returns 404. Both dates are inclusive in the teacher's time zone. Selecting a student for analytics and history leaves the recipient of a new assignment unchanged.

- Activity owns assignment, start, draft, deadlines, automatic and manual grading, publication and revocation. At the deadline the server uses only saved answers. [Education attempt routes](../../contracts/openapi/education-activities.yaml) verify learning access and delegate to the same Activity service. Send the current `stateVersion` as `version` to edit the draft. A stale version returns `409 state_conflict`. Editing a finished attempt returns `409 attempt_finished`.
- When publishing homework exercises or adding recipients, Education sends Activity only students who lack an assignment. Activity checks access to all recipients and pins the same exercise version for everyone. Denied access to any student rolls back publication. Education links the recipients to the assignments and sends notifications in the same transaction.
- Education updates learning records under the attempt lock in the same PostgreSQL transaction. Each update requires the relevant student link, lesson, open assignment or published result. Linking an attempt still leaves a separate homework submission step. Marks appear in the journal for a completed lesson. Awards require a valid published result. Expired attempts earn no award. The transaction records notifications in the shared notification center. External delivery runs separately.
- `activity_journal_sync.delivery_key` records the attempt ID and revision only after the required changes succeed. Each homework link belongs to an answer revision. After a return for revision, the student must start a new attempt. The current verified grade updates one achievement record per attempt. Revocation removes its contribution. An earlier attempt or revision cannot replace a newer lesson result. If a required write fails, a retry starts the operation again. If the response was lost after commit, a retry returns the saved state.
- For homework, `submission.activityResult` shows the selected attempt's result. Before submission, the server selects a passing attempt for the current answer according to `attemptPolicy`. For `first` and `latest`, submission time determines the order, with the attempt ID breaking ties. Regrading preserves that order. If no attempt qualifies, a student can preview a failed attempt but cannot submit it. When `speedMeasured=false`, the answer and its history label the speed as unconfirmed and omit its numeric value from the display.
- Each submission keeps its own attempt and files. Earlier versions remain in the history after a return for revision. Students see only the files currently attached to their draft. Teachers receive files from submitted versions. A student's `assignment.studentIds` contains only their own ID.
- Recipient lists, including earlier assignment revisions, journal entries, review queues and counts respect the teacher's current access and the student's data processing restrictions. Replaying a submission or review with the same key rechecks access to the assignment and student, result visibility and permission to display the reviewer's name. Assignments in Trash are unavailable, including in the parent workspace.
- In the client, `PENDING_REVIEW` means the work is awaiting grading. The student and parent can see scores for `EVALUATED`, `COMPLETED` and `EXPIRED` attempts only after publication (`resultsPublished=true`). Answer disclosure also depends on the exercise version's reveal policy.
- Graded and published `EXPIRED` attempts count towards progress and recent results on the parent home page. The separate typing history and the `activities` list in the parent progress response include only published `EVALUATED` and `COMPLETED` attempts. The student attempt history also lists expired attempts as `expired` without a grade on that row. History represents `rawScore` and `maxScore` as numeric strings or `null`.

To inspect historical records, use a restored copy and the [read-only projection check](../../scripts/database/check-education-activity-projections.sql) for a specific organization (`psql -X … -v organization=<uuid> -f scripts/database/check-education-activity-projections.sql`). Compare the IDs and revisions with current student access, lesson completion and the homework answer revision. An old marker alone cannot prove all writes succeeded. To repair grades, answers or awards, replay the verified IDs through the same projector while holding the current revision lock. Disable external delivery on the copy.

| Record | Allowed changes |
| --- | --- |
| Group | Rename the group or change its membership before archiving. Archiving preserves the group, roster and history. Resolve scheduled lessons before archiving. |
| Group links | One link per pair within the organization supports navigation in both directions. Creating or removing a link requires access to both groups. Only accessible neighbors appear. An archived group can still be reached through existing links to view its history. New links require active groups. |
| Member | Adding a member is idempotent and preserves other memberships. Removal affects only the selected group. A transfer within one owner’s scope moves membership and future attendance snapshots atomically without creating a duplicate in the destination group. |
| Lesson `scheduled` | Edit the title, group, time and location. Reschedule or cancel the lesson, or complete it once it has started. Two scheduled lessons of the same owner cannot overlap. Adjacent intervals and overlapping events are allowed. |
| Lesson `completed` | Schedule, group, title and location are read-only. Teachers can correct attendance and add materials. Existing materials remain in history. Corrections to the lesson report or student results add a revision and preserve earlier versions. |
| Lesson `cancelled` | Schedule and attendance are read-only. Materials may be removed. A cancelled lesson cannot be completed. Attempts to change the report or student results return `409 lesson_cancelled`. |
| Student result | Each row belongs to the lesson and student. Removal from a group, transfer and archiving preserve history. The non-numeric statuses `pending`, `mastered`, `developing` and `needs_support` can be extended by migration. |

Completion and cancellation are idempotent. Saving a completed or cancelled lesson unchanged returns its current state. Changed values produce `409 lesson_locked`. A lesson can move to another group only before attendance is recorded. Later moves return `409 attendance_recorded`. Switching organizations, revoking roles or permissions and supplying another teacher’s IDs do not expose that teacher’s resources.

Active group selection uses search and pagination through `GET /api/education/groups`. An exact ID filter preserves a preselection across pages. When adding or transferring a student from their record, the available groups are scoped to the Education record owner. Groups with identical names have distinct IDs. If a create response is lost, look up the client-generated ID before retrying the same request.

`GET /api/education/groups/{id}/attendance` returns up to seven local calendar days, paginated by lesson. The roster comes from each lesson’s saved snapshot. Both editors use `PUT /api/education/lessons/{id}/participants/{studentId}` and require `education.schedule.manage`. One server timestamp determines which lessons have started and which future rosters to update. Completed lessons stay in the diary after a student leaves the group. Previous participation alone gives no access to materials, meeting details or the group chat.

Materials and avatars are stored in the private Education bucket through `FileStore`. Clients transfer bytes via a temporary object or the server. At publication, the server checks size and content, computes SHA-256 and compares it with the digest declared for the transfer. `S3FileStore` detects MIME from the first 256 KiB and checks the extension for some formats.

- Lesson materials, assignment files and answer attachments must be between 1 byte and 10 MiB. Supported formats include PNG, JPEG, WebP, GIF, PDF, DOCX, XLSX, PPTX, JSON, CSV, Markdown, text, MP3, WAV, Ogg and M4A audio, and MP4 and WebM video. Office documents accept their corresponding MIME type or ZIP with the appropriate extension. Other `text/*` types, XML, JavaScript and YAML are stored as `text/plain`.
- Avatars must be PNG, JPEG or WebP images up to 2 MiB and 20 million pixels.
- Homework allows up to 20 materials per assignment and 20 attachments in each recipient's current draft. Exceeding either limit returns `422 attachment_limit`. Independently, one account may have up to 20 unexpired `pending` uploads across Education. The next one returns `429 upload_limit`.

Before physical deletion, background cleanup checks for active references and the backup lock. The interface prevents deletion of materials from completed lessons.

Teachers, students, and parents use the shared Messenger. Education checks the account’s current teaching assignment, student enrollment or family relationship and the corresponding permissions. Students see teachers in their active groups. Teachers retain access to their own archived group history. A conversation with a guardian requires a specific child’s context. [Chat architecture](CHAT_ARCHITECTURE.en.md) covers reading, delivery, and access revocation.

The typing trainer stores every completed attempt separately, including multiple attempts on the same day. When time runs out, the server grades the last saved draft. History shows the completion date and time, speed and accumulated practice points. The balance covers all available history even when the chart displays only the latest 30 results.

In Core admin, open **Modules → Activity → Typing incentive**. The `typing.incentive` setting controls practice points per attempt. The default is one point and the range is 0–100. Zero disables awards. The [award rule](../../apps/backend/src/Activity/Application/TypingIncentive.php) requires a passing attempt, verified speed and at least 20 correctly typed characters. Eligible `mode` values are `words` and `quote`, with `submode` set to `time`, `words` or `quote`. The setting applies to new results. Replays and regrading do not award points again. Points cannot be purchased, withdrawn or transferred.

## Installation and explicit access grants

Both `EDUCATION_ENABLED=0` and `VITE_EDUCATION_ENABLED=0` are the defaults. Education HTTP routes and pages are absent in this configuration.

1. Set `EDUCATION_ENABLED=1` when starting `php yii runtime:migrations:apply` through a separate migrator connection. The command applies the full Core and Education plan, checks the SHA-256 hashes of module migrations, and registers the disabled Education module.
2. Repeat [database role provisioning](../../scripts/operations/provision-db-role.sh) with `SCHEMAS=core,platform_runtime,public,storage,media,activity,realtime,notifications,chat,workspace,education,device_management`. Reuse the distinct secrets for the owner, application and service roles. The application role reads the migration ledgers and serves HTTP requests.
3. Set `EDUCATION_ENABLED=1` for Yii, run `composer yii-config-rebuild` and restart the service. Configure the private Education bucket and [S3 connection](../operations/STORAGE_02.en.md).
4. In Core admin, enable `education` and grant the `education.teacher` role to the chosen account. The person must be active and a member of the organization.
5. Run `php yii education:teacher:assign --actor <admin-account-uuid> --account <teacher-account-uuid> --organization <organization-uuid>`. The command verifies the active administrator’s `core.rbac.manage` permission and the target membership. It assigns only the selected teacher.
6. Build the frontend with `VITE_EDUCATION_ENABLED=1`, deploy it with a working Core API proxy and open `/education/login`. Commercial continues to serve the root route `/`.

Disabling `education` in Core immediately blocks access to the module API. To remove the routes, turn off both environment flags, rebuild the frontend and server configuration and restart the affected services.

## Verification and processing of personal data

`tests/Education` and `tests/Foundation` exercise the APIs on a disposable database with `EDUCATION_ENABLED=1`. Coverage includes roles and access scope, time zones, group and lesson lifecycles, learning history, files, invitations, Activity attempts, and personal-data handling. The [CI workflow](../../.github/workflows/ci.yml) runs the main browser suite and student, parent, and device workspace scenarios in `education-roles-browser`. The `education-frontend07-browser` job covers enrollment and the journal, classrooms, and Storage recovery. Each job uses its own isolated environment.

Core interfaces connect export, correction, retention candidates, grounds other than consent, purpose restrictions and erasure. For `education.workspace` the handler locks the case item ID in the Core transaction and checks `education.privacy_receipts`. A completed item returns its recorded result and leaves later work untouched. For a new item, `WorkspaceErasureScope` identifies linked accounts, student records, family data and assignments. After checking the applicable grounds and dependencies the handler removes authorized records and queues S3 objects for cleanup. It records the result by `item_id` last in the same transaction. Physical cleanup runs separately.

Each installation defines its processing purposes, retention policies and evidence of legal grounds. Synthetic test data cannot establish a legal basis for processing.

## Operating Education

Before starting a session, DeviceManagement checks the teacher’s access to the student through Education and the student’s processing restrictions for the `device` category and `device.account` resource. Session history, notifications and Realtime also respect restrictions on individual `classroom.session` resources. History is filtered before pagination. After the student leaves the organization, their name and session history are hidden. The device owner can still end or recover the session with current permissions. Notifications and Realtime share only technical identifiers and state with the owner when processing is allowed for the student and the session.

Each heartbeat from an enrolled computer updates `last_seen_at`. The `device_management.device_heartbeats` table records the first snapshot, state changes and reconnection after more than 90 seconds. Reordering keys in identical JSON does not add a snapshot. On a `classroom.device.updated` event containing the device ID, the client requests current data from DeviceManagement. The event excludes diagnostics, student names and device credentials.

While details are open, updates for other computers refresh the list on close. Editing or confirming an action defers the next read. After 90 seconds since last contact, the client rechecks availability with the server. With Realtime disconnected, the visible page falls back to a check every 30 seconds while online.

1. The workspace supports retention candidates, legal grounds beyond consent, purpose restrictions, metadata and file erasure and acknowledgement by case item ID. Configure production purposes, policies, evidence and file backups before release.
2. Education has a separate [catalog and diagram](../database/README.en.md), [reference](../education-database-coverage.en.md) and migration hash check. The combined [Platform Core diagram](../database/Platform_Core.dbml) includes Education and its cross-schema references. The Core/Runtime diagram shows only its own module and external references.
3. Configure persistent private storage and back it up with the database. Use shared storage through `FileStore` for multiple replicas. Test uploading and downloading across replicas. After restoring, verify each file’s SHA-256 digest and size.
4. Exercise large lists, schedules, messaging, files and export limits. Large exports use Core’s `exportToStream` path. The Education contributor caps its section at 1,000 records and rejects larger sections without returning partial data.

See [privacy contributors](PRIVACY_MODULE_CONTRIBUTORS.en.md), [retention and erasure](RETENTION_ERASURE.en.md) and [backup and recovery](../operations/BACKUP_RESTORE.en.md).

## Object storage

For `multipart/form-data` uploads of materials, avatars and homework, the HTTP request limit is 12 MiB including form fields and framing. `FileStore` enforces the separate file size limit while reading the upload.

Education uses the shared S3 factory. Direct transfers are bound to the current user. Confirmed objects are stored separately from temporary uploads. Back up PostgreSQL and object data together. See [S3 configuration and maintenance](../operations/STORAGE_02.en.md).
