# Education foundation

[Русский](EDUCATION_FOUNDATION.md) · English

Education owns the organization-scoped learning catalog and teaching workflow. Core continues to own Person, Account, organization membership, authentication, RBAC and audit. `core.modules` describes installable Platform modules; `education.curriculum_modules` describes teaching content. Their IDs and lifecycles are independent.

## Learning model

An organization has a shared catalog of programs, ordered curriculum modules and ordered curriculum lessons. A group has an immutable creator plus explicitly assigned teachers and a roster of Education students referencing Core Person. Assigning a program records its complete catalog snapshot. A scheduled lesson may reference a lesson from that assigned snapshot. Attendance, completed sessions and corrected student results remain separate facts.

Group completion counts distinct curriculum lessons with a completed scheduled session. Student completion counts distinct curriculum lessons with a saved `mastered` result in a completed session. Repeating a session cannot inflate the count. Correcting a result changes the derived student progress. The API also exposes module and program states (`not_started`, `in_progress`, `completed`). No manually writable progress counter exists.

Catalog changes create a revision. Editing, reordering or archiving a catalog item leaves existing group and scheduled lesson snapshots intact. Reassigning a changed program ends the previous assignment and creates a new snapshot. Old results retain their original assignment. Archived catalog content cannot be newly assigned.

## Ownership and access

Existing `owner_account_id` fields and foreign keys are retained for compatibility. `group_teachers` adds collaboration without making every group visible to all organization members. Queries check the selected organization and the actual group assignment. For existing owner-keyed writes, the application resolves the record owner after checking the authenticated teacher's access. Audit events and result revisions retain the actual authenticated actor separately.

Only the group owner can assign teachers. A candidate must be an active member of the organization with an Education teacher assignment. Revoking the assignment removes group access. Assigning a colleague leaves ownership unchanged.

An existing student record can join or transfer to another group with the same owner. A different owner results in HTTP 409 with `group_owner_mismatch`. Enrollment keeps other memberships intact. A transfer changes both rosters in one transaction. Removing or transferring a student revokes access to the source group's chat. Roster changes affect attendance only for sessions with status `scheduled` that have yet to start. Sessions already underway, results and history remain intact.

A teacher with access to two groups in the same organization can link them for navigation even if they have different owners. A link leaves permissions, rosters, schedules and curricula unchanged.

`POST /students/new` checks `education.students.create`, active organization membership, teacher assignment and access to a mutable group. It calls Core `CreatePerson` and `OrganizationRepository.addMember`, then enrolls the new person within one transaction. It does not grant general Core administrator rights or create another identity system. Existing Core people can still be selected. Co-teachers use the same group-owned Education student records.

The student cabinet authenticates through Core. Its own curriculum progress derives `studentId` from `studentScope`; the request cannot supply another student's identity. The shared shell header accepts a verified student scope and returns only that person's metadata. Student sign-in opens the student cabinet. Teacher and student mobile navigation reuse Platform `AppBottomNav`.

## Migrations and API

`008_curriculum_foundation.sql` adds programs, modules, curriculum lessons, revisions, group teacher assignments, program snapshots and scheduled lesson bindings. Existing group owners are backfilled. It adds the bounded `education.students.create` permission to the teacher role.

`009_curriculum_integrity.sql` enforces organization/group/assignment/curriculum-lesson consistency at PostgreSQL trigger level. Existing unbound lessons remain valid. No existing migration is modified.

The [Education OpenAPI contract](../../contracts/openapi/education.yaml) documents the catalog, assignment, teacher, bounded person creation and progress endpoints, plus optional scheduled lesson bindings. All private HTTP responses retain `Cache-Control: no-store`.

Before starting the target release against an existing installation, follow the [safe upgrade procedure](../operations/SAFE_DATABASE_UPGRADE.en.md), apply migrations with the migration owner, and provision runtime roles for the new tables. Local fixtures initialize only their isolated PostgreSQL instance.

## Where to work

| Scenario | Screen |
| --- | --- |
| Group module planned/active/completed | Versioned group program snapshot and fact-derived module progress |
| Module lessons and lesson number | Ordered catalog lessons plus actual scheduled sessions |
| Group/date attendance selection | Group weekly attendance matrix and individual lesson roster |
| Module/group/student details | Program/module editor, group roster/teachers/program, student card/progress |
| Calendar | `AppCalendar` shows lessons and events by day, week, month, or agenda for teachers. The year view opens a selected month. Student and parent calendars use day, week, month, and agenda views |
| Homework/results and training | Existing activities/attempts and lesson reports/results, preserved independently of attendance |

[Isolated Education setup](../../scripts/dev/education/README.en.md) · [Windows devices](../../apps/agent/VM_DEPLOYMENT.en.md)
