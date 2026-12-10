# Platform in five minutes

[Русский](PROJECT_GUIDE.md) · English

After signing in, select Modules in the header. The catalog shows what is enabled, where to open it, and which tools are integrated into other modules.

| Where to go | What it does |
| --- | --- |
| [Workspace](http://127.0.0.1:5173/workspace) and [module catalog](http://127.0.0.1:5173/modules) | See the organization overview and open its tools. Use the magnifier in the header for quick search. |
| [Drive](http://127.0.0.1:5173/drive) and [Trash](http://127.0.0.1:5173/trash) | Browse files and folders, preview and share files, and restore items. |
| [Education](http://127.0.0.1:5173/education/contexts) | Select an organization and role. Teachers get schedules, groups, lessons, assignments, and gradebooks. Students get a diary and assignments. Parents get a family workspace. |
| [Chats](http://127.0.0.1:5173/chat), [Activities](http://127.0.0.1:5173/activities), and [Notifications](http://127.0.0.1:5173/notifications-center) | Conversations, tests, exercises, attempts, and notification history. The Education workspace uses the same tools. |
| [Core admin](http://127.0.0.1:5173/admin) | Manage people, accounts, organizations, memberships, permissions, and [module settings](http://127.0.0.1:5173/admin/modules). |
| [Plans](http://127.0.0.1:5173/), [comparison](http://127.0.0.1:5173/plans), [customer portal](http://127.0.0.1:5173/cabinet), and [operator console](http://127.0.0.1:5173/operator) | Subscriptions and billing. Commercial operator access is granted separately. |
| [Interface settings](http://127.0.0.1:5173/settings) | Language, theme, palette, sizing, and keyboard shortcuts. |

The links point to a local installation. Use the same paths on the domain of another deployment.

## Who can access what

- **Core** provides admin, Drive, Education, Chats, and Workspace. After signing in, switch between them in the same tab. Reloading resumes an active Core session. A separate tab, an expired session, or a revoked session may require signing in again.
- **Commercial** provides plans, subscriptions, and billing. A Commercial customer account cannot access Core, even with the same email address. Commercial operators sign in separately as well.
- **Organization and role** determine available data and actions. If you cannot see the Education workspace, check that Education is enabled and that your account has the right membership and role. A platform administrator role does not substitute for membership in every organization.

## What is in the project

| Part | Owner and purpose |
| --- | --- |
| [Frontend](../apps/frontend/README.en.md) | Shared Vue SPA, routes, and components for the entire product. |
| [Core](../apps/backend/README.en.md) | PHP/Yii, identity, organizations, RBAC, and shared modules. Optional Education lives here too and uses public module contracts. |
| [Commercial](../apps/control-plane/README.en.md) | Separate PHP/Symfony service for plans, customers, subscriptions, payments, and operator tools. Owns its PostgreSQL database. |
| [Windows Agent](../apps/agent/README.en.md) | Client for enrolled Windows devices. Not required to run the web app. |
| [Data and schemas](database/README.en.md) | Separate PostgreSQL databases for Core and Commercial, exact catalogs, DBML, and table reference. Redis supports ancillary operations, while S3 stores file contents. |

Next, [run it locally](../README.en.md#getting-started), [use the app](USER_GUIDE.en.md), or [find technical documentation](README.en.md). Use the [safe upgrade procedure](operations/SAFE_DATABASE_UPGRADE.en.md) for an existing database.
