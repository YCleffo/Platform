# Platform frontend

[Русский](README.md) · English

The Vue 3, TypeScript and Vite application uses separate Core and Commercial APIs under their [contracts](../../contracts/openapi/). `usePlatformSession` coordinates sign-in, recovery and logout. On personal sign-in, the browser checks the current user through `GET /api/control/me` and opens the workspace without requesting a second password. A new tab gets a Core session linked to the same user. A transient failure allows recovery at the original address. Organization sign-in through Core works without Commercial.

The parent console Education is located at `/parent/*`, activation is `/parent/activate`, selecting multiple allowed roles is `/education/contexts`. It uses its own parent workspace, clears data when changing a child or Core session, and does not provide actions on behalf of student. The existing Core Account can log in to activate before receiving Education role. Contract and data policy: [Parent workspace](../architecture/EDUCATION_PARENT.en.md).

Student and parent portals share `EducationPortalLayout` and `portal/PortalSectionView.vue` for home, diary, schedule and progress. The last three sections offer list and calendar views. Each portal uses its own authorized API for the selected child and organization. Dates follow the account time zone. The calendar shows attendance, published comments, homework deadlines, training results and earned achievements. When homework spans multiple pages, the controls below the calendar switch between homework pages or open the full list.

After login, the context loading is handled by the target screen. “Today” does not wait for auxiliary workspace widgets to show the schedule. The calendar opens the current week in the account’s time zone without parameters. In the center, you can select one date or range of dates up to three calendar months. The range is displayed as a list, annual mode helps to switch to the desired month. The link saves the clearly selected date, end of the range and mode.

## Application boundaries

| Layer | Responsibility |
| --- | --- |
| `app` | Router, templates, theme, layout and build |
| `core` | Platform sign-in coordination, user context, service sessions and HTTP clients |
| `modules/commercial` | Login, initial setup, catalog, account, security, invitations, calculations, usage, analytics, auditing |
| `modules/admin` | Core management, shared profile, organization sign-in, recovery and callbacks |
| `modules/commercial/operator` | Catalog, personal data and finance tools for authorized operators |
| `modules/education` | Optional teacher, student, and parent workspaces on Core, scoped to the current role and organization |
| `modules/settings` | Layout, overall configuration template, component examples |
| `shared` | HTTP transport and checks, interface, localization, formatting, validation, local resources |

`shared/ui` owns presentation and uses only shared interfaces and external dependencies. `shared/api/core` is the infrastructure boundary in `shared` where the Core API adapters can use the Core session and client identifier. Feature modules use public contracts from `core` and `shared`. Static imports between `core` and feature modules follow that direction. Core Account, Control User, and Commercial Account are distinct entities.

## Interface layout

Open **Interface settings → Bottom navigation** to change the order of links on a phone. `AppWorkspaceShell` passes available pages to `app/layouts/bottomNavigation.ts`. The `AppBottomNav` bar and swipe gestures share the same order. The full menu and desktop navigation keep their existing links. For each account and workspace the browser stores only item names. The current menu supplies destinations, selected child parameters, icons and labels. Changes in another tab update the bar without remounting the open page. When the user has no pinned pages, the current section can suggest shortcuts. The shell checks them against the available menu entries. Pinned pages take precedence across modules.

In `AppWorkspaceShell`, scrolling is limited to the `[data-app-scroll]` content area. If the route has a separate scrollable panel `[data-app-scroll-panel]`, the position is saved and restored for that panel. The header is outside the scroll, and the bottom navigation is mounted in `body`. When navigating back or forward, the router smoothly restores the saved position after page transition. With animations disabled, the position is restored immediately. General dialogues block and restore content scrolling.

On mobile, the shell adds scrolling space when content reaches behind the floating bottom navigation. Form actions can scroll above the navigation even when the page fits in the original scroll area.

On desktop, the divider under the `AppWorkspaceShell` sidebar heading lines up with the bottom of the header. The toggle to the left of the brand and the section icons stay in place when switching modes. Labels fade out in accordance with motion preferences. The collapsed sidebar is as wide as the header is tall. Its scrollbar is hidden, but scrolling and keyboard access to every link are preserved.

When a sidebar or settings link is truncated, hovering or focusing it with the keyboard shows its full label. Every icon in the collapsed sidebar has a tooltip. Escape dismisses the tooltip and keeps the link focused. Set the full name in `aria-label`, add `v-tooltip.right.overflow="true"`, and mark the nested label with `data-tooltip-label` if it has less space than the link.

On desktop, scroll thumbs fade in on hover or keyboard focus and fade out on exit. The fade respects motion preferences. Touch and high-contrast modes show the thumb without hover. In settings, tables and navigation menus, `AppScrollArea` places the shared `AppScrollRail` beside a native scroll viewport. Wheel, drag and keyboard input control the same viewport.

`AppDataTable` limits its height with `--table-max-block-size` and keeps its header in view by default. On a page with `contained-body`, pass `route-panel` to the table to fill the available height. When content overflows, the vertical rail appears in the gutter outside the frame and the horizontal rail below it. Both control one viewport, including tables with `min-width`. The mobile accordion uses the same vertical rail. Tables embedded in document previews expand to their content height so the whole document scrolls together.

On the Core dashboard, metric cards fill each row according to the available width and the current role's access. Short captions leave route names unchanged, and the full names are available in tooltips and in the chart. Bars within each chart share the same track edges. Hovering highlights the whole row and shows only the percentage beside the pointer, without intercepting pointer events. Platform records use the largest count as the denominator, and account statuses use the displayed accounts. Tooltips are also available on keyboard focus and on tap.

The Core organization directory uses a [paginated API](../../contracts/openapi/core-organizations-accounts.yaml). Only the rows scroll inside the rounded table frame, so the toolbar and column headings stay in place. The scroll thumb sits beside the frame. The arrows flank the current and total page numbers. Selecting those numbers opens the page jump. When the user changes pages, only the rows slide in from the direction of the selected page. With reduced motion, the rows update immediately. Next to the directory title, the shell displays the total accessible records from the last unfiltered response without making another request. The field instantly filters loaded rows by name and code. Select “Search all organizations” or press Enter to search the accessible organization directory on the server. The default request is 25 records. Changing the server query, sort, or page size returns to the first page.

The root `AppLayout` retains a single `AppWorkspaceShell` across the customer account, Drive, chats, notifications, settings, Education and Core administration. `AppWorkspaceSection` contributes contextual actions and navigation. The header, profile and sidebar state persist. `canOpenWorkspacePage` controls links, cards and commands based on permissions, enabled modules and membership. The server authorizes access to data.

The workspace dashboard, Drive, search and trash load available organizations from `GET /api/workspace/context` separately from chat. These pages, the module directory and the shell share one request per session. Without an active membership, pages skip requests that require an organization.

When the operations center has more than five entries, the **Recent operations** card lets you show 5, 10 or 20. The dashboard reuses the loaded list. `GET` and `PUT /api/workspace/preferences` read and save `dashboard.recentOperations.limit` for the current account within the selected organization. Switching accounts or organizations clears the previous selection before loading the new one.

Display preferences follow the signed-in account across devices. Core saves sidebar state and the sort, page size, and position of administrative lists. Drive and Trash save list preferences within the active organization. Education saves homework sort and position and the journal view. The Commercial operator workspace saves sidebar state and list pagination through `/api/control/me/interface-preferences`.

Ctrl+A or ⌘A in a table with bulk actions opens selection mode and selects the eligible rows on the current page. Press it again to clear the selection, or press Escape to leave selection mode. Header history arrows appear when a corresponding Platform history entry exists. On phones, the bottom navigation slides away in chat and the activity editor and runner. Standard hover tooltips appear after 100 ms and fade out with their text. Transitions respect motion settings.

In the operations center, choose **Save to history** on a completed upload for the current organization. This saves a single entry for the entire batch. File names stay out of the history record. If the connection drops, retrying with the same batch ID returns the existing entry.

Drive uses `AppTableToolbar` and standard-size controls for search, file type and sorting. On desktop the sort control fits its selected value and search uses the remaining space. When space is tight, the sort control shows the column name and a direction arrow. The menu and accessible name retain the full label. On mobile search moves to the header and the file type filter appears under more actions. List and grid buttons expose their selection with `aria-pressed`.

The list uses `AppDataTable`. Open a file by its name. Both the list and the grid use `AppFilePreview` and a shared actions menu for downloads, details, moves and trash. Selection mode supports Shift ranges on the current table page. The toolbar and sortable headers share one sort order. `GET /api/media` searches by name across the owner's folders and applies filters and sorting before pagination. The summary covers all files owned in the active organization.

Uploads require an active organization membership. Drive shows a single success message for the batch and uses the selected files for local thumbnails during processing. After a reload, it uses the available Media variants. For an image without a preview variant the shared viewer opens the original subject to its size limit.

Summary, modules, search, trash, and notifications use the common sidebar and mobile menu. Available destinations are filtered by the shared permission-aware list. Tabs navigate within the current page. The header button opens page search or global search for Core users. The Spotlight shortcut opens commands and navigation.

Persistent student or parent context occupies the shell's `page-context` slot before the current page and stays in place during navigation. Embedded forms and collections use the shared `AppPage` without a separate page-width constraint.

The workspace summary and Spotlight use `useWorkspaceAction` to confirm and run server commands. Confirmation retains the original request parameters and resets when the organization or session changes.

The overview shows blocks with data. Customize overview changes their visibility and order and saves the layout to the account. Reorder blocks by dragging or using the sorting keyboard shortcuts.

Trash displays the category and permanent deletion date separately. The row menu offers restore and permanent deletion. Visible rows request a thumbnail through `GET /api/workspace/trash/{id}/thumbnail` when the list confirms a generated thumbnail for the owner. Other files show a file-type icon.

`/settings/developer` opens Core Accounts. The account actions manage service keys for service and system accounts according to the operator's Core permissions.

Switching organizations closes dialogs for files from the previous organization. After a partial failure while moving or deleting files, Drive reflects the completed actions and retries the remaining files.

Background `AppHeader` spans the entire window width. Only its content and workspace `AppWorkspaceShell` are limited by a common limit of 2560 CSS px with adaptive side margins. Forms, reading pages, and narrow scenarios still use the appropriate size `AppPage` within the working container.

Education sign-in, invitation activation, and workspace selection use the same header through `AuthLayout`. This layout already provides `main` and the `AppAuthFrame` card. Only `AppWorkspaceShell` mounts the animated `AppBottomNav`.

On desktop, workspaces with a sidebar use `--space-12` for the content gutters. The shell without a sidebar retains a `--space-24` bottom margin. The height of a separate scrollable panel accounts for the vertical gutters.

`AppPageHeader` registers the active page’s single `h1`. `AppWorkspaceShell` shows its text in the header and uses it for the browser tab. When the texts match, the in-page heading stays available to screen readers and is visually hidden. Use `keep-title-in-page` for greetings and conversation titles. The header and browser tab then retain the section name. A nested page’s own heading takes precedence until the user leaves that page.

`app-scroll-surface` for panels and tables, `app-scroll-surface--compact` for nested lists and small controls. Use `AppButton` at the start or end of a surface to pass `scroll-edge="start"` or `scroll-edge="end"` so that the button radius matches the scroll border without additional padding. The right settings panel does not add background, outline, or padding. Cards in it have no shadow. The "Card Outline" setting is disabled by default and only changes the color of the reserved `AppCard` border. It does not affect size, field borders, buttons or separators. A separate `AppScrollRail` area exists outside the rounded viewport, extends from the top and bottom edges of the viewport at a card size, and controls the same scroll position. Keyboard scroll focus is indicated by a wider scroll bar without the outline of the area or panel. The full-screen scroll frame remains unrounded.

The `AppScrollRail` thumb follows wheel scrolling smoothly. Its position updates immediately during a drag or when animations are disabled.

For quantities and numerical parameters, use `AppInput` with `type="number"` and `stepper`. Buttons retain their native field, `min` and `max` constraints, and `step` step. For an arbitrary number, leave `step="any"` without buttons. Numerical fields and `AppRange` use the same `AppStepButton` button. The position of the handle and tooltip for `AppRange` follows the native value without transition. Only their size and tooltip appearance are animated.

Page or view coordinates the scenario and owns the screen state. Loading, mutations, and Realtime synchronization are encapsulated in composables (`use*`) with explicit inputs, outputs, and cleanup. Presentation components receive typed props and report actions via emits, without making HTTP requests or reading global stores. Stores only store shared domain state; local state for lists, filters, and dialogues remains within the component or local composable.

Large subsystems follow this rule: Messenger collects `ChatConversationList`, `ChatRoomHeader`, `ChatComposer`, `ChatMessageItem` and dialogues over `useChatSession`/`useChatTimeline`/`useChatComposer`/`useChatOutbound`/`useChatAttachments`; the Assessment constructor uses a typed registry of question editors, and passing and previewing are the same `ActivityRunnerStage`/`AssessmentRunnerPlugin`; Cloud Drive shares state and operations between the table and grid, and Drive, student documents, and attachments use `AppFileIdentity` (name, thumbnail and accessible preview) and the shared file viewer; folder navigation uses `AppBreadcrumbs`; Billing, Devices, Notifications, Developer Settings, and AdminLayout are divided into cards/panels and local composables. New components reuse `shared/ui`, do not duplicate buttons, fields, dialogues, menus, and states.

Activity owns the assessment constructor, question editors, question bank, question types, and their Russian and English copy. Education pages reuse these components and provide the organization context and actions allowed for the current role. Activity Studio can use the constructor with Education disabled.

Open `/activities` for quizzes, CPS, typing and Mafia. Teachers and students with `activity.use` can open the same catalog from All activities in the Education menu. Administrators manage the selected organization at `/activities/modules`. Quizzes and assessments share `AssessmentConstructor`. Quiz teams share one screen. In online Mafia the host opens a room at `/activities/mafia` and players join from their devices. See [rules and permissions](../architecture/ACTIVITY_ENGINE_V3.en.md).

`StudentActivityView` opens typing and logic exercises through `ActivityRunnerView`. For free practice the client calls `POST /api/activity/plugins/{id}/bootstrap` with the plugin code. Typing uses `platform-typing`. The separate server route `/api/activity/typing/bootstrap` delegates to the same handler. Assignments and homework supply their own activity ID.

Students can filter their training history on the progress page to show typing results only. In this mode `GET /api/education/student/typing?offset=…` returns a page of results for the current organization and the all-time personal best. Changing the mode returns to the first page. Parents see the family portal data allowed by their access grants.

`AppWorkspaceShell` displays the `header-meta` slot in the desktop header and in the mobile menu on narrow screens. Education uses this slot to display and switch the current organization. The `summary` slot of `AppPageHeader` and `AppCollectionPage` shows a compact summary beside the title on a wide screen and with the page controls on a phone. Drive supplies the file count and size. Notifications supplies the unread count.

## Canonical page templates

The standard page is composed of common templates; the markup for the header, container, states, and pagination is not copied into the View.

| Template | Responsibility |
| --- | --- |
| `shared/ui/pages/AppPage.vue` | Width (`standard`, `wide`, `narrow`, `full`), vertical rhythm, stable header and navigation slots, overall order loading/error/empty/content |
| `shared/ui/pages/AppPageHeader.vue` | Single `h1` route, one return method, short status and context, main action and secondary menu |
| `shared/ui/pages/AppPageSection.vue` | Card section with header, description, actions, and footer |
| `shared/ui/pages/AppCollectionPage.vue` | Header, toolbar, states, content, and `AppPagination` for typical collections |
| `shared/ui/pages/AppEntityPage.vue` | Entity heading, tabs, metadata, main area, and side column. Return via `backTo` or the `back` event for a locally opened record. Embedded details use `headingLevel` 2 or 3 and fill the available width |
| `shared/ui/overlays/AppRecordDetailsDialog.vue` | Common record viewing dialog. Displays structured data by default and supports module-specific field presentation and notices |
| `shared/ui/pages/AppFormPage.vue` | Form with a header on a separate route or without a header inside the entity page, same actions and sending blocking when saving or uncertain result |
| `shared/ui/surfaces/AppForm.vue` / `AppFormActions.vue` | Native form, shared actions, duplicate submission protection, and error, success, or uncertain outcome feedback |
| `shared/ui/overlays/AppFormDialog.vue` | Modal form with shared sticky actions, native form association and dismissal protection |
| `shared/ui/settings/AppSettingsPage.vue` | Header of settings, navigation, saving, loading/error and tab area |
| `shared/ui/settings/AppSettingsSection.vue` | Settings section with header, actions, description, and shared loading, error, and empty states |
| `shared/ui/settings/AppSettingsRow.vue` | Parameter line: label, description, control, status, help, error, unavailable and saving |
| `shared/ui/settings/AppSessionList.vue` | Session list with current-session status, metadata, and revocation. The caller supplies permitted actions and handles requests |
| `shared/ui/settings/AppAuthenticatorSetup.vue` | Authenticator app enrollment with a QR code, manual key, and verification code |
| `shared/ui/settings/AppMfaSettingsSection.vue`, `AppMfaCodeForm.vue` | Shared MFA status and code confirmation form for enrollment, regeneration, and disabling |
| `shared/ui/settings/AppPasswordChangeForm.vue` | Sequential password change with new-password confirmation and the current password when required |
| `shared/ui/settings/AppIdentityConfirmationForm.vue` | Identity confirmation in the shared dialog and operator workspace |
| `shared/ui/settings/AppSessionSettingsSection.vue` | Shared session section with refresh and revocation through `AppSessionList` |
| `shared/ui/settings/AppProfileAvatarField.vue` | Profile avatar, file selection, and avatar removal action |
| `shared/ui/data/AppDataTable.vue` | Shared table markup and frame, typed columns, sorting, selection, formatting, and slots. Use the `structure` slot for complex tables. Mobile layouts include a list and an accordion |
| `shared/ui/data/AppTableToolbar.vue` | Table toolbar for search, top pagination, and actions |
| `shared/ui/overlays/AppNameDialog.vue` | Single-field dialog to rename an item, change a path, or create a folder, with a saving state |
| `shared/ui/fields/AppSearchOption.vue` | Global search, command palette, and message search result with match highlighting |
| `shared/ui/surfaces/AppStructuredData.vue` | Shared view of nested objects and lists for configuration and Workbench. The caller supplies labels and value formatting |
| `shared/ui/navigation/AppToolbar.vue` | General panel of filters, search, actions and summaries |

Order of page creation:

1. Determine the type: settings, collection, entity, form, standard page, authentication or specialized working space.
2. Choose a canonical template and submit header, data, permissions, handlers and specialized slots.
3. Format repeated sections using `AppPageSection`/`AppSettingsSection`, parameter lines using `AppSettingsRow`, tables using `AppDataTable`.
4. Implement tabs through `AppTabs`. They remain on the same line and scroll within the component if they do not fit. `scrollable` preserves the natural width of tabs for long optional navigation.
5. Pass table pagination to `AppDataTable`. Use the `search` slot for the primary field, `filters` for extra filters, and `toolbar-actions` for table actions. When the page owns the results state, mount the same `AppTableToolbar` in the page's `toolbar` slot. Desktop keeps search, pagination, and actions above the rows. On mobile, a field with `header-search="local"` opens in the header, and sorting has a compact button. “More table controls” expands filters, actions, selection, and pagination. Action buttons fill the available width. `paginationState` hides page navigation for a single page. The size selector stays available if choosing a smaller size can split the results. When both controls are hidden, search expands into the free space. The panel stays expanded when changing pages. Lists use pagination through `AppCollectionPage` and `AppPagination`. The arrow buttons and page jump share an `update:offset` or `update:page` handler. If the API returns the next offset, pass it as `nextOffset` and use `null` on the last page. Cursor mode emits `next` to append new results.

Card collections use the shared `app-card-grid` class with `AppCard` or domain-specific data cards. The `app-card-grid--single` and `app-card-grid--wide` modifiers provide a single column and wide cards. `AppCard` accepts `heading`, `headingAs` and the `heading`, `leading`, `subtitle`, `status`, `header-actions`, `meta` and `actions` slots for a shared card structure. Embedded collections use `headingLevel=2`. Compact previews pass `showHeader=false`, `compact`, and `compactStates`. Additional footer content uses the `footer` slot. When the table owns pagination, the page disables its own pager with `showPagination=false`.
6. Local styles should be left for unique content only. Do not override general components through `:deep()` or `!important`.
7. Pages do not contain their own `<h1>`, page width container, local tables, and local loading/error/null states.

In user settings (`/settings/*`), administrator security (`/admin/security/*`), and Core profile (`/admin/profile/*`), the instance `AppSettingsPage` belongs to the parent route. The child `RouterView` changes the tab content, but preserves the header and navigation. Do not set a key named after the child route or `fullPath` to the parent instance. Pass values and parameter handlers to the `AppSettingsRow` slots. Use the `describedBy` slot provided by the slot to attach text to the control for tooltips and errors. The specialized editor may remain as a separate block within `AppSettingsSection`.

Sections that load their own data pass states to `AppSettingsSection`. The `feedback` slot stays available during ordinary loading and recoverable errors, while `description` belongs to the header. Nested groups and card collections can use a section with `surface=false`. Settings fields use the `app-settings-fields` grid. Domain owners retain APIs, authorization, identity confirmation requirements, uncertain-result handling, and secret lifecycles. Shared forms receive these conditions and emit events without mutating domain data.

`AppCollectionPage`, `AppEntityPage`, `AppFormPage` and `AppSettingsPage` transmit common states to `AppPage`. `AppContentState` handles state order in `AppPage` and in sections that load their own data. `AppErrorState` uses `status` for offline and not found, and `alert` for access refusal and action or loading errors. The repeat button for recoverable errors is displayed by `AppErrorState` itself when `retry` is passed. Access refusal and not found have priority over loading. `AppPage` hides the content, navigation, action panel, footer, and dialogs. The title remains unchanged for general back navigation, while specialized titles use the `blocked` slot parameter to remove resource data and actions. Modal windows of the collection, including the creation of the first record, should be placed in `overlays` to prevent empty from unmounting them.

`AppTabs` separates two modes. If `to` is specified for all elements, the component displays navigation with links and `aria-current="page"`. Local tabs use `tablist`, `aria-selected`, roving tabindex, and arrow keys, Home, and End keys. If a tab switches the panel content, use `panel`. The component connects the tab to `tabpanel` and displays only the selected content. Tabs and segmented `AppRadioGroup` use the same track and movable indicator format. The form value selection remains in the radio group.

The title indicates where the user is located. The active tab refers to the current section, and the brief context clarifies the object of action. Do not repeat the entity name in the title, subtitle, and tab. Choose between options: breadcrumbs or back button. At one stage, there should be no more than one main action. Alternatives should have secondary, optional commands—ghost or menu, destructive commands—clear labels and confirmation. Controls of the same size use the same height, spacing, and focus values. A link opens a path, a button performs an action.

`mobile-layout="list"` configuration in `AppDataTable` reorganizes the same rows by container width. The identity column can be marked with `mobile: 'primary'`. The other fields retain their labels, while actions, sorting, and selection remain accessible. `showMobileLabel: false` only removes the duplicate label when it is already provided by the context and the control retains a usable name. Hide the column only if its data is not needed at this stage or is available in details. Do not duplicate the form, request, or state for mobile version. If the comparison is truly two-dimensional, use the `structure` slot of `AppDataTable` with a sticky header and first column on desktop, and in narrow mode provide a scenario with one axis. Do not display scroll hints.

Use `mobile-layout="accordion"` when it is more convenient on a phone to view one entry at a time. The title of the entry serves as the value of the main column. In details, the values are under the labels, and actions are placed in a separate block. Sorting is available through a common drop-down list, and application filters are passed via slot `filters`.

Architectural checks `scripts/architecture-page-templates.test.mjs` examine imports and Vue templates, require a canonical template at the rendered page root, including routes from `interfaceRoutes`, and protect ownership of navigation, tables, pagination, states, and styles. The checks resolve import aliases and pages that delegate to another component. Negative examples cover a standalone heading without a page template and a local wrapper around a shared component. The overall command is `node --test scripts/*.test.mjs`.

In Yii module Education, 145 HTTP requests are registered. Of these, 101 relate to main Education routes, educational activities, programs, and file transfers, 24 to homework and their integrations, 20 to parent account and family relationship management. By default `VITE_EDUCATION_ENABLED=0` `EDUCATION_ENABLED=0`. For protected operations, permissions and context of the role are checked. Details in [architecture Education](../architecture/EDUCATION_BACKEND.en.md).

The overall transport of signed downloads of Education terminates `PUT` after 15 seconds without data or response. New progress confirmations received increase the wait time, so the total transfer duration is not limited by this interval. In Student Documents, such failure can be repeated via Storage. If the response is lost at the end of the transfer, the client reads the operation status from Core first.

## Real routes and scenarios

| Route | Scenario |
| --- | --- |
| `/` | Published commercial catalog |
| `/plans` | Comparison of prices and features by rows, vertical presentation on phone, separate tariff selection for viewing or purchase |
| `/plans/:code` | Tariff details, prices, features, and navigation to purchase |
| `/operator`, `/operator/catalog` | Assigned operators enter from the shared menu. Permissions determine access to registers, drafts, versions, prices, features and publication |
| `/register`, `/verify-email`, `/login`, `/mfa` | Registration, email verification, shared sign-in and second factor. A valid destination is preserved through sign-in |
| `/resend-verification` | Repeated email confirmation without new registration |
| `/forgot-password`, `/reset-password?token=…` | Request and confirmation for password reset |
| `/does-not-exist` and unknown URLs | Localized 404 with return to catalog |
| `/cabinet` | The user’s commercial accounts and account creation. Personal tools remain in the shared menu even when the list is empty |
| `/accounts/:accountId` | Review, information and current permissions |
| `/accounts/:accountId/members` | Participants, roles, deletion and protection of last owner |
| `/accounts/:accountId/invitations` | Creation, list, re-submission and review |
| `/accounts/:accountId/billing` | Subscription, plan, profile, accounts/payments/receipts/credits, payment methods, and formatting |
| `/accounts/:accountId/usage` | Active rights and usage counters for the period |
| `/accounts/:accountId/analytics` | Account metrics, calculations, audit, frequent actions and 7/30/90 days graphs |
| `/accounts/:accountId/audit` | Owner/admin audit, filters, pagination by pointer, metadata |
| `/invitation` | Public preview; acceptance/refusal after login |
| `/settings/security` | MFA, backup codes, password, sessions and feedback, additional confirmation |
| `/settings/privacy` | Server-side export of user personal data |
| `/settings` | Theme, language, sizes, spacing, motion, and shadows, available without signing in |
| `/search` | Global search over accessible Core workspace data, with the query and filters in the URL |
| `/__dev/components` | dev/test. Table with filter shows above the grid, and on phone it shows one opened record at a time. You can try a carousel under the grid |
| `/admin/login` | Organization credentials. Administrative permissions are checked separately. Opening Drive from the personal cabinet continues the active session |
| `/admin/security`, `/admin/security/mfa`, `/admin/security/sessions` | Password, MFA connection/disconnection, codes, own devices and Core sessions; a separate typed adapter |
| `/activate`, `/password-reset`, `/mfa-recovery` | One-time Core links from email: activation, password and MFA restoration |
| `/admin/forgot-password`, `/admin/mfa-recovery`, `/auth/callback/:provider` | Core reset/recovery request, reverse call Google/Telegram |
| `/admin`, `/admin/organizations`, `/admin/persons`, `/admin/accounts`, `/admin/rbac`, `/admin/modules`, `/admin/settings`, `/admin/privacy`, `/admin/privacy/registry`, `/admin/audit` | Core administration: entity operations, lifecycles, RBAC, settings, personal data, privacy registry, audit |
| `/admin/profile`, `/admin/profile/preferences`, `/admin/profile/consents` | Personal data, account preferences, and consents for the current Core account |
| `/admin/profile/privacy`, `/admin/profile/privacy/:id` | Own and representative requests to Core, statuses/durations, one-time response and JSON download |
| `/admin/privacy/requests/:id` | Operator card: evidence, corrections, deadlines, restrictions/termination; only offline request is accepted |
| `/admin/finance` | This previous address opens `/operator?registry=compensations`. The register requires a finance assignment. External compensation requires MFA and an independent reviewer |
| `/education/login`, `/education/profile`, `/today`, `/calendar`, `/people`, `/devices`, `/students/:id`, `/lessons/:id`, `/lessons/:id/edit`, `/lessons/:id/results`, `/messages`, `/more`, `/student/*` | Organization sign-in, classroom name and photo in the shared profile, schedule, people, student card, computers and sessions, messaging, class forms, attendance, results, materials and notifications. In the student’s office — diary, exercises, progress and documents |
| `/groups/:id`, `/groups/:id/attendance`, `/groups/:id/journal`, `/groups/:id/activities` | One entity page and child tabs without changing the group header. On phone, attendance shows participants of the selected class, the journal shows a list of classes with accessible detail of the result. The tabular mode remains on the wide screen |

In the journal, the selected format, filters and page are restored from URL. On phone, the result, attendance, publication status and comment are available from the class string. CSV export loads the whole selected period page by page with the same filters, shows how many classes are loaded, and stops on request or when the page closes. No file is created if a page fails. In the desktop attendance, date and time in the header distinguishes even identical classes. When the result is unknown, the interface marks the record as unverified and does not repeat the record blindly.

## Demonstration data

Demonstration tariffs, users, and accounts are created only in a one-time project with a verified test profile. See [circuit configuration and commands](../operations/EMAIL_PREVIEW.en.md).

The public catalog, customer cabinet, Core Admin, teacher, student and parent portals, and the authorized operator workspace use `AppWorkspaceShell` and `AppWorkspaceSidebar`. Modules supply items and navigation groups. The header displays the current section title and shared actions. Primary links appear in the sidebar, with bottom navigation and the mobile menu on phones. The sidebar has its own collapse toggle. Workspaces with a sidebar share compact content gutters. In vertical menus, `AppNavRail` keeps the marker on the current section while hover and focus highlight links independently. Access to data and session rules remain with the modules.

Compact choice menus with `size="s"` use the thin `AppNavRail` marker and leave a gap before the label. Regular vertical menus use the standard marker thickness.

Section links in the sidebar, bottom navigation, mobile menu, route tabs, and settings directory use `AppNavLink`. The caller sets the current section for `aria-current`, including on nested routes. An ordinary navigation closes the mobile menu, while opening a link in a new tab leaves the menu open.

The avatar opens `AppShellProfile` with the shared profile, preferences, theme, language and sign-out. Core owns the user name and account preferences. Education can add a classroom name and photo. Signing out or confirming a user switch ends linked sessions. Unrelated organization sessions in other tabs remain active. Quick settings are also available in the mobile menu.

The profile, mobile menu and header use `useInterfaceSettingsLink` for **Interface settings**. The common appearance page is `/settings/appearance`. The standalone operator console keeps its own settings route. `interfaceRoutes` also serves direct links from Core and Education. **System settings** at `/admin/settings` change platform configuration and require the corresponding permissions.

The teacher workspace places the organization name or switcher at the center of the header, leaving room for search, notifications, profile, and the menu. `EducationPortalLayout` supplies the tabs and context switching for the student and parent portals.

On mobile width, the menu appears at the top and shifts the page along with the header and bottom navigation. The button remains at the top right, and its bars transform into a cross icon. The active capsule expands with the label, which moves out from under the icon. When dragging the active capsule, the page moves with the finger, and the target section opens after release. Cancel returns the page to its original position. Draging shows the label of the target section and does not initiate its queries in advance. With animations disabled, navigation remains stationary.

`verify-responsive-navigation.mjs` checks the label appearance per frame, gesture touch and cancel, as well as the stability of the header and bottom panel when navigating to the Commercial Control Panel category with a test session.

`AppSignInForm` defines the shared sign-in form. `AppAuthFrame` centers the card and allows scrolling on short screens. `AppInput` and `AppMfaFields` use `useFieldAutofocus` to focus the initial field once it is enabled. Navigation preserves that focus. A rejected second factor can be entered again immediately. Additional organization sign-in methods appear below the primary button.

`AppDialog` simultaneously changes blur and opacity during entry and exit. The overall interface does not change transparency, so blur captures the page from the first frame. On phone, the panel follows the held pen directly, and then opacity and blur follow the gesture with a short transition. When releasing the pen, the panel returns or moves to the end starting from the current position. Settings for reduced movement and confirmation to close remain in the general dialog.

Dialogs, menus, the calendar and tooltips track visible viewport changes through `observeOverlayViewport`. They use borders, and the anchored dialog panel also uses `--shadow-popover`. A closing menu stops accepting input immediately and stays visible until the transition ends. The centered calendar's backdrop fades with its panel.

Inside `AppDialog`, `useDialogPlacement` manages anchoring and recalculates available space as content loads. If the list outgrows the panel and there is more room above the button, the panel moves up. `useDialogSwipe` handles the mobile gesture and restores the panel if dismissal becomes unavailable during a swipe.

Forms, details, media view, QR, and full-screen Spotlight use `AppDialog`. The operations panel uses `placement="end"` to open at the edge of the viewport. `AppConfirmDialog`, `AppUnsavedChangesDialog`, and `AppJsonResponseDialog` handle confirmations, unsaved changes, and JSON responses. The mobile menu and centered calendar use the shared overlay stack.

Page, authentication and dialog forms use `AppForm`. Use `AppFormDialog` for a standalone modal form. Footer buttons are associated with the native form, including custom actions through the `formId` provided by the `actions` slot. Pass `unsaved` and `guardUnsaved` on editable pages and `confirmClose` on dialogs. The data owner clears the dirty state after authoritative save confirmation before navigation. On an uncertain outcome, disable submission and offer a state check through `actionRetry` / `retry-action` where safe reconciliation is available.

Pass the invoking element as `:anchor` to attach `AppDialog` to a control on desktop. The panel is centered under the control by default. The notification bell uses `anchor-align="end"`. The panel can open above the control when space is limited. A transparent backdrop intercepts outside clicks. Escape and focus restoration use the shared overlay stack. On mobile, the same dialog retains its bottom sheet or `centered` layout.

`AppToast` is one per application. For actions involving success and errors, call `useToast`; verify the result before showing success. The Workspace card with a timer for cancellation is placed in the same lower area. Notification history, Push, and delivery settings are described separately. [Platform notifications](../architecture/NOTIFICATIONS.en.md)

In the catalog, the comparison button opens the selected tariff next to "Scale," if it is available. When choosing the "Scale" itself or when it is not available, another available tariff is used. Manual selection is saved in the URL; technical versions are not displayed publicly.

Organization accounts use `/api/auth/login` with MFA where enabled. Personal sign-in uses a one-time code and `/api/auth/workspace-login`. Both flows receive permissions from `/api/auth/me`. [Console](../operations/ADMIN_CONSOLE.en.md) pages load on demand. Refocusing a tab refreshes permissions and organization membership. The session generation scopes caches and requests. Switching users clears local state and discards late responses.

External restoration preserves the hash state, provider, assignment, duration, and non-secret client ID in a one-time marker `sessionStorage`. State verification allows for the restoration of the ID for server-based login/restore binding; the marker and URL code/state are removed. A normal new page receives a new ID. The test OAuth transport is enabled only in the protected test environment Core; real Google/Telegram require separate secrets and redirect checks.

Calculations restore the profile, draft/awaiting documents, history, and open shift from `/accounts/:accountId/billing-state`. Requests are bound to the session, account, and operation generation. The initial unpaid subscription may not have a period: a dash is shown. Canceling auto-renewal preserves access until the end of the period; immediate cancellation terminates access, and refund is processed separately.

Token invitation is taken from `#token=…`, removed from URL, stored in memory. The public preview loads during browser-session restoration. Opening a different invitation cancels the previous preview request. Reset token arrives at `?token=…`, not saved to storage and deleted after successful change. The responses of the reset/retry request do not reveal the existence of the account. A preview does not change data. Permissions are calculated by the server and rechecked upon changes; the interface hides unavailable items.

The session generation and request IDs discard old responses after account exit/change. 401 triggers a single overall token update and no more than one repetition. Session expiration differs from network time-out error. Sensitive changes require MFA/recent verification; `useSensitiveAction` repeats the action after additional verification.

Core and Commercial display one-time recovery codes through `AppRecoveryCodes`. The component confirms copying and explains how to copy codes manually when the browser denies clipboard access.

`shared/browser` handles browser download handoff and clipboard writes. The module that obtains a file validates signed URLs and permissions. The owner revokes a sensitive export's temporary URL when the export closes or the session changes.

## Design and local resources

Canonical source — [design-tokens.json](../../apps/frontend/design/design-tokens.json). `npm run generate:tokens` initiates `scripts/generate-tokens.mjs` and updates `src/shared/styles/tokens.css`. Do not manually edit the generated CSS. `theme.css` links values to light and dark themes, and the overall appearance setting selects either a system theme or calculates a user-defined palette. [Mobile SVG](../../apps/frontend/design/мобайл.svg) serves as a visual reference and is not included in the application delivery.

For margins and spacing use common tokens `--space-*`, `--gap-*` and `--pad-*`. They take into account the density and margin settings. The external fields of pages and shells take values from `--pad-page-mobile-horizontal`, `--pad-page-mobile-vertical`, `--pad-page-tablet` and `--pad-page-desktop`; do not create separate non-scaleable equivalents. The internal geometry controls use `--control-h-*` and `--pad-button-*`, where density applies once.

**Tags.** The generator reads all interface tags from the local Solar Linear set in `src/shared/Solar icons/`. `npm run generate:icons` creates a sprite from selected characters. `AppIcon` uses `<use href="local-sprite.svg#symbol">`, and Vite generates a sprite with a name hash. Named exports preserve typed components and dynamic component parameters. `check:icons` is required in CI. Tags use `currentColor`. Decorative tags are hidden from screen reading tools. For actions, specify a localized accessible name. Chat reactions appear as Solar tags and retain previous API keys. `check:icons` also rejects external references to resources, system emojis, and SVG tags outside the sprite. SVG for charts, progress, and QR codes remains separate. User content emojis and test files are not affected.

`npm run verify:catalog` checks the adaptability of cards, navigation to details, local loading of sprites and fonts on the directory, comparison, settings, and login page. Specify `BASE_URL` to run the check during local build.

To connect a Solar Linear tag, select a 24×24 SVG and add a name match and path in `scripts/generate-icons.mjs`. Add a typed export and update the sprite. Complex multi-color illustration is stored separately. Future Linear/Bold switching should use a menu within `AppIcon`, preserving screen semantic names and a small sprite. [Documentation for `<use>`](https://developer.mozilla.org/en-US/docs/Web/SVG/Reference/Element/use)

For compact actions, use `AppButton` with `icon` and localized `label` or `AppIconButton` with a tag in a slot and the same `label`. The label serves as an accessible name and hint. For a separately styled button or link, set `aria-label` and `v-tooltip="true"`. Main form actions, selection options, and confirmations retain visible text.

`AppButton` is the only owner of the button style and behavior: options `primary`, `secondary`, `soft`, `ghost`, `danger`, sizes `xs`–`l`, `loading`, `disabled`, `block`, and `icon`. At `to`, `RouterLink` is rendered, while at `href` it is a link with the same formatting. A inaccessible link receives `aria-disabled` and does not activate via click. `AppIconButton` supports the same link modes and mandatory `label`. On the touch screen, the target height is by default kept at least 44 px. For compact actions in list rows and local panels, use `AppButton size="s" touch-target="compact"` to preserve the height of the overall small control. For checkboxes in a compact list, there is `AppCheckbox size="s"` which preserves the clickable label and keyboard focus.

`AppCard` accepts `as` (`div`, `article`, `section`, `aside`, `form`, `li`, `figure`, `details`) and `padding`, thus object semantics are not replaced by a wrapper. `AppInput` with `multiline`/`rows` owns a multi-line text field, preserving the label, hint, error, `name`, and native form reset; `autoGrow`/`maxRows` allow the composer field to reach a height up to a specified limit without page overflow. `AppCheckbox` with `hideLabel` is used in tables and grids where the label remains accessible name, while `AppFileDropzone` displays a visible repeat button after a network error. The custom classes `.edu-button`, `.edu-icon-button`, `.edu-card`, `.edu-badge`, `.edu-input`, `.edu-field`, and `.edu-modal` in Education and Chat have been removed: their consumers have been transferred to general controls, and the object layouts remain in local styles.

Use `AppItemList` for short lists. Set `ordered` for an ordered list and `flush` for rows with separators inside a single card. `AppProgress` displays learning progress, device synchronization, and file transfers. Supply an accessible label and pass the current and maximum values in the same units shown on screen. Set `value` to `null` when the amount of work is unknown.

Use `AppMetricGrid` and `AppMetricCard` for analytics metrics. The module supplies localized labels, formatted values and actions. Pass separate values for separate currencies. `AppBarChart` renders horizontal, vertical and stacked bars on a shared scale, `AppTimeSeries` renders one or two time series with an accessible data list, and `AppCapacityMeter` displays utilization of an individual limit, including exhaustion and a ring presentation. Metric calculation, monetary amounts, authorization and data retrieval belong to the owning modules.

`AppCard` uses the `stacked` prop to lay out content vertically with shared spacing. Inline notices use `.app-notice` with a modifier for information, success, warning, or error. Use `.app-notice--flush` when the surrounding layout controls spacing between blocks.

`AppFileDropzone` displays every selected file in a square `AppFilePreview` card. The same component renders attachment and Drive thumbnails. Images and video frames fit inside the card, and long filenames end in an ellipsis. Audio uses embedded ID3v2 or FLAC artwork when available. Files without a preview display a file-type icon. Temporary URLs are released when a file is removed, when the upload completes, or when the user leaves the page.

`AppTabs` manages focus and the active state of local tabs. `AppPagination` reserves space for the range and page size so that updated digits do not shift adjacent buttons. When groups wrap, the toolbar animates unless motion is reduced. With a known total and multiple pages, `AppPaginationPosition` opens the shared dialog. The field arrows change the draft locally. Enter or Go submits a valid page. First and last page actions jump directly and appear for three or more pages. Cursor-based lists and results without a total do not offer arbitrary page numbers. `AppDataTable` owns the frame, scrolling, and adaptive layout for tables and matrices. `AppTableToolbar` shares pagination controls across Core, Education, and Commercial. `AppSearchField` combines search, cleanup, and available signature. `AppProgress` possesses progress indication, `AppRadioGroup` — geometry, focus, and selection of a single answer.

The `segmented` variant for `AppRadioGroup` is designed for short mutually exclusive settings. It uses native radio buttons and one movable indicator. The radii of the components are taken from tokens and changed via the overall slider 'Radius of angles' in external appearance settings.

Tooltips open on hover and keyboard focus. Pointer events pass through them. When the pointer leaves the trigger, the tooltip closes if the trigger lacks keyboard focus. `Escape` also closes the tooltip. Reduced motion disables the dismissal animation. A regular tooltip prefers the space below, and the collapsed sidebar prefers the right side. Tooltips shift or flip at viewport edges and reposition on scroll and resize.

`AppMenu` displays combinations within 500 ms after hovering or keyboard focus. For a reassigning command, pass `shortcutAction`. The menu takes a combination from the overall registry, considers the platform, and opens hints according to the "Key combination in menu" setting.

**Fonts.** `fonts.css` connects local Inter variable 100–900 and Space Mono 400/700 in WOFF2. Original TTFs, static fonts, and Roboto are retained as a library and are not imported into the build. Inter is used for the main text, Space Mono for codes/IDs. No Google Fonts or external dependencies. [notifications](../../apps/frontend/public/third-party-notices.txt) and original OFLs are provided in `public/licenses`.

**Typeography.** `base.css` sets the main text size to 14/20 pixels at 100%; `typography.css` — headers H1/H2/H3, footers, legends, small and monospace text. Wide screen: 24/32, 20/28, 18/24, density 600; mobile: 22/28, 18/24, 16/20. The page selects a role `--type-*`, including size, line height, density and inter-word spacing. Do not rely on browser default headers or set only the font weight. The footer differs from small metadata 12/16; field L is larger than M — 16/24 versus 14/20. The scale changes both size and line length. Created tokens are not manually edited. The class/stYLE `AppInput` refers to the wrapper; input attributes and handlers belong to the field itself.

## External appearance and animation settings

On wide screen `AppSettingsPage` displays a fixed list of sections on the left. On the right, a separate panel with constant width scrolls, and browser history restores the scroll inside it. `/settings` address opens the first section immediately, and direct links preserve the selected section. When clicking a point, a new panel appears below, and a horizontal scroll is available above. On phone `/settings`, it opens a list, and a “Back” button and horizontal scroll are available within the section. An error during typing shows in the same lower panel as the hint, without changing the line height setting.

`AppSettingsSwitchRow` uses a common line height and displays an explanation in the '?' button. Marking separation and reducing transparency are located in 'Appearance'. The recording panel is configured in 'Hotkeys' and does not hide errors. In 'Navigation and Tooltips', you can turn off swipes and continue switching sections by clicking. These preferences are saved in the browser. The restrictions of the current working area continue to apply regardless of personal transparency choice.

`shared/styles/theme.css` binds components with semantic tokens. Use `--surface`, `--card`, and `--overlay-surface` for fills, `--text-1` for main text, and `--border` for frames. For main buttons, use `--accent`, `--accent-hover`, `--accent-pressed`, and `--on-accent`. Semantic states use their own pairs, such as `--danger-soft` and `--danger-text`.

`app/theme/palette.ts` calculates user-defined colors on the page root element. **All in one color** mode creates a single tone palette for the interface. **Accent and background** mode uses two selected colors and adjusts lightness based on the current theme. Button contrast considers normal state, focus, and press. [User configuration](../USER_GUIDE.en.md#language-theme-and-colors).

`app/appearance` has verified settings and root CSS variables. `platform.appearance.v1` contains only styling. Changes apply immediately, synchronize between tabs, and undergo a reload. Palettes are selected from a scrollable list with search functionality. Highlighting only refreshes the interface for preview purposes. Only the palette selected via click, touch, or keyboard is saved. If the storage is disabled, the operation continues in the current tab with a message indicating the inability to save.

Options such as “Normal”, “Compact”, and “Easy to Read” change the size and spacing, while preserving the effects and theme. Canceling it saves up to 20 changes in memory; continuous dragging is a single action. The overall layout and individual sliders are reset. Any external changes from another tab are also reset. Any previous history is erased. The appearance sliders are located in groups called “Contrast”, “Text and Sides”, “Spaces and Buttons”, and “Animation Parameters”. When the page is opened, all groups are collapsed. Changes are visible immediately on the website itself.

The header that repeats the navigation can be visually hidden, while preserving the semantic header for auxiliary technologies. Optional explanations are available through question marks in headers, sections, and configuration lines. The tooltip appears when hovering, focusing, or touching. Warnings, errors, and mandatory instructions remain visible.

When scrolling through the list, the current color does not change. The preview is updated after stopping the scroll, if the pointer remains over the option.

Interface combinations define the overall registry `shared/navigation/shortcuts.ts`. In `/settings/shortcuts`, new combinations can be added or original ones can be restored. Signatures, context menus, and handlers read the same values. System and browser commands are not overridden. Spotlight immediately displays suitable pages and commands, while search for protected entities uses the existing API in the active organization.

`AppSearchField` with `header-search="local"` registers the current page's field with the header. On desktop, the search button focuses the field beside the results. On mobile, the same field opens in the header and stays connected to the page's results. Closing the local search in the header clears the query and returns focus to the button. When the page has no matches and global search is available, `AppSearchEmptyAction` shows “Go to global search” under the message and passes the entered query to `/search?q=…`.

The `/search` page uses `AppSearchField` and `useWorkspaceSearch`. The header field and close button align with the page content. Navigation and category rows use `AppTabs`. Scroll-edge shadows follow the shadow intensity setting and fade in and out when animations are enabled. Matching active requests share a response within the same organization and session. The search discards stale responses after an organization or session change. Results are paginated and filters are stored in the URL. Spotlight can open the global search page with the current query.

When a collection has no records, `AppDataTable` hides the table, search, filters, selection and pagination. Available `toolbar-actions` appear below the message. Use the `empty-action` slot to replace them when an empty collection needs different actions. Set `refreshable` to connect the shared refresh button to the `retry` handler. For server search and external filters, pass `search-active` and handle `clear-search` so users can edit or clear a query even when it returns no matches. A page with a nonzero offset keeps the previous page control.

`AppDataTable` Local search is designed for already loaded lines. Line actions can be passed through `rowMenu`; right-click, keyboard menu, and the three-point button open one list. The general local buffer copies the line snapshot, duplicates it with a new identifier, and moves the cut line only when inserting. It is not written into the system buffer or browser storage. Server-side changes remain with the data owner. Visitor count uses membership search and triggers the normal mark from the mobile menu.

The `AppDataTable` selection mode supports Shift ranges, Ctrl or Command toggles for individual rows, and Ctrl+A or Command+A for the visible page. Core directories clear the selection when the page or filter changes. Core Settings → Bulk actions configures the commands available for each table. The public `admin.tables.bulk-actions` setting contains UI command codes only. Existing APIs enforce permissions for each record. An unconfirmed result stops the batch and refreshes the table for review before another attempt.

`AppSortableList` the copied text line is drawn over the page and does not change the scroll area height. When the grip is lost, the gesture is canceled without moving the text.

| Settings | Values |
| --- | --- |
| Density | Compact, normal, spacious; coefficients 0.85 / 1 / 1.15 |
| Font | 90–140%, size and height of the text together |
| Distance between blocks | Base gap of 4–24 px, default 12 px. The `--gap-blocks` token multiplies this by the density factor for cards, standalone settings controls, and page columns |
| General spacing scale | 75–125% on top of the chosen density. Does not rescale the independent block gap |
| Buttons | 8–32 horizontally, 6–16 pixels vertically; no truncation at a fixed height |
| Bumps | 0–150% |
| Shadows | No, weak, normal, strong; focus ring is preserved |
| Animations | On/Off, speed 0.5–2×, theme 0–600 ms |

The CSS generator expresses typography through the general scale. Below 480 px base size, the size decreases, but the user scale is still applied over it. Sensory elements must be at least 44 px in height. The bottom navigation retains the icon and available name if the full label cannot fit next to the icon. Week mode `AppCalendarGrid` uses seven equal columns, and the calendar opening button is placed separately. Dates are available on the keyboard.

`app/theme/palette.ts` selects colors for text, links, and focus outlines based on the most demanding color palette background. Common, raised, tinted, and overlaid surfaces are taken into account. Colors are defined by general tokens, components do not calculate them separately.

`shared/styles/appearance.css` sets overall durations `--motion-*-duration`, smoothing functions, and `--theme-transition`. Components have no own color durations. View Transitions blends old and new images; nested color transitions are disabled during this time. Rapid rapid switch cancels previous, applies last. Without API, the theme applies atomically. System-wide motion reduction is prioritized over user input. Base: [transition effects](https://developer.mozilla.org/en-US/docs/Web/API/Document/startViewTransition), [reduction of motion](https://developer.mozilla.org/en-US/docs/Web/CSS/Reference/At-rules/@media/prefers-reduced-motion).

## dropdown and context menu

The general `shared/ui/menus/AppMenu.vue` knows no HTTP or routes. `MenuItem` sets the unique `id`, text, optional description/icon/tooltip combination, accessibility, selection state, children and element type/style. `select(item)` passes the action to the owner. IDs are unique across the tree, labels are displayed as text. `searchable` searches for end elements with section paths; parent accessibility is inherited.

The required inputs for `shared/ui/fields/AppDropdown.vue` are `options: DropdownOption[]`, `label` and `v-model`. Use a string for a single choice or an array of strings and `multiple` for several. A parent item opens a submenu. Only leaf items can be selected. An explicit option with the value `''` supplies the default label. Otherwise the field uses `placeholder`. The `clearable` button resets the selection. Multiple selection keeps the menu open. The field shows up to two labels and a `+N` count. The full selection is available through `title` and the accessible name. For an external label, match `<label for>` to the button’s `id`.

With `searchable="auto"`, search appears above eight leaf items. Set it to `true` to always show search. For server search use `searchable="remote"`, `@search`, `more` and `@more`. Bind `v-model:open` to fetch options only while the menu is open. On mobile, selection commits after the browser releases the menu history entry, while the selected page is still available. Education uses `useEducationChoices` for students and classrooms. Switching organizations or users cancels pending requests and clears the results. The owner of the data handles serialization and server-side authorization.

```vue
<AppDropdown v-model="language" label="Language" :options="languages" />
<AppDropdown v-model="selected" label="Sections" :options="tree" multiple searchable clearable />
<AppContextMenu :items="actions" label="Actions" @select="handleAction">
  <section tabindex="0">Context menu area</section>
</AppContextMenu>
```

Use `ContextMenuItem` with a Solar Linear icon for each context menu action, including quick actions and nested items. Group headings and separators have no icon.

Tables, Drive, and chat use `itemsFor` to provide commands for an object and `sourceFor` to identify its preview. Use `AppContextMenuTrigger` for the overflow button and pass the attributes from the `triggerAttrs(id)` slot. The shared component handles right-click, long press, and keyboard input. The `select(item, target)` handler acts on the selected object.

`AppTemporalPicker` supports date, time, and date-time, while `AppDateRangeField` supports range with reverse order check. Both use the same calendar engine `shared/formatting/calendar.ts`: local week start, fixed month grid, min/max restrictions and date-only values without UTC shift. The `AppCalendarGrid` grid distinguishes today, selected and adjacent month, unavailable dates and ranges; arrows, Home/End, PageUp/Down, Enter and Escape work on the keyboard. In `AppTimeWheel`, a single click changes the value by one step, and swipe preserves native scrolling with line binding. Education schedule uses the same engine and account timezone, and `shared/formatting/timeGrid.ts` splits events into half-open intervals, including short, intersecting and nighttime.

`AppCalendar` in `shared/ui/calendar/` displays a day, week, month, year, or agenda using `AppCalendarPeriod` and `AppCalendarItem`. On narrow screens, the week appears as an agenda. In month view, the agenda below the grid lists every event on the selected day with access to its details. Entries without links open in a dialog. The period picker opens below its button and Today appears when the current date is outside the period. The teacher schedule fills the available page height, with scrollbars outside the grid and a category dropdown. Teacher scheduling and the student and parent calendars use this component. Consumers control the period, time zone, and permitted links, adapt events from their own sources, and set the query range through `calendarFetchRange` or their API limits.

On a wide screen of the panel, cascading, edges expand and limit themselves to the screen. If the chain cannot fit or width is less than 640 pixels — one level and “Back”. Search works from nested levels without losing focus. Enter/space select; up/down arrows, Home/End move; right opens; left/Escape return. Escape of the root closes and returns focus; Tab closes and continues form order. Unreachable point gets focus but remains inactive. ARIA menu/menuitemradio/menuitemcheckbox: [WAI-ARIA behavior](https://www.w3.org/WAI/ARIA/apg/patterns/menubar/) are applied.

In the dialog menu, it is moved inside the modal window area: the first Escape closes the menu, the second closes the dialog. Clicking from outside does not take focus away from the new target. The lower slot is intended for list explanations.

`AppContextMenu` opens on right-click or Shift+F10/ContextMenu in the focused area. A special menu for a row, file, or message takes priority. The header, buttons, links, images, and open lists use `SiteContextMenu.vue`. `AppSearchField` uses the same menu for text-editing actions. Ordinary text fields, editable content, and elements with `data-native-context` use the browser menu. Shift+right-click also opens the browser menu. Without searching, focus moves to the selected item. Pressing an arrow key on the trigger opens the first or last item. Clearing the search keeps focus on the field. Clicking an external label toggles the menu once.

On narrow screens, contextual actions open in the shared centered `AppDialog`. A noninteractive preview appears above the menu when the component supplies a source such as a table row, a Drive file, or a chat message. The original stays in place behind the blurred backdrop. Right-clicking or holding inside an open menu keeps it at the current level. The dialog preserves the scrollbar, page width, and scroll position. On desktop, contextual menus stay anchored to the point of invocation.

`AppTabs` scrolls horizontally and shows a shadow at each edge with more tabs. The scrollbar is hidden.

During a horizontal drag, the `AppTabs` indicator snaps to the enabled tab under the pointer. Local panels switch during the gesture. Route links navigate on release. On an overflowing strip, a touch drag starts on the active tab, and a swipe on the other tabs scrolls the strip.

The selected `panel` animates in. For sibling or routed content, ordinary tab selection uses the View Transitions API where supported. `--motion-tab-duration` controls the duration. Only the selected panel mounts. Switching is immediate when animations are disabled.

The Messenger page uses `AppPage` with `contained-body`. The organization picker sits above it, and the conversation list and message timeline scroll within the remaining height. Switching folders shows a skeleton while the list loads.

Use `AppScrollArea` for bounded lists and dialogs. Apply `v-bind="viewport"` to the scrolling element and use `v-model:element` if you need its reference. The `overlay` option places the vertical thumb inside the viewport. Keep both native scrollbars accessible for two-axis tables, calendars and zoomed documents. In `AppScrollArea` enable `horizontal` with `rail` enabled for this behavior.

Use `AppRange` for settings and media controls. In `compact` mode supply an accessible label, use `valueText` for the playback time and set a multiplier of 100 with a percent suffix for volume. Icons use `--icon-*` sizes and scale with interface density while touch targets retain their minimum size.

## Tests and Launch

Vite proxies `/api/control` to Commercial and other `/api` routes and `/ws` to Core. It reads both ports from the root `.env`. See the [app guide](../../apps/frontend/README.en.md) for startup commands and proxy overrides.

The production build emits separate cacheable chunks for the Vue framework and shared message dictionaries. File previews, share QR codes, and the notification panel load on first use. Run `node --test scripts/bundle-budget.test.mjs` in `apps/frontend` to build both variants. With `VITE_EDUCATION_ENABLED=0`, the output must contain no modules from `src/modules/education/`. With `1`, the startup size includes the Education routes module. The startup JavaScript limit is 900,000 bytes for either build.

For a separate delivery of Commercial, set `VITE_CORE_BRANDING_ENABLED=0` during build or Vite startup. In this mode, the interface uses basic styling without requiring `/api/branding`. In a general delivery, configure the available Core API and keep the included styling enabled.

`npm run test:e2e:platform-session` exercises direct Drive links, one profile and menu, folders and a private file, permission changes, reloads and sign-out across two tabs. A second user completes keyboard-only code entry and also signs in without cookies. Requests with Android client headers verify that signing out on the phone preserves the separate browser session. This API check runs without an Android emulator.

For account and payment scenarios, CI starts Core, Realtime, S3, Commercial, separate databases and Mailpit. Before sign-in, `acceptance-support.mjs` verifies Commercial isolation and `core-e2e-guard.mjs` checks the Core nonce directly and through the frontend. Set `APP_URL`, `CORE_API_URL`, `CONTROL_API_URL`, `MAILPIT_URL`, `CORE_TEST_CONTAINER` and `NODE_EXTRA_CA_CERTS` for the same environment. The periodic billing scenario uses `platform-billing-ci` with an isolated clock and its Core proxy disabled.

`node --test scripts/architecture-boundaries.test.mjs` (enters into CI via `node --test scripts/*.test.mjs`) checks for static cyclic imports in SPA, independence of `shared/ui` from `core`/`modules`, absence of static imports for feature modules from `core`, and alerts for sources exceeding 800 lines. This does not replace code review and does not make line count a sole cause of failure.

Vitest checks modules/components without a database. `verify-responsive.mjs` checks public pages and security states at 320–3440 pixels, including portrait, landscape, small height, themes, keyboard, Russian language, document overflow, duplicate DOM id, corrupted images, and available names of interactive elements; `verify-responsive-navigation.mjs` — switching of header and footer navigation, active item, mobile menu, scroll lock, resize without reload, restoration of position and touch targets; this is not confirmation of authorized scenarios. `verify-appearance.mjs` checks variables, storage, reduction of movement, theme and sizes; `verify-menus.mjs` — search, focus/k keyboard, cascades, mobile return, edges, modal and context menu. Formatting is checked in the preview of the production build: debugging tools in the build use localStorage and interfere with the full storage prohibition check. `check:styles` prohibits undefined CSS variables (including links with fallback), own durations and transitions without a common color component. `token-contract.test.mjs` checks the output of the generator, single application of density/margins, and absence of repeated declarations in the token block. All is included in CI.

`npm run verify:typography` checks computed typography, overflow, a single `main` and `h1`, and the absence of duplicate workspace headers and sidebars. The cases are compared with every named route in the running Vue Router. The Core and Commercial matrix covers 320–1440 CSS px, RU/EN, light and dark themes, and 100/140% text. CI separately builds with `VITE_EDUCATION_ENABLED=1` and runs `npm run verify:typography -- --education-only`; this mode requires Education to be enabled and checks teacher, student, and parent routes at 320/1440 CSS px with scaled text and light, dark, and custom palettes. Checks cover shell persistence during navigation, calendars, assessments, Typing Arena records, documents, Classroom, and accessible control names. Safe HTTP fixtures cover populated, empty, and error states. The server lifecycle is covered by the separate `test:e2e:education` matrix. CI screenshots and JSON are stored in the Git-ignored `screenshots/` directory.

`verify-ux.mjs` checks cancellation, formatting options, exact steps, and 30 menu cycles with 10 dialogs; global handlers must return to the original count. The full Playwright cycle includes automation and is not equal to the input delay. Examples of components open up by `/__dev/components` only in dev and in a separate optimized build `--mode test` used by CI. The regular build does not contain this route. `verify-accessibility.mjs` uses axe-core for public pages, login, settings, cascades, modal/mobile states in both themes without exception A/AA.. Authorized pages, including QR MFA, are checked in cross-cutting tests. This complements the keyboard and screenshots, but does not prove full WCAG compliance: [boundaries of automation](https://playwright.dev/docs/accessibility-testing)

`AppMediaCarousel` accepts `ViewerFile` items and an optional `v-model` for the current slide ID. The `change` event returns the file and its position. Galleries can mix photos and videos, and use `MediaPlayer` for video. Configure `arrows`, `swipe`, `counter`, `thumbnails`, `zoom`, `fullscreen`, `hide-controls`, `loop`, and `slideshow` separately. The embedded carousel uses browser fullscreen or a shared `AppDialog`. Inside an existing dialog, `host-fullscreen` and `v-model:expanded` let it expand without opening a second dialog. Drive, chat, and documents all use the same carousel through the shared preview.

Horizontal gestures move neighboring photos along with the active slide. A short or canceled swipe snaps back. Gestures inside the carousel do not switch pages. Flip photos horizontally or zoom with a pinch, double-click, Ctrl + wheel, or Alt + wheel. Normal scrolling is untouched. Start the slideshow explicitly to advance photos every 5 seconds. It stops at the end unless `loop` is enabled, on video, on manual interaction, or when the tab is hidden. A single file does not show a counter, thumbnails, or slide navigation.

`load-commercial.mjs` before the creation of test data checks a disposable environment. Profiles are described in the application guide. Four GET requests with JSON verification are alternated: published catalog of three synthetic tariffs/costs/options, current user, non-empty accounts, and active session. Requests are from a single session; parallelism is limited by the profile. Transport, status, and contract errors are counted separately; no automatic retries. An empty or too short stage does not pass. CI uses a short profile, common and stress tests are available locally. Migration to a production environment requires substantial data, environments, and aligned SLOs.

A full browser task launches separate PostgreSQL/Commercial/Mailpit, outgoing processor, Vite, and Chromium. `e2e-account-workspace.mjs` and `e2e-invitation-lifecycle.mjs` undergo account, calculations, usage, analytics, audit, export, and invitations/MFA/membership. The authorized accessibility matrix includes security center, MFA setup, backup codes, and MFA verification. Mobile menu is checked for synchronous header shift, page and bottom navigation, page scrolling lock, Escape, focus return, and close after transition.

`e2e-auth-recovery.mjs` checks independent repeated submission after reboot, token confirmation replacement, actual reset email, new tab, one-time use, incorrect/non-existent token, and URL purity. The protective check requires a server-confirmed random isolation value. Before restoration and load on CI, the one-time Commercial scheme is reset to zero to prevent previous invitations from exceeding limits and causing 429 responses.

The proxy uses `http.Agent({ keepAlive: false })` without `Connection: close`, which caused ECONNRESET on the fast Core. The proxy transport error gives 502; the client repeats **one idempotent GET** after the network error/502. Server 5xx and POST do not repeat. Working databases are not used; resources are deleted after the task.

### Checkboxes, switches, and ranges

`AppCheckbox`, `AppSwitch` from `shared/ui/fields` accept logical `v-model`, mandatory `id`/`label`, description, accessibility and name. The checkbox also supports `indeterminate`, `required`, `value`. These are real HTML fields with space/Tab, click signature, accessibility and form participation. The intermediate state is managed separately. The tooltip is combined with `aria-describedby`, the name is taken from the signature.

`AppSortableList` — a list of lines `v-model: string[]`, a drag handle, standard HTML5 drag operation, keyboard Alt+up/down arrows and available position label. `AppInput`, `AppCheckbox`, `AppSwitch` pass `name`, `form`, `required`, `autocomplete` to the real element, unencapsulated. A normal `form.reset()` synchronizes the model with the DOM after the event; `@reset.prevent` saves the element, model, and `FormData`. Non-accessible elements are not sent.

The switch changes settings immediately, the toggle selects a item. General/partial selection and accessibility are shown on the test route `/__dev/components`.

`AppRange` preserves native mouse, touch and keyboard control. When hovered over a path, keyboard focus or drag, the current value appears above the slider and follows without delay. The header retains a reset position, and the screen reader receives the value through `aria-valuetext`. Release outside, cancel touch, lose focus and disable disable complete the change. Drag is considered one action for cancellation.

`BASE_URL=http://127.0.0.1:5173 npm run verify:controls` performs browser assertions: options and link behavior `AppButton`/`AppIconButton`, semantics `AppCard`, multi-line `AppInput`, mouse/click/typing, partial selection/accessibility, attributes and form reset, canceled reset, escape, undo changes, restart, reduction of movement and 320 pixels at 140% text. The script is integrated in CI; images — `screenshots/`.


### Core's own settings and consents

Choose **My account** from the Core header avatar menu to open `/admin/profile`. Users with an active person record can edit their names, birth date, and avatar. The API resolves the person through the session. The job title is visible in the profile and can be edited in People with `core.persons.manage`. Only `core.superadmin` can change their own job title through that administrative endpoint. Job titles do not affect authorization.

Account language, time zone, notifications, and interface preferences are at `/admin/profile/preferences`. The teacher and Core profiles use `AccountLocaleTimeSettings` for account language and time zone. Consents are at `/admin/profile/consents`. The clients are in `shared/api/core` and the API contract is in `contracts/openapi/account-settings.yaml`. Partial updates preserve omitted values. Schema 2 stores sparse overrides. A `null` value resets a known leaf preference to its default.

`core/admin/accountSettingsStore.ts` caches settings in memory, clears them when the session generation changes, and discards stale responses. `AppWorkspaceShell` applies saved animation and transparency restrictions in workspaces with an active Core account. Browser preferences apply after sign-out. User and operating system reduced-motion settings take priority. Form switches take effect after saving. Notification preferences store channel choices without requesting browser permissions.

Core configures the consent registry. The client renders the published title and document as plain text. After review, the user selects an initially unchecked box and confirms their choice. The POST request includes the version and SHA-256 of the reviewed document. A `409` response requires another review and confirmation.

When the text is unavailable, the card shows the code and version without review or grant actions. If withdrawal is permitted for the same processing purpose, the user can still confirm it in a separate dialog and retry on failure. Decisions for retired definitions and former purposes remain in history. The shared empty state appears only when the API returns neither definitions nor decisions.

`verify:core-profile` are HTTP substitutions, adaptability/axe. `test:e2e:core-profile` is a true one-time Core/PostgreSQL/Redis, permanent state, exit/entry and competitive PATCH.

### Core access keys and external accounts

`AdminPasskeysView`, `AdminIdentitiesView` are located in tabs `/admin/security` for any Core session. DTO/methods: `shared/api/core/credentials.ts`; browser boundary: `shared/webauthn.ts`. WebAuthn parameters are converted from base64url to ArrayBuffer, confirmations back to JSON. UV requirements and the key stored by the authenticator are not relaxed. Serialization/termination comply with [WebAuthn Level 3](https://www.w3.org/TR/webauthn-3/). The server checks RP/source, verification request, session/client, signature, and counter; the secret key remains with the authenticator.

Key-based login uses `adminAuthStore.accept`: mandatory MFA/password change continues in the same forms. Core, Education, and Commercial use a common MFA input component for login and retain their own session rules. The system request receives an AbortSignal for the current operation; exit, termination, logout, and new attempt reject late responses. The Core security section requests the current password via `/api/auth/me/security-confirmation` and blocks operations after confirmation expires. Without a password, the recent login in its own method is used. The server associates the confirmation with the session and version of account details. MFA checks for sensitive operations are retained. The 409 conflict of the last method does not become a successful deletion. Renaming allows null tag; the form is up to 160 characters.

`auth/externalLink.ts` opens a window immediately upon pressing, clears `opener`, writes a one-time OAuth marker into its `sessionStorage`: state hash, provider, expiration time, assignment, client ID. Tokens and codes do not go into the Core session storage. The reverse call clears the URL, uses the marker, and sends the code via BroadcastChannel with the name from the SHA256 state.

The window does not restore the ID of the original tab: completing the association with its own Core session triggers the tab itself, accepting only matching provider/status. Termination, deletion of component, or generation change of generation closes the channel/window; late call does not alter data. Considerations include window blocking, timeout, provider termination, ownership conflict, incomplete detection, and last external write. Replacement of tokens in the same session is supported.

On the narrow tab screen, scrolling is horizontal; the active remains visible without page reload. Forms use common dialogs/buttons/panels and CSS tokens. Messages in Russian/English change reactively. CI includes `verify:core-credentials` with substitutions/axe/adaptability/virtual authentication and `test:e2e:core-credentials` with protected real server, virtual authentication, synthetic OIDC, PostgreSQL checks, new login, and 100 competitive authorized reads.

## Self-service Personal Data Core

`/admin/profile/privacy`, `/admin/profile/privacy/:id` are available to a human account without operator privileges. [Adapter](../../apps/frontend/src/shared/api/core/privacy.ts) checks DTO, eight types of requests, own/representative path. [Storage](../../apps/frontend/src/core/admin/privacyRequestsStore.ts) only holds metadata, 25 lines and a status line for continuation. Session/request generations are discarded later; an error in the next page retains the lines and shift in repetition.

The form selects itself or an available confirmed authority. The server returns only verified active non-revocable authorities with appropriate actions; evidence, links, and global search for people are not revealed. Types depend on authorities; destruction/termination requires confirmation. POST is not repeated automatically: when uncertain, the list is first checked. Authority to submit only confirms receipt without promise of viewing.

Statuses, deadlines, and overdue are server-side. Data/output information about processing — only `in_progress`, with re-checking of authority and ending the request. This is a one-time state-changing GET: `coreAdminHttp.document` preserves the original text and prevents repetition after a temporary error. Token update on 401 is general. Metadata/POST wait 15 seconds, output 60; no second request is created due to timeout. The access hint does not show failure until completion of loading.

`AppJsonResponseDialog` retains previous users, accepts optional description/slot for actions. A preview is formatted, downloading uses exact bytes. Subjects/schema are checked before display. The document remains only in component memory, stays with the metadata update error, is deleted upon leave/exit. Blob URL is released. Restarting a completed request does not promise a new copy.

`verify:core-privacy` checks substitutions, adaptability/axe, rights, errors, duplicates, uncertainty, and timeouts. `test:e2e:core-privacy` is a real protected Core/PostgreSQL/Redis, with four own/presentational outputs, SHA256/database size, authority review, isolation and pagination/load. Only operator-visible information that is exposed is synthetic: `CORE_PRIVACY_BROWSER_FIXTURE=1` requires a test environment, separate DB/Redis and proof of isolation; unsafe is prohibited. Production organizations, address and goals are configured separately; incompleteness blocks. [Contract](../../contracts/openapi/core-privacy.yaml).

## Personal data operator requests and presence

`AdminPrivacyView` uses typed `PrivacyOperatorRequests` instead of a general table. The delete restrictions and additional actions tabs are typed. The server filters status, type, overdue and pages 25, not just loaded data. It is discarded later; an error in continuation preserves the previous state. Reading and management are separate; people/contact details require `core.persons.read` separately, a full off-page request is not available.

[Operator adapter](../../apps/frontend/src/shared/api/core/privacyOperator.ts) preserves the actual camelCase fields of the request and the snake_case fields of the block. `requests/options` only provides goal codes. The human correction is related to the request subject; contact and resource limitation are only related to its contacts. Several fields are sent together; null/logical value does not become an empty string. External requests require actual identity verification and existing reference evidence. Browser ISO dates are normalized to seconds, otherwise 422.

There is no manual transition to the final state. The confirmation triggers a correction period; correction, issuance, and termination are handled by server-side execution services. Extension is only one, calculated by the server. Deletion applies to the selected record. Termination allows partial completion or failure due to incomplete registries; data is not deleted, failure is not replaced by success.

DTO has a nullable `intakeChannel`; operator output is only for offline submissions. Without a field, the button is hidden during incremental updates. Yii `Route::defaults` converts scalars to strings: the previous `operator === true` did not work. Server-side string mode `intake` is applied with preserved permissions and subject/channel checks. Preview/download use the original transmission, one-time only, without session lifetime as self-service.

[Presence store](../../apps/frontend/src/core/admin/presenceStore.ts) makes POST occur every 30 seconds only when the preserved `show_online_status=true` and an active human Core session are present. Hidden, network absence, component removal, configuration abandonment or session change cancel the request/timer; late result does not affect the new session. 10-second timeout, error delays 60/120; no parallel signals. Presence and uncertainty differ; server TTL is 90 seconds. Temporary `X-Client-Instance-ID` is transmitted on signal and exit to delete only its own entry. It is only in the page memory. `PresenceVisibilityPolicy` and module relationships check visibility.

In Vite's TLS development/preview, it will agree to HTTP/1.1 through ALPNCallback, eliminating the reproduced dependencies HTTP/2 with the local proxy. Certificates are not weakened; self-signing exceptions are limited to testing contexts. A normal cross-browser test does not disable HTTP/2 flag for Chromium. Base: [Node TLS ALPNCallback](https://nodejs.org/api/tls.html#tlscreateserveroptions-secureconnectionlistener).

## Core configuration: modules, values, and publishing

`/admin/modules` uses the shared collection table with search, pagination and row actions. Enabling and disabling a module require confirmation. `/admin/settings` — system settings, flags and current public configuration. Before change/ removal, a specific key/code is read. Adapter `src/shared/api/core/configuration.ts`, [contract](../../contracts/openapi/core-configuration.yaml) for 17 operations.

System and module settings, feature flags and the public preview use `ConfigCollectionPanel`. `ConfigValueEditor` edits scalars/objects/lists with recursive fields, without a JSON text editor. false/0/null are preserved, numbers, names/duplicates of properties, limit 16 KB. There is no isPublic for module settings. Publication requires separate confirmation. Public preview reads an anonymous API without cookie/Bearer and does not apply arbitrary application keys. Secret-like keys are prohibited by server and adapter.

Flags use module search, switch, range 0..100 and object editor. Without read permission the list is not triggered, connection is preserved. The interface shows configuration; the actual availability is determined by the server. Business diagram of API values is not yet disclosed; version — metadata.

`useConfigCollection` divides records/formulas by Core session lifetime and generation. 403 clears; 503 preserves strings, preventing change until update. Undefined record does not repeat: a list view is needed even after dialog closes. Read/control rights are separate.

`verify-core-configuration.mjs` checks HTTP substitution, adaptability/axe, languages, reading and undefined record. `e2e-core-configuration.mjs` — one-time Core/PostgreSQL/Redis, operator MFA, 17 interface/API operations, DB checks and short series of reads. Both in CI.

## Core reference guides and Commercial operator

At `/admin/rbac`, open the table toolbar’s **More** menu for account role actions. Use the row menu or right-click for a specific record. The permission matrix requires both `core.rbac.read` and `core.rbac.manage`. It reads and replaces a role’s permissions with `GET` and `PUT /api/core/roles/{id}/permissions`. System and protected roles are read-only.

`modules/admin/workbench/catalog.ts` describes 57 operations and resources for organizations, people, accounts, contacts, service data, RBAC, audit, personal data, and privacy records. In `TypedFields` and `EntityPicker`, account selection uses `GET /api/core/accounts?q=` to search labels and IDs before pagination. Set `searchable="remote"` on `AppDropdown` and handle its `search` event to delegate filtering to the server. Other directories search the loaded records. The `more` prop and event allow users to load the next page or retry within the menu. Without read permission the picker skips the directory request and accepts a precise ID or code. The four personal data work list endpoints return only authorized IDs, names, and statuses. The server checks permissions and business rules for each operation.

The Core and Commercial audit logs share `AppAuditFilters`. Enter an action code or prefix, choose an outcome and apply the filters. The server treats `_` and `%` literally. Known actions show both a localized label and the original code. Only superadmins can view the Core audit log, where they can also filter by actor account. Commercial owners and admins can filter denied events and load further pages using the cursor.

Superadmin panel opens canonical working pages `/admin/organizations` and `/admin/accounts`. For superadmins, the overview and diagnostics pages share `PlatformHealthSection`. It displays responses `/health/live`, `/health/ready`, and `/health/storage` without account data. HTTP 503 indicates unavailability, and when there is a connection error or an unexpected response, the status is unknown. The suspicious sessions tab does not replace the server failure with test records.

The Core filesystem card reads free and total capacity from the restricted diagnostics endpoint. [Readiness checks and diagnostics](../operations/READINESS.en.md).

For an assigned operator opening `/operator`, `POST /api/control/me/operator-access` supplies an in-memory scoped token without asking for the password again. Standalone operator sign-in uses the shared form. `GET /api/control/operator/me` checks the privacy, finance and catalog grants. There is a [grant procedure for the Platform owner](../architecture/COMMERCIAL_SECURITY.en.md#platform-owner-access). `/operator/catalog` requires a catalog grant. Drafts and new versions are editable, and published terms are immutable.

Registers show privacy requests, incidents and external compensation cases. Each tab distinguishes loading, error and empty states. Record actions live in the row menu. The catalog uses the available page width, and viewing or editing a version opens a dialog.

Reading and modifying verify permissions each time it is called. Finance requires recent MFA and a second operator; proof verification preserves immutable links/hashes. Additional verification occurs within an open form, a repeat submission is explicit. There is no automatic grant of rights to work accounts. Direct addition of membership for an existing active user — a separate confirmed form; new people are invited.

`npm run verify:workflows` verifies substitutions and 63 previous interface breaks with non-real payment provider. `npm run test:workbench-contracts` compares methods, paths, and PHP Core permissions.

Periodic calculations undergo a separate browser capture with the real scheduler, HTTP/PostgreSQL/SMTP/MFA and a synthetic external transport. Only `compose.billing-clock.yaml` connects to the test time images: the overall PHP/PostgreSQL offset file is only for reading, and the console uses the same protected input point. Production environment, foreign DB, lack of isolation/accidental evidence block their execution. Ordinary production Compose/Dockerfile do not connect to the offset and do not provide HTTP API time.

Before downloading, the test pauses its two containers, changes the file, and resumes. Node time and monotonic timers are real. This does not prove real passage of time: libfaketime intercepts calendar time, not all internal timers PostgreSQL/Go. [Description of libfaketime](https://github.com/wolfcw/libfaketime).
