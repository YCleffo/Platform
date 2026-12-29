# Organization access

[Русский](ORGANIZATION_ACCESS.md) · English

A person (`Person`) can belong to several organizations before they have a login (`Account`). Core resolves the person from the authenticated account. A membership records the relationship and its status (`active` or `left`). Student, teacher, guardian and administrator roles are assigned separately. Core owns the organization, and the Control Plane owns the customer's commercial account. There are no foreign keys between the two databases.

## Access checks

Reading members requires `core.organization_memberships.read`. Adding a member or ending a membership requires `core.organization_memberships.manage`. In both cases, `OrganizationContext` checks that the organization and the person are active. It then checks for an active membership. Only this last check is waived for `core.superadmin`. Supplying an `organizationId` alone never grants access.

Workspace, Chat, Activity and Notifications operations that call `assertModuleMember` require active membership even for administrators. Education also checks permissions and relationships to student, teacher and guardian records. The `/api/core/persons` list and contact routes are for platform-wide administration.

Passing either `limit` or `offset` to `GET /api/core/organizations/{id}/members` selects a paginated response. Without either parameter the client gets an array of up to 1000 entries, the total in `X-Total-Count` and a `Link` header if there are more results. See the [organization and account contract](../../contracts/openapi/core-organizations-accounts.yaml).

## Ending a membership and erasing data

The `leave` operation ends the relationship and keeps the record. The `core.organization_membership` export includes IDs, organization code, status and timestamps. When the applicable retention policy uses the `relationship_end` trigger, the retention period starts at `left_at`. Leaving an organization does not erase the data.

Deleting a person cannot cascade to membership records. The [shared erasure process](RETENTION_ERASURE.en.md) checks retention periods, dependencies and legal holds. The `core.organization_membership.delete` handler locks the record, rechecks that it belongs to the data subject and calls the relevant modules' identity guards before deletion.
