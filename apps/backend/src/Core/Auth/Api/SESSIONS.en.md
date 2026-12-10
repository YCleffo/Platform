# Core personal session API

[Русский](SESSIONS.md) · English

The routes are registered in `apps/backend/config/common/routes.php`:

- `GET /api/auth/sessions`
- `DELETE /api/auth/sessions/{id}`
- `POST /api/auth/sessions/revoke-others`

Each route requires a trusted `AuthenticatedIdentity` with the account and current session identifiers. The handler calls the existing self-service session use cases. Only the account owner can revoke a session. The UI is at `/admin/security/sessions`.

Do not take account or current session identifiers from query parameters or JSON to decide whose sessions are being managed.

[Authentication boundary](../../../../../../docs/architecture/AUTHENTICATION_AUTHORIZATION.en.md) · [Frontend security](../../../../../../docs/frontend/README.en.md) · [Release criteria](../../../../../../docs/operations/READINESS.en.md)
