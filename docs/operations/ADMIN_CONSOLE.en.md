# Core admin console

[Русский](ADMIN_CONSOLE.md) · English

The console opens at `/admin` and shares the Core session with Drive and Education. A Commercial session does not replace it. Reloading the same tab resumes a valid session. Sign in again in an independent tab or after session expiry or revocation.

## Local sign-in

For an empty installation, create the first Core superadmin from the repository root:

```powershell
docker compose exec backend php yii core:bootstrap-superadmin --email=admin@platform.local --given-name=Platform --family-name=Admin --locale=ru-RU --timezone=UTC
```

Enter a password of at least 12 characters at the hidden prompt. With Vite running, open the [local console](http://127.0.0.1:5173/admin/login). If an admin already exists, use that account. For passkeys, use the configured WebAuthn origin. The local default for passkeys is `http://localhost:5173`, not an IP address. [Authentication and MFA](../security/AUTHENTICATION_AND_MFA.en.md)

## Pages

| Section | What you can do |
| --- | --- |
| Overview | View Core counts and account statuses |
| Organizations, people, and accounts | Manage memberships, records, invitations, and service credentials |
| Roles and permissions | Update role permissions and assign or revoke roles |
| Modules and settings | Manage module lifecycle, system settings, and feature flags |
| Personal data and privacy registry | Handle data subject requests, restrictions, erasure, incidents, representation, and consent |
| Audit | Read the Core log as a superadmin |
| Financial compensation | Go to `/operator` and sign in with a separate Commercial operator account |

Tables use server pagination, search, and action menus. Changing page size starts at the first page. Collapse the sidebar, drag its edge, or focus the separator and use the arrow keys to resize it. An expired or revoked session goes to `/admin/login?redirect=…`.

Edit forms load saved values and ask for confirmation on important actions. Dialogs display results, including one-time service credentials. Closing the dialog clears secrets. `npm run test:workbench-contracts` checks the UI against protected route requirements.

## Local performance

Vite proxies Core API requests to `backend-fast` on port 8082 by default. This image has no debugging Xdebug and uses the same PostgreSQL and Redis. To pick up PHP changes and debug, put the standard `backend` service URL into `apps/frontend/.env.local`. If you use the fast container, rebuild it after PHP changes:

```powershell
docker compose up -d --build --no-deps backend-fast
```

The overview caches data within the session. Tables fetch fresh pages. A permission denial clears rows and totals, and late responses from the previous session are discarded.
