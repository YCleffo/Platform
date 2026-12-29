# Parent account and family relationships

[Русский](EDUCATION_PARENT.md) · English

Parents sign in with their own Core account. Education stores no passwords and creates no sessions. The family portal requires `education.access` and `education.parent.use`. Chat, notifications, and other shared tools check their own permissions. The `education.parent` role alone grants no teacher privileges or authority to represent a child in Core Privacy.

## Confirmation and activation

Existing `education.student_guardians` are preserved. The `013_parent_family.sql` migration converts previous records into `pending`: the presence of a Core Person, contact, or old family record does not prove access rights.

Teachers need access to the student and `education.people.manage` to work with a family relationship. With `education.family.manage` they can add an active organization member, change the relationship type, issue or revoke an invitation and revoke the relationship. Confirmation requires `education.family.confirm`, granted by the additional `education.family_verifier` role. That role alone grants no access to students.

Each relationship has a state (`pending`, `confirmed`, `revoked`) and a type (`mother`, `father`, `guardian`). Changes appear in `family_history` and Core audit. Only a confirmed relationship allows an invitation. A one-time code is valid for 72 hours. Reissuing the invitation revokes the previous unused code. An authorized staff member sees the code once and passes it to the guardian outside shared logs.

The `education.parent_invites` row stores the SHA-256 digest of the code. It links the organization, student and guardian to the issuing account, issue and expiry times, any revocation or use timestamps and the account that accepted the invitation.

Existing account holders sign in through Core and call `POST /api/education/parent/activate`. The account's Person must match the invited Person. Activation assigns the `education.parent` role and verifies that it is active and the account has both `education.access` and `education.parent.use`. It never renews an expired assignment. If access is denied, the invitation remains unused.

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

`PersonalDataContributor` exports the subject’s family relationships, activations, invitation metadata and history. It excludes invitation codes and their hashes. A parent’s personal export does not include their child’s learning records. Family data follows workspace retention rules and uses the processing purposes and retention periods configured in Core. The server enforces processing restrictions.

During authorized workspace erasure, `FamilyPrivacy` removes the subject’s invitations, activations, family history and notifications before the caller removes the relevant learning records. Erasing a parent’s data leaves the child’s learning records intact. The handler enables deletion of otherwise immutable family history only while deleting those rows and restores the previous setting afterwards.

Schema: [database catalog](../database/README.en.md).
