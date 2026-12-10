# Education: server section and installation

[Русский](EDUCATION_BACKEND.md) · English

Education operates as a Yii module with its own PostgreSQL schema and Core accounts.

## Boundaries and owners

Core owns Account, Person, Organization, memberships, RBAC, and authentication. Education uses their public application interfaces. The domain of Core is independent of Education; the connection handles the dependency base. Commercial does not contain educational tables and does not provide Education accounts.

First working scenario — teacher. Each request requires an active Core account, valid permission, active membership in the selected organization, and explicit assignment of the teacher via Education. Membership and super-admin do not replace domain connection. Groups, students, classes, and materials are limited by the organization and owner; conversations are accessible only to participants. Recipients of the first version — are the assigned teachers of the same organization.

| Data | Owner and behavior |
| --- | --- |
| Learning profile | Education; own name, otherwise Core Person name; avatar is optional |
| Groups and students | Education; student is selected from the active list of people in Core organization |
| Classes and attendance | Education; participants are recorded upon creation, new enrollments are added to future classes |
| Classifications and class results | Education; one class report (topic, completed, comment) and a separate result for each student. Performance is not mixed with attendance, the scale is non-numerical and extended |
| Group journal and student card | Projections of saved classes, attendance and results. The journal is filtered on server based on period, student, program, image capture and result status. The table totals belong to the displayed page and use attendance facts rather than class results |
| Student accounts | Education refers to Core Account: activation via one-time invitation, feedback does not remove the learning history. Passwords and sessions remain in Core |
| Activities and attempts | Education; definitions, assignments, attempts and typed results. Attempt completion is imperceptible, `student_id` is never accepted as evidence of identity |
| Schedule and chronology | Projections of actual classes and events, sorted by time and ID |
| Requires attention | Classes of previous local day with retained absences; empty list hides the block |
| Messaging and notifications | Education; messages from two teachers, incoming messages, and an increasing read count |
| Materials and avatar | Education; database metadata, closed file adapter outside the web server root |
| Computers and sessions | DeviceManagement (`device_management`); devices with own keys, one-time registration codes, strictly ordered session transitions, one active session per device |
| Student documents | Storage (`storage`); versions, manifests, conflicts, and short-token tickets; binary data outside PostgreSQL |

The absence of organizations, classes, materials, and events has its empty state. Errors do not turn into a successful empty response. The working environment does not create demonstration data. Test accounts and Core lists are created only after checking the disposable environment.

## Application Services

`EducationService` — thin reading/write operations dispatcher and the overall envelope of the delegated scope. Subject responsibilities are divided: classes, attendance, log and materials are managed by `EducationLessonService`; groups, people, invitations and profile — `EducationRosterService`; student rooms, progress and results — `EducationStudentService`; assignments, attempts, canonical send and activity engine orchestration — `EducationActivityService`; file loading, delivery and deletion — `EducationFileService`; overall paginated projections — `EducationPage`. Access and ownership checks are reused via `EducationLessonService::lesson()/group()` and `EducationStudentService::assertStudent()`, and are not duplicated. Transactions, idempotency of attempts, `runEngineCall`, events and HTTP contracts remain in the operation-owners.

## HTTP and Interface

Family relationships, invitations and separate parent scope are described in [parent room architecture](EDUCATION_PARENT.en.md).

[OpenAPI Education Contract](../../contracts/openapi/education.yaml), [Homework](../../contracts/openapi/homework.yaml) and [parent room](../../contracts/openapi/education-parent.yaml) describe the active API areas. Organization is transferred to `X-Education-Organization`; the server rechecks access. All personal responses, including authentication errors, have `Cache-Control: no-store`. Collection page — up to 50 entries, schedule range — up to 31 local days. Day boundaries consider IANA time zone and DST transitions.

The interface includes `/today`, `/calendar`, `/people`, `/devices`, `/groups/:id`, `/groups/:id/journal`, `/groups/:id/activities`, `/students/:id`, `/lessons/:id`, `/lessons/:id/edit`, `/lessons/:id/results`, `/messages`, `/more`, creation forms, class details, attendance, materials, and notifications. Six quick actions lead to real scenarios. `/lessons/current` clearly indicates the absence of the current class. The student’s room `/student/*` combines a diary, activity with the Platform Typing trainer, progress, and documents; access — only through Core, activation — by a one-time invitation from the teacher. The week, selected date, and language are taken from the server context. The bottom navigation has five items, 72 pixels height plus a safe screen area. Inter is stored locally. The canonical light screen: [mobile template](../../apps/frontend/design/мобайл.svg), 393×852.

### <lifecycle rules>

`GET /api/workspace/dashboard?view=student` confirms the current student binding and returns the learning blocks for its current organization. The completed session journal includes accepted checks related to associated homework. The check record remains in Homework, while the journal shows its allowed projection. The parent receives the result through his verified child context.

Teacher interface requests `/api/education/today/header?includeUnread=0`. The counter operates on a common notification center, so a failure in this module does not block the loading of the header and learning sections. Session checks, organization, and learning roles are preserved on the path.

#### Attempt, result, and learning consequences

- Activity possesses designation, launch, draft, deadline, automatic and manual evaluation, publication, and review. Completion by deadline occurs on the server and only uses already saved responses. The old Education route normalizes input and triggers the same Activity command.
- Education synchronously applies educational consequences under the lock of the attempt in the same PostgreSQL transaction. Inapplicable consequences of skipping are explicitly ignored: no educational attachment, no class for the result, assignment closed, or result not yet published. The DZ attachment does not replace a separate homework submission. The grade appears in the completed class journal, and the reward requires a truly published result. An expired attempt does not award a reward. Attached notifications are registered in the existing notification center, and are not sent via external channels from the transaction.
- The marker `activity_journal_sync.delivery_key` stores the attempt ID and its revision only after mandatory changes. The DZ attachment is attached to the response number and does not use the attempt started before the assignment return. One proof of attempt achievement is updated from the current confirmed grade. Upon feedback, it stops affecting rewards. The old revision and grade of an earlier attempt do not replace the new result of a completed class. If the mandatory entry fails, a repeat submission starts the operation again, and a repeat after a lost successful response returns the existing state.
- In the client `PENDING_REVIEW` means receiving work without a published grade. States `EVALUATED`, `COMPLETED`, and `EXPIRED` do not promise a visible result until `resultsPublished=false`. Before publication, the student and parent do not receive points. The disclosure of answers in Activity additionally depends on the display policy in the exercise version.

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

Messages from teachers, students, and parents are served by the common Messenger. Education transmits the context of the organization or family. The rules for reading, delivery, and feedback access are described in [Architecture of Chat](CHAT_ARCHITECTURE.en.md).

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

`tests/Education` and `tests/Foundation` are executed separately via PHPUnit with `EDUCATION_ENABLED=1` on a protected one-time database. Access scope, current permissions, disabled module, DST, chronology, empty day, group and class lifecycle, intersections, archiving, real files, message pointer, export and correction, lesson outcomes and results, group journal, student card, and history preservation upon change of composition, accounts and student invitations, activities and idempotent termination trainer, device registration and sessions, documents and Storage conflicts. `scripts/e2e-education.mjs` performs real login Core, PostgreSQL, and files, forms, completed download, two users, Russian/English languages, light/dark theme, 393×852/1440 and axe. CI performs this after existing browser scenario Core.

Export, correction, storage candidates, grounds other than consent, purpose restrictions, and destruction are connected through Core interfaces. `education.workspace` represents the working area belonging to the entity. The destruction handler removes metadata and external bytes according to external keys; `education.privacy_receipts(item_id, result)` is written last, making the ID element repetition impermanent. Legal prohibitions and core blocking rules remain decisive.

Synthetic tests verify candidates, bases, constraints, destruction, and files. Production goals, policies, and evidence of bases are defined by the installation configuration; they are not extracted from tests. Public posting, multiple replicas, and production credentials are not confirmed by this change.

## Education operation

1. The candidates from the working area, conditions other than consent, restrictions on purpose, destruction of metadata/files, and confirmation by ID of the element are implemented in the code. Production purposes, policies, legal evidence, and file copies remain as conditions for release.
2. The schema and log are included in separately formed catalogs, DBML, coverage, and hash verification of migrations: [catalog](../database/README.en.md), [coverage](../education-database-coverage.en.md). The main slice Core/Runtime does not contain them.
3. Configure a permanent closed repository and its reservation with the DB. For replication, select a common repository or adapter `FileStore`, check the loading/downloading by different replicas, and restoration with SHA-256/size.
4. Test large lists, schedules, communications, files, and export limits. A large export uses the Core `exportToStream` stream path; Education contributor still limits its own section to 1000 entries and rejects any exceeding without partial result.

Personal data: [information providers](PRIVACY_MODULE_CONTRIBUTORS.en.md), [storage and destruction](RETENTION_ERASURE.en.md). Restoration: [reservation](../operations/BACKUP_RESTORE.en.md).

## Object storage

The Education adapter uses the common S3 factory and connects direct transmission with the current user. Confirmed objects are stored separately from temporary uploads. A backup should include both PostgreSQL and object bytes. [S3 configuration and maintenance](../operations/STORAGE_02.en.md).
