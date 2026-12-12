# Parent account and family relationships

[Русский](EDUCATION_PARENT.md) · English

The parent enters his or her human Core Education account. Education does not store passwords or create sessions. `education.parent` provides only `education.access` and `education.parent.use`. This role does not provide teacher, DeviceManagement, Storage, or representative authority for Core Privacy operations.

## Confirmation and activation

Existing `education.student_guardians` are preserved. The `013_parent_family.sql` migration converts previous records into `pending`: the presence of a Core Person, contact, or old family record does not prove access rights.

Teacher with access to a specific student and `education.family.manage` adds an existing active organization participant, changes the relationship, issues or cancels an invitation, and cancels a connection. Confirmation requires a separate `education.family.confirm`; it belongs to an additional role `education.family_verifier` that does not provide access to students. A regular teacher does not receive this permission.

Connection states: `pending`, `confirmed`, `revoked`. Relationships: `mother`, `father`, `guardian`. Changes are recorded in immutable `family_history` and Core Audit. Re-issuing the invitation cancels the previous code. Only the SHA-256 code, the expiration time, the account used to generate it, and usage/revocation marks remain in the DB. The code is displayed to a authorized employee once and passed on to the representative outside the general logs.

The existing account first goes through normal Core login, then `POST /api/education/parent/activate`. The Person of the account must exactly match the Person in the invitation. For a new account `POST /api/education/parent/register` uses `CreateAccount` and the existing activation and password mechanism of Core. The invitation does not allow replacing the details of the existing account. Registration is limited by IP and identifier. Confirmation of representation rights is performed by the employee separately from confirmation of ownership of the invitation.

## Access verification and data

`ParentScope` is separated from the student `Scope`. Each request verifies the activity of Core Account and Person, current permissions, organization activity and membership of both individuals, confirmed connection, activated `parent_accounts` and processing restrictions of Core. The scope saved in memory is re-verified by the read service. The cancellation of connection, roles, account or membership closes the next request.

Parent routes are in `/api/education/parent/*`; child requests are passed to `X-Education-Organization`. [OpenAPI](../../contracts/openapi/education-parent.yaml) also describes management of the family in the student card. Reading another person's UUID does not provide access.

The learning projections show the child's name and groups, schedule, attendance, completed lessons and personal results, curriculum progress, homework assignments and statuses, reviewed work comments, published activity results, and achievements. Parents may download teacher-provided materials for homework they can access. Student answers, drafts, and attachments remain in the student and teacher workflows with their own access checks. Parents use the shared Messenger with family context for correspondence.

The `/parent/*` workspace uses the shared API client, Pinia, and Platform components. Learning sections reuse `PortalSectionView` and `AppCalendar` with a separate parent access scope. The child selection uses the organization and student ID. Revalidating the family context preserves the screen while the selected child remains accessible. A child, account, or context change clears previous data. Revalidation errors or denied access close previous data. Request cancellation and generation checks reject late responses. Users with multiple roles can switch context in the same Core session.

## Notifications and privacy

`ParentNotifications` transmits educational and family events to `NotificationsService`. The `parent_student_id` flag identifies the family audience. The cabinet opens `/api/notifications` with the title `X-Platform-Student`. The API checks the active connection and data processing limitations for the selected child. In the cabinet context, after a feedback, a anonymized fact of connection change may remain. One-time invitation codes remain in the activation process. [Notifications API](../../contracts/openapi/notifications.yaml)

`PersonalDataContributor` contains its own family records, activations, invitation metadata, and history; source codes and their hashes are not included in the export. The presence of a parent role does not convert the parent's export into a child's study record export. Family data is included in the existing workspace retention and uses the Core goal and duration configuration. Processing restrictions are checked by the server, no separate privacy framework exists.

`FamilyPrivacy` operates within authorized workspace deletion until related study records are removed. It removes its own invitations, activations, family history, and notifications. When parent data is deleted, the child's study records are not selected for deletion. The technical permission to delete the immutable family history is only valid during the processor execution.

Schema: [database catalog](../database/README.en.md).
