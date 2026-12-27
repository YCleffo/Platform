# Core admin console

[Русский](ADMIN_CONSOLE.md) · English

The shared Platform menu includes `/admin` when Core permissions allow it. Drive, chat, notifications and settings are available without administrator privileges. Personal sign-in stays bound to its issuing browser session. Standalone organization sign-in resumes an active Core session on reload in the same tab. Revoked or expired sessions require sign-in again.

## Local sign-in

For an empty installation, create the first Core superadmin from the repository root:

```powershell
docker compose exec backend php yii core:bootstrap-superadmin --email=admin@platform.local --given-name=Platform --family-name=Admin --locale=ru-RU --timezone=UTC
```

For managed installations, run `runtime:deployment:activate` before creating the administrator. Use `runtime:entitlements:sync` to refresh existing entitlements. Check that there is room under `limit.users` if the plan sets this limit. Standalone Core runs without Control Plane.

Enter a password of at least 12 characters at the hidden prompt. With Vite running, open the [local console](http://127.0.0.1:5173/admin/login). If an admin already exists, use that account. For passkeys, use the configured WebAuthn origin. The local default for passkeys is `http://localhost:5173`, not an IP address. [Authentication and MFA](../security/AUTHENTICATION_AND_MFA.en.md)

## Pages

| Section | What you can do |
| --- | --- |
| Overview | View Core counts and the status breakdown of all non-archived accounts. Switch between chart and table |
| Organizations, people, and accounts | Manage memberships, records, invitations, and service credentials |
| Roles and permissions | Update role permissions and assign or revoke roles |
| Modules and settings | Manage module lifecycle, system settings, and feature flags |
| Personal data and privacy registry | Handle data subject requests, restrictions, erasure, incidents, representation, and consent |
| Audit | Read the Core log as a superadmin |
| Financial compensation | Open `/operator` with a Commercial operator assignment. Core administrator privileges alone do not authorize compensation |

Core superadmins can see System health on the overview and at `/admin/superadmin`. It shows Core availability and readiness, storage status, response times, and Core disk usage. Refresh diagnostics runs the checks again. The timestamp under the results shows when the last check finished.

Tables use server pagination, search, and action menus. Changing page size starts at the first page. When you open Organizations, Core returns the saved page and account display preferences in one response. The saved settings follow the account across devices. Collapse the sidebar, drag its edge, or focus the separator and use the arrow keys to resize it. An expired or revoked session goes to `/admin/login?redirect=…`.

The sidebar links directly to Search and Interface settings. Chats and Notifications appear when the corresponding module is enabled and the account has permission to use it.

Edit forms load saved values and ask for confirmation on important actions. Dialogs display results, including one-time service credentials. Closing the dialog clears secrets. `npm run test:workbench-contracts` checks the UI against protected route requirements.

## Local proxy

Vite routes Core API requests to the `backend` service on the root `.env` value of `BACKEND_PORT`, which defaults to `8080`. Compose Watch synchronizes PHP changes from the checkout into the container. To connect to another Core service, set `VITE_CORE_PROXY_TARGET` in `apps/frontend/.env.local` and restart Vite.

The overview caches data within the session. Tables fetch fresh pages. A permission denial clears rows and totals, and late responses from the previous session are discarded.
