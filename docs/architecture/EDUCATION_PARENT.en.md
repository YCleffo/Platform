# Parent account and family relationships

[Русский](EDUCATION_PARENT.md) · English

Parents sign in with their own Core account. Education stores no passwords and creates no sessions. The family portal requires `education.access` and `education.parent.use`. Chat, notifications, and other shared tools check their own permissions. The `education.parent` role alone grants no teacher privileges or authority to represent a child in Core Privacy.

## Confirmation and activation

Existing `education.student_guardians` are preserved. The `013_parent_family.sql` migration converts previous records into `pending`: the presence of a Core Person, contact, or old family record does not prove access rights.

Teacher with access to a specific student and `education.family.manage` adds an existing active organization participant, changes the relationship, issues or cancels an invitation, and cancels a connection. Confirmation requires a separate `education.family.confirm`; it belongs to an additional role `education.family_verifier` that does not provide access to students. A regular teacher does not receive this permission.

Connection states: `pending`, `confirmed`, `revoked`. Relationships: `mother`, `father`, `guardian`. Changes are recorded in immutable `family_history` and Core Audit. Re-issuing the invitation cancels the previous code. Only the SHA-256 code, the expiration time, the account used to generate it, and usage/revocation marks remain in the DB. The code is displayed to a authorized employee once and passed on to the representative outside the general logs.

Existing account holders sign in through Core before calling `POST /api/education/parent/activate`. The account’s Person must match the invited Person. The server verifies that the `education.parent` assignment is active and that the account has both `education.access` and `education.parent.use`. Activation never renews an expired assignment. If access is denied, the invitation remains unused.

For new accounts, `POST /api/education/parent/register` uses `CreateAccount` and Core’s activation and password services. An invitation cannot replace an existing account’s credentials. Registration is rate-limited by IP address and identifier. Staff verify the guardian’s authority separately from the invitation check.

## Access verification and data

For each `ParentScope`, the server checks the Core account and its person, current permissions, active membership of both parent and child in the same organization, a confirmed relationship, an activated `parent_accounts` record, and processing restrictions for both people. Reads repeat these checks even when the caller reuses a stored `ParentScope`. Revoking one relationship leaves access to other children and the parent’s own roles unchanged.

Parent routes are under `/api/education/parent/*`. Requests for a child use `X-Platform-Organization` as defined in the [Education API rules](EDUCATION_BACKEND.en.md). [OpenAPI](../../contracts/openapi/education-parent.yaml) also describes family management in the student profile. Knowing another person’s UUID does not grant access.

The learning projections show the child's name and groups, schedule, attendance, completed lessons and personal results, curriculum progress, homework assignments and statuses, reviewed work comments, published activity results, and achievements. Parents may download teacher-provided materials for homework they can access. Student answers, drafts, and attachments remain in the student and teacher workflows with their own access checks. Parents use the shared Messenger with family context for correspondence.

The `/parent/*` workspace uses the shared API client, Pinia, and Platform components. Learning sections reuse `PortalSectionView` and `AppCalendar` with a separate parent access scope. The child selection uses the organization and student ID. Revalidating the family context preserves the screen while the selected child remains accessible. A child, account, or context change clears previous data. Revalidation errors or denied access close previous data. Request cancellation and generation checks reject late responses. Users with multiple roles can switch context in the same Core session.

If one teacher works with two children, the shared Messenger lists two contacts with different `contextId` values. Selecting the same teacher and child reopens their conversation. Losing access to one child removes that conversation from chat, search, and notifications. The other child’s conversation remains accessible.

A conversation link opens `/parent/messages` with `organization`, `child`, `thread` and, for a specific message, `messageId`. Selecting another child removes `thread` and `messageId`. Cancelling navigation preserves the previous selection.

## Notifications and privacy

`ParentNotifications` sends events to `NotificationsService`. Viewing them requires the module to be enabled and `notifications.use`. The family portal calls `/api/notifications` with `X-Platform-Organization` and `X-Platform-Student`. For learning events, the server verifies access to the selected child and resource before delivery and when reading, counting unread items, or changing their status. [Notifications API](../../contracts/openapi/notifications.yaml)

First activation records the accepted invitation and the confirmed relationship as read history without sending email, Push or Realtime events. Before sending an invitation by email or Push to an existing parent, the server verifies that the exact invitation is still valid and unused. Schedule and homework event keys include the child so each child’s history contains the shared lesson or assignment once.

After a relationship is revoked, the portal may show only the revocation event for that relationship. The `notices` list contains the notification ID, event kind, creation time, and read time. Leaving the organization or a processing restriction hides the affected events.

`PersonalDataContributor` contains its own family records, activations, invitation metadata, and history; source codes and their hashes are not included in the export. The presence of a parent role does not convert the parent's export into a child's study record export. Family data is included in the existing workspace retention and uses the Core goal and duration configuration. Processing restrictions are checked by the server, no separate privacy framework exists.

`FamilyPrivacy` operates within authorized workspace deletion until related study records are removed. It removes its own invitations, activations, family history, and notifications. When parent data is deleted, the child's study records are not selected for deletion. The technical permission to delete the immutable family history is only valid during the processor execution.

Schema: [database catalog](../database/README.en.md).
