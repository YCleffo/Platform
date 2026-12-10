# Basics of organization access

[Русский](ORGANIZATION_ACCESS.md) · English

`Person != Account`: a person can belong to multiple organizations without an account. An authenticated account is associated with its Person for membership checks in organizations. `Organization != Commercial Account`: the last one belongs to Control Plane, without cross-base external keys and source of truth duplication. Association during setup preparation — outside this phase.

`Membership != доменная роль`: membership only fixes active or completed relationships between people. It does not assign roles such as student, teacher, parent, or administrator. `RBAC != область организации`: organization operations require both appropriate permission and active membership in an active organization. `core.superadmin` preserves platform access; any `organizationId` from the API never gives authority.

Existing `/api/core/persons` and contact routes — platform administration. Education APIs must implement their own organization and domain relationship checks before issuing records for students, teachers, or parents; they must not reuse the global Person list as a domain endpoint.

Exporting membership uses the existing contract of the data provider. Explicit deletion uses a own processor with ownership verification; the database limits the removal of Person and does not affect membership. The existing data processing process checks legal prohibitions on destruction and the need for storage before calling the processor. Fixes to the connection status are made through the endpoint of the membership lifecycle; no automatic storage policies or background cleanup are implemented.
