# Education: server section and installation

[Русский](EDUCATION_BACKEND.md) · English

Education operates as a Yii module with its own PostgreSQL schema and Core accounts.

## Boundaries and owners

Core owns Account, Person, Organization, memberships, RBAC, and authentication. Education uses their public application interfaces. The domain of Core is independent of Education; the connection handles the dependency base. Commercial does not contain educational tables and does not provide Education accounts.

`EducationAccess` checks the active account, its owner, permissions, and membership in the selected organization through Core. Account locks also apply to previously resolved scopes. Teachers need an Education assignment. Group and lesson access depends on ownership, teacher assignment, and permission for the operation. Student portal selection requires `education.student.use`, an active student link, and permitted data processing. Each [family relationship](EDUCATION_PARENT.en.md) is verified separately.

| Data | Owner and behavior |
| --- | --- |
| Learning profile | Education; own name, otherwise Core Person name; avatar is optional |
| Groups and students | Education; student is selected from the active list of people in Core organization |
| Classes and attendance | Education; participants are recorded upon creation, new enrollments are added to future classes |
| Classifications and class results | Education; one class report (topic, completed, comment) and a separate result for each student. Performance is not mixed with attendance, the scale is non-numerical and extended |
| Group journal and student card | Projections of saved classes, attendance and results. The journal is filtered on server based on period, student, program, image capture and result status. The table totals belong to the displayed page and use attendance facts rather than class results |
| Student accounts | Education refers to Core Account: activation via one-time invitation, feedback does not remove the learning history. Passwords and sessions remain in Core |
| Activities and attempts | [Activity](ACTIVITY_ENGINE_V3.en.md) owns activities, versions, assignments, attempts, and grading. Education checks the learning context and owns journal projections, homework results, and achievements |
| Schedule and chronology | Projections of actual classes and events, sorted by time and ID |
| Requires attention | Classes of previous local day with retained absences; empty list hides the block |
| Messaging and notifications | [Chat](CHAT_ARCHITECTURE.en.md) owns conversations, messages, and read positions. [Notifications](NOTIFICATIONS.en.md) owns the shared inbox and delivery. Education supplies the learning or family context |
| Materials and avatar | Education; database metadata, closed file adapter outside the web server root |
| Computers and sessions | DeviceManagement (`device_management`); devices with own keys, one-time registration codes, strictly ordered session transitions, one active session per device |
| Student documents | Storage (`storage`); versions, manifests, conflicts, and short-token tickets; binary data outside PostgreSQL |

The absence of organizations, classes, materials, and events has its empty state. Errors do not turn into a successful empty response. The working environment does not create demonstration data. Test accounts and Core lists are created only after checking the disposable environment.

## Application Services

`EducationService` dispatches reads and writes within a verified scope. `EducationLessonService` handles lessons, attendance, the journal, and materials. `EducationRosterService` handles groups, people, invitations, and profiles. `EducationStudentService` handles student workspaces, `EducationFileService` handles files, and `EducationPage` builds paginated projections. `EducationActivityService` preserves learning-specific checks and compatibility for `/api/education` routes and delegates commands to `ActivityEngineService`. History reads and personal-data operations still account for older Education activity records.

## HTTP and Interface

Family relationships, invitations and separate parent scope are described in [parent room architecture](EDUCATION_PARENT.en.md).

[Education](../../contracts/openapi/education.yaml), [Homework](../../contracts/openapi/homework.yaml), and the [parent workspace](../../contracts/openapi/education-parent.yaml) define the active APIs. For organization-scoped requests the client passes the UUID in `X-Platform-Organization`. The server also accepts `X-Education-Organization` for compatibility. Conflicting IDs across headers, query or body return `400`. The `organizationId` parameter alone cannot replace a required header. The server rechecks access and returns personal responses with `Cache-Control: no-store`. Collections with `nextOffset` return up to 50 records per page. The teacher schedule accepts up to 93 inclusive local calendar days and rejects a query if it matches more than 500 lessons or 500 events. Student and parent schedules accept up to 31 inclusive days and return up to 100 lessons. The parent API reports truncation with `truncated`. Day boundaries follow the IANA time zone and daylight saving transitions.

A teacher’s personal notes are schedule events with `kind: note`. Teachers can create notes using the button or by clicking an empty time slot, open them in a dialog, and move them by dragging or changing the start in the dialog. The grid snaps to 15-minute intervals. Moving a note in month view preserves the local time. Creating a note via `POST /api/education/events` and moving it via `PUT /api/education/events/{id}/time` require `education.schedule.manage`. The server checks ownership, organization and access restrictions, preserves duration and compares `previousStartsAt` with the current start. Repeating a move to the saved start returns the record. A conflicting move returns `409`.

Teachers open the schedule at `/calendar` and manage groups, students, and lessons through `/people` and record details. The roster and device assignment dialog send `q` to `GET /api/education/students` and load results one page at a time. The group roster uses the same parameter with `GET /api/education/groups/{id}/students`. Both endpoints search all pages for partial student names and student IDs regardless of case. Queries can contain up to 160 characters. The offset counts accessible matches after the organization, teacher scope, student membership, and processing restrictions are checked. The student workspace at `/student/*` includes the schedule, diary, homework, activities, progress, and documents. The parent workspace at `/parent/*` shares the learning components and has its own access scope. Both workspaces and the teacher schedule use `AppCalendar` within their respective API constraints. The schedule includes lessons that overlap the selected dates, including those that started the day before. A lesson ending at the start of the period belongs to the preceding period. Student and parent calendars request activity progress for the visible dates. Core authenticates users. Students and parents activate their workspaces using one-time invitations. The [frontend documentation](../frontend/README.en.md) describes the shared layouts, tables, and navigation.

The journal and group activities use the same paginated student search. History filters also offer participants whose results the teacher can already see for the selected period. A past result alone does not qualify a student for a new assignment. The assignment list loads on demand. For `GET /api/education/activities/assignments?groupId=…`, the server verifies teacher access to the group and selects group assignments and individual assignments for its current students before pagination. Visible individual assignments in this mode include `studentName`.

Activity progress and attempt history have independent pages. In `GET /api/education/groups/{id}/activity-progress`, `studentId` filters the current roster before applying `offset`. The `nextOffset` field identifies the next page or contains `null`. Former members remain available in authorized attempt history.

The teacher profile opens with data already loaded for the header. When the result of a save is uncertain, manual reconciliation reads `GET /api/education/profile` once for the current organization and updates both the header and the form.

### Lifecycle rules

`GET /api/workspace/dashboard?view=student` confirms the current student binding and returns the learning blocks for its current organization. The completed session journal includes accepted checks related to associated homework. The check record remains in Homework, while the journal shows its allowed projection. The parent receives the result through his verified child context.

Teacher interface requests `/api/education/today/header?includeUnread=0`. The counter operates on a common notification center, so a failure in this module does not block the loading of the header and learning sections. Session checks, organization, and learning roles are preserved on the path.

#### Attempt, result, and learning consequences

Education gets results, summaries and attempt counts through [ActivityOverview](../../apps/backend/src/Activity/Application/ActivityOverview.php). For history, assignments, journal, homework and achievements that require joins to learning data, [ActivityReadProjection](../../apps/backend/src/Activity/Application/ActivityReadProjection.php) provides parameterized subqueries with a mandatory organization. Activity controls the projected fields and result visibility. Education applies student, group and teacher access checks in the same statement before sorting and limiting the page. The subqueries exclude the `answers` field.

The group history endpoint `GET /groups/{id}/activity-results` accepts the `activity` code, optional `from` and `to` dates, a `studentId` filter and an `offset`. The server scopes results to an authorized group in the current organization and filters before paging, returning up to 50 attempts. A student outside the group yields an empty list. An inaccessible group returns 404. Both dates are inclusive in the teacher's time zone. Selecting a student for analytics and history leaves the recipient of a new assignment unchanged.

- Activity possesses designation, launch, draft, deadline, automatic and manual evaluation, publication, and review. Completion by deadline occurs on the server and only uses already saved responses. The old Education route normalizes input and triggers the same Activity command.
- When publishing homework exercises or adding recipients, Education sends Activity only students who lack an assignment. Activity checks access to all recipients and pins the same exercise version for everyone. Denied access to any student rolls back publication. Education links the recipients to the assignments and sends notifications in the same transaction.
- Education synchronously applies educational consequences under the lock of the attempt in the same PostgreSQL transaction. Inapplicable consequences of skipping are explicitly ignored: no educational attachment, no class for the result, assignment closed, or result not yet published. The DZ attachment does not replace a separate homework submission. The grade appears in the completed class journal, and the reward requires a truly published result. An expired attempt does not award a reward. Attached notifications are registered in the existing notification center, and are not sent via external channels from the transaction.
- The marker `activity_journal_sync.delivery_key` stores the attempt ID and its revision only after mandatory changes. The DZ attachment is attached to the response number and does not use the attempt started before the assignment return. One proof of attempt achievement is updated from the current confirmed grade. Upon feedback, it stops affecting rewards. The old revision and grade of an earlier attempt do not replace the new result of a completed class. If the mandatory entry fails, a repeat submission starts the operation again, and a repeat after a lost successful response returns the existing state.
- For homework, `submission.activityResult` shows the selected attempt's result. Before submission, the server selects a passing attempt for the current answer according to `attemptPolicy`. For `first` and `latest`, submission time determines the order, with the attempt ID breaking ties. Regrading preserves that order. If no attempt qualifies, a student can preview a failed attempt but cannot submit it. When `speedMeasured=false`, the answer and its history label the speed as unconfirmed and omit its numeric value from the display.
- Each submission keeps its own attempt and files. Earlier versions remain in the history after a return for revision. Students see only the files currently attached to their draft. Teachers receive files from submitted versions. A student's `assignment.studentIds` contains only their own ID.
- Recipient lists, including earlier assignment revisions, journal entries, review queues and counts respect the teacher's current access and the student's data processing restrictions. Replaying a submission or review with the same key rechecks access to the assignment and student, result visibility and permission to display the reviewer's name. Assignments in Trash are unavailable, including in the parent workspace.
- In the client, `PENDING_REVIEW` means the work is awaiting grading. The student and parent can see scores for `EVALUATED`, `COMPLETED` and `EXPIRED` attempts only after publication (`resultsPublished=true`). Answer disclosure also depends on the exercise version's reveal policy.
- Expired attempts count towards student progress and appear in recent results for parents after grading and publication. Award rules for expired attempts remain unchanged.

For the analysis of old records, use the restored copy and [only for reading check of projections](../../scripts/database/check-education-activity-projections.sql) with explicit organization (`psql -X … -v organization=<uuid> -f scripts/database/check-education-activity-projections.sql`). Compare the found IDs and revisions with the student’s current access, class readiness, and DZ answer version. The old marker alone does not prove all entries. Do not correct assessments, answers, or rewards directly: only a separate, verified re-play of exact IDs through the same projector under the lock of the current revision is allowed. Do not send external notifications from the copy.

| Content | Allowed changes |
| --- | --- |
| Group | Renaming and changing composition are only allowed until archiving; archiving preserves the group, composition, and history. Archiving is prohibited while there are scheduled classes. |
| Group connections | Bidirectional navigation. One row per pair within the organization. To create or break connections, access must be required to both groups. Reading shows only available neighbors. Archived groups do not participate in new connections, but are visible in previously created connections for transition to history. |
| Participant | Addition is idempotent and preserves other groups. Deletion removes only one membership. A transfer within the owner’s scope atomically transfers membership and future attendance records, without creating a second entry in the target group. |
| Class `scheduled` | Complete editing of the name, group, time, and place; relocation and cancellation; completion after initiation. Intersection with another scheduled activity is prohibited; adjacent intervals and events are allowed. |
| > Lesson `completed` | Schedule, group, title, and location only for reading; attendance can be adjusted; materials can be added; deletion from history is prohibited. Results of the lesson and each student's score can be saved and corrected; correction adds a revision without deleting the history. |
| Lesson `cancelled` | Schedule and attendance are only for reading; materials can be removed; it is not possible to finish a canceled class. It is prohibited to change the results and outcomes — `409 lesson_cancelled`. |
| Student's result | Line is associated with the class and student, not with group membership: exceptions, translation, and archiving preserve history. Statuses `pending`, `mastered`, `developing`, `needs_support` can be extended via migration; a numerical scale is not provided. |

Repeated completion and re-removal are idempotent. Repeating the editing of a completed or removed session with the same values returns the current state, while with changed values it returns `409 lesson_locked`. Changing the group of the session is allowed only when there is no marked attendance; otherwise it returns `409 attendance_recorded`. Changing the organization, role, or permission, as well as other users' IDs, does not reveal the teacher's resources.

The selection of an active group uses search and pagination `GET /api/education/groups`. The exact filter by ID preserves the pre-selection regardless of page. For translation and addition from student card, the selection is limited by the record owner's Education. Different IDs for the same names. If no result is found, you can check by client ID and safely repeat the same request.

Weekly attendance is calculated through `GET /api/education/groups/{id}/attendance`. The request is limited to seven local calendar days and is divided into class pages. The list of participants for each class is taken from the saved photo. Both editors use the same `PUT /api/education/lessons/{id}/participants/{studentId}` and require `education.schedule.manage`. The boundary for starting and updating future participations is determined by a single server time. Completed classes remain in the diaries after the student leaves the group, but previous participation does not restore access to materials, meeting place, or group chat.

Materials are stored in a closed bucket called Education through `FileStore`. For materials, PDF, `text/plain`, PNG, JPEG, and WebP up to 10 MiB are supported. The avatar is limited to 2 MiB and 20 million pixels. When uploading, the content, length, and SHA-256 are verified. Bytes are sent via a temporary transfer object or through a server. Before physically deleting the object, background cleanup checks for active links and backup locking. Materials from completed sessions are protected from deletion through the interface.

Teachers, students, and parents use the shared Messenger. Education checks the account’s current teaching assignment, student enrollment or family relationship and the corresponding permissions. Students see teachers in their active groups. Teachers retain access to their own archived group history. A conversation with a guardian requires a specific child’s context. [Chat architecture](CHAT_ARCHITECTURE.en.md) covers reading, delivery, and access revocation.

In the trainer, each completed attempt by the student is saved separately, even if there are multiple attempts per day. After a period of time, the trainer evaluates the last saved draft. The history shows the date and time of completion, speed, and accumulated learning points. The balance takes into account all available history, even if only the last 30 results are displayed on the graph.

In the control panel, open "Modules", then "Activity Settings" and the "Reward for Printing" item. By default, one unit is awarded for a successful attempt with no less than 20 correctly typed characters in words or quotes, including via timer. You can select between 0 to 100 units, where 0 disables awarding. The setting applies to new results. Repeating submissions and score recalculation do not re-assign currency. These are educational points that cannot be bought, withdrawn, or transferred.

## Installation without automatic access grant

By default `EDUCATION_ENABLED=0`, `VITE_EDUCATION_ENABLED=0`: HTTP routes and pages are absent. Adoption of the architecture is not included in the module itself.

1. Set `EDUCATION_ENABLED=1` when starting `php yii runtime:migrations:apply` through a separate migrator connection. The command applies the full Core and Education plan, checks the SHA-256 hashes of module migrations, and registers the disabled Education module.
2. [database role assignment](../../scripts/operations/provision-db-role.sh) with `SCHEMAS=core,platform_runtime,public,storage,media,activity,realtime,notifications,chat,workspace,education,device_management` and previous separate secrets of the owner, application and service roles. The application role reads migration logs and serves HTTP.
3. Set `EDUCATION_ENABLED=1` in Yii, execute `composer yii-config-rebuild` and restart the environment. Configure the closed Education bucket and [S3 instructions](../operations/STORAGE_02.en.md) connection parameters.
4. Through Core administration, enable `education`, assign role `education.teacher` to a specific Account. Required are an active Person and membership in the required organization.
5. Separately perform `php yii education:teacher:assign --actor <admin-account-uuid> --account <teacher-account-uuid> --organization <organization-uuid>`. Verify the current admin with `core.rbac.manage` and the target participant. No mass assignment to existing users is allowed.
6. `VITE_EDUCATION_ENABLED=1` interface, place it with a working proxy Core API, and open `/education/login`. The root directory Commercial `/` is saved.

Disabling the Core module immediately blocks the API. To completely remove the routes, disable both environment flags and rebuild/restart the relevant components.

## Verification and processing of personal data

`tests/Education` and `tests/Foundation` exercise the APIs on a disposable database with `EDUCATION_ENABLED=1`. Coverage includes roles and access scope, time zones, group and lesson lifecycles, learning history, files, invitations, Activity attempts, and personal-data handling. The [CI workflow](../../.github/workflows/ci.yml) runs the main browser suite and student, parent, and device workspace scenarios in `education-roles-browser`. The `education-frontend07-browser` job covers enrollment and the journal, classrooms, and Storage recovery. Each job uses its own isolated environment.

Core interfaces connect export, correction, retention candidates, grounds other than consent, purpose restrictions and erasure. For `education.workspace` the handler locks the case item ID in the Core transaction and checks `education.privacy_receipts`. A completed item returns its recorded result and leaves later work untouched. For a new item, `WorkspaceErasureScope` identifies linked accounts, student records, family data and assignments. After checking the applicable grounds and dependencies the handler removes authorized records and queues S3 objects for cleanup. It records the result by `item_id` last in the same transaction. Physical cleanup runs separately.

Synthetic tests verify candidates, bases, constraints, destruction, and files. Production goals, policies, and evidence of bases are defined by the installation configuration; they are not extracted from tests. Public posting, multiple replicas, and production credentials are not confirmed by this change.

## Education operation

Before starting a session, DeviceManagement checks the teacher’s access to the student through Education and the student’s processing restrictions for the `device` category and `device.account` resource. Session history, notifications and Realtime also respect restrictions on individual `classroom.session` resources. History is filtered before pagination. After the student leaves the organization, their name and session history are hidden. The device owner can still end or recover the session with current permissions. Notifications and Realtime share only technical identifiers and state with the owner when processing is allowed for the student and the session.

Each heartbeat from an enrolled computer updates `last_seen_at`. The `device_management.device_heartbeats` table records the first snapshot, state changes and reconnection after more than 90 seconds. Reordering keys in identical JSON does not add a snapshot. On a `classroom.device.updated` event containing the device ID, the client requests current data from DeviceManagement. The event excludes diagnostics, student names and device credentials.

While details are open, updates for other computers refresh the list on close. Editing or confirming an action defers the next read. After 90 seconds since last contact, the client rechecks availability with the server. With Realtime disconnected, the visible page falls back to a check every 30 seconds while online.

1. The candidates from the working area, conditions other than consent, restrictions on purpose, destruction of metadata/files, and confirmation by ID of the element are implemented in the code. Production purposes, policies, legal evidence, and file copies remain as conditions for release.
2. The schema and log are included in separately formed catalogs, DBML, coverage, and hash verification of migrations: [catalog](../database/README.en.md), [coverage](../education-database-coverage.en.md). The main slice Core/Runtime does not contain them.
3. Configure a permanent closed repository and its reservation with the DB. For replication, select a common repository or adapter `FileStore`, check the loading/downloading by different replicas, and restoration with SHA-256/size.
4. Test large lists, schedules, communications, files, and export limits. A large export uses the Core `exportToStream` stream path; Education contributor still limits its own section to 1000 entries and rejects any exceeding without partial result.

Personal data: [information providers](PRIVACY_MODULE_CONTRIBUTORS.en.md), [storage and destruction](RETENTION_ERASURE.en.md). Restoration: [reservation](../operations/BACKUP_RESTORE.en.md).

## Object storage

For `multipart/form-data` uploads of materials, avatars and homework, the HTTP request limit is 12 MiB including form fields and framing. `FileStore` enforces the separate file size limit while reading the upload.

The Education adapter uses the common S3 factory and connects direct transmission with the current user. Confirmed objects are stored separately from temporary uploads. A backup should include both PostgreSQL and object bytes. [S3 configuration and maintenance](../operations/STORAGE_02.en.md).
