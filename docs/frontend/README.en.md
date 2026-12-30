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
| `modules/commercial` | Sign-in, initial setup, catalog, accounts, security, invitations, billing, usage, analytics and audit |
| `modules/admin` | Core management, shared profile, organization sign-in, recovery and callbacks |
| `modules/commercial/operator` | Catalog, personal data and finance tools for authorized operators |
| `modules/education` | Optional teacher, student, and parent workspaces on Core, scoped to the current role and organization |
| `modules/settings` | Layout, overall configuration template, component examples |
| `shared` | HTTP transport and checks, interface, localization, formatting, validation, local resources |

Components in `shared/ui` do not import `core` or `modules` and do not make HTTP requests. `shared/api/core` contains the Core API adapters. The Realtime client, file transfers, media viewer and shared composables for preferences and organization resources also use the Core session or its epoch. Feature modules consume public contracts from `core` and `shared`. The `core` layer has no static imports from feature modules. Core accounts, Control users and commercial accounts are distinct entities.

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

Persistent student or parent context occupies the shell's `page-context` slot before the current page and stays in place during navigation. Nested forms and collections set `embedded` on the shared `AppPage` to avoid a second page-width constraint.

The workspace summary and Spotlight use `useWorkspaceAction` to confirm and run server commands. Confirmation retains the original request parameters and resets when the organization or session changes.

The overview shows blocks with data. Customize overview changes their visibility and order and saves the layout to the account. Reorder blocks by dragging or using the sorting keyboard shortcuts.

Trash displays the category and permanent deletion date separately. The row menu offers restore and permanent deletion. Visible rows request a thumbnail through `GET /api/workspace/trash/{id}/thumbnail` when the list confirms a generated thumbnail for the owner. Other files show a file-type icon.

`/settings/developer` opens Core Accounts. The account actions manage service keys for service and system accounts according to the operator's Core permissions.

Switching organizations closes dialogs for files from the previous organization. After a partial failure while moving or deleting files, Drive reflects the completed actions and retries the remaining files.

Background `AppHeader` spans the entire window width. Only its content and workspace `AppWorkspaceShell` are limited by a common limit of 2560 CSS px with adaptive side margins. Forms, reading pages, and narrow scenarios still use the appropriate size `AppPage` within the working container.

Public pages share the header and `main` landmark in `PublicLayout`. It adds an `AppAuthFrame` card for sign-in, invitation activation, and Education workspace selection. The overview at `/platform` uses the full layout and only shows the lesson workflow when Education is enabled. Only `AppWorkspaceShell` mounts the animated `AppBottomNav`.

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

The student catalog and the trainer share the free practice choices in [typingModes.ts](../../apps/frontend/src/modules/activity/typingModes.ts). In assignments and history, `mode` identifies the exercise and `submode` controls how it runs. For example, students see “Numbers and punctuation” for `mode=numbers` and `submode=time`. In the response to `GET /api/education/student/activities/{id}`, each assignment's `config` holds the supplied settings. For Typing and Logic, `effectiveConfig` fills in missing settings from the [plugin schemas](../../contracts/openapi/education-activities.yaml). Logic accepts 3 to 20 rounds and defaults to 8 when the assignment omits the round count.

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
5. Pass table pagination to `AppDataTable`. Use the `search` slot for the primary field, `filters` for extra filters, and `toolbar-actions` for table actions. When the page owns the results state, mount the same `AppTableToolbar` in the page's `toolbar` slot. Desktop keeps search, pagination, and actions above the rows. On mobile, a field with `header-search="local"` opens in the header, and sorting has a compact button. “More table controls” expands filters, actions, selection, and pagination. Action buttons fill the available width. `paginationState` hides page navigation for a single page. The size selector stays available if choosing a smaller size can split the results. When both controls are hidden, search expands into the free space. The panel stays expanded when changing pages. Lists use pagination through `AppCollectionPage` and `AppPagination`. The arrow buttons and page jump share an `update:offset` or `update:page` handler. If the API returns the next offset, pass it as `nextOffset` and use `null` on the last page. In `cursor` mode the component emits `next` to append new results.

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

The Education Yii module registers 139 HTTP operations. Of these, 96 cover the main Education routes, activities, programs and file transfers, 24 cover homework and its integrations, and 19 cover parent accounts and family relationships. The defaults are `VITE_EDUCATION_ENABLED=0` and `EDUCATION_ENABLED=0`. Protected operations check permissions and role context. See the [Education architecture](../architecture/EDUCATION_BACKEND.en.md).

The shared Education upload client aborts a signed `PUT` after 15 seconds without byte progress or a response. Each progress update restarts the idle timer, so a transfer can run longer than 15 seconds. Student Documents offers a retry through Storage. If the completion response is lost, the client first checks the operation status in Core.

## Routes and tasks

The [router](../../apps/frontend/src/app/router/index.ts) includes the [Education routes](../../apps/frontend/src/modules/education/routes.ts) when `VITE_EDUCATION_ENABLED=1`. A leading `:` denotes a route parameter and a trailing `?` makes it optional. The [shared interface settings](../../apps/frontend/src/modules/settings/interfaceRoutes.ts) also appear under `/admin/interface`, `/operator/interface`, `/education/interface`, `/student/interface` and `/parent/interface`. Each section opens appearance settings by default and supports the same `appearance`, `navigation`, `bottom-nav` and `shortcuts` paths as `/settings`.

| Route | Scenario |
| --- | --- |
| `/` | Published commercial catalog |
| `/plans` | Compare plans by price and feature, view a vertical layout on phones, open plan details or start checkout |
| `/plans/:code` | Plan details, prices, features and checkout |
| `/operator`, `/operator/catalog` | Operator assignments determine access to registers, drafts, versions, prices, features and catalog publication |
| `/operator/payments`, `/operator/analytics` | Configure payment providers and site analytics within the operator’s permissions |
| `/legal/:id?/:document?` | Legal documents. Both parameters are optional |
| `/register`, `/verify-email`, `/login`, `/mfa` | Registration, email verification, shared sign-in and second factor. A valid destination is preserved through sign-in |
| `/resend-verification` | Request another verification email without registering again |
| `/forgot-password`, `/reset-password?token=…` | Request and confirmation for password reset |
| `/does-not-exist` and unknown URLs | Localized 404 with return to catalog |
| `/cabinet` | The user’s commercial accounts and account creation. Personal tools remain in the shared menu even when the list is empty |
| `/accounts/:accountId` | Account overview, details and current permissions |
| `/accounts/:accountId/members` | Members, roles, removal and safeguards for the last owner |
| `/accounts/:accountId/invitations` | List, create, resend and revoke invitations |
| `/accounts/:accountId/billing` | Subscription, plan, billing profile, invoices, payments, receipts, refunds, payment methods and checkout |
| `/payments/return` | On return from the payment provider, the client requests payment status using `paymentId`. A Commercial session is required |
| `/accounts/:accountId/usage` | Active entitlements and usage counters for the current period |
| `/accounts/:accountId/analytics` | Account metrics, billing, audit activity, frequent actions and charts covering 7, 30 or 90 days |
| `/accounts/:accountId/audit` | Audit history for owners and administrators, with filters, cursor pagination and metadata |
| `/invitation` | Public invitation preview, with acceptance and decline available after sign-in |
| `/settings/security` | MFA, recovery codes, password, session management and revocation, additional verification |
| `/settings/privacy` | Server-side export of user personal data |
| `/settings`, `/settings/appearance` | Theme, language, sizes, spacing, motion and shadows are available without signing in |
| `/settings/navigation`, `/settings/bottom-nav`, `/settings/shortcuts` | Navigation, bottom bar and keyboard shortcuts |
| `/settings/developer` | Redirect to `/admin/accounts` with the destination’s access checks |
| `/workspace`, `/modules` | Overview and available modules for the selected organization |
| `/search` | Global search across accessible Core workspace data with the query and filters in the URL |
| `/drive`, `/trash`, `/notifications-center` | Drive, trash and the notification center each check access separately |
| `/chat`, `/chat/:id` | Shared messenger and selected room |
| `/activities`, `/activities/modules` | Activity catalog and organization module settings |
| `/activities/studio`, `/activities/studio/:activityId` | Create and edit an activity |
| `/activities/:activityId/run`, `/activities/attempts/:attemptId` | Start an activity or open a specific attempt |
| `/activities/mafia`, `/activities/mafia/:gameId` | Mafia rooms and a specific game |
| `/__dev/components` | Component gallery in development and test builds. It shows a filterable table above the grid, one expanded record at a time on phones and a carousel below the grid |
| `/admin/login` | Sign in with an organization account. The server checks administrative permissions separately. Opening Drive from the account portal continues the current session |
| `/admin/security`, `/admin/security/mfa`, `/admin/security/sessions` | Manage the password, MFA, recovery codes, devices and Core sessions |
| `/admin/security/passkeys`, `/admin/security/identities` | Passkeys and external sign-in methods |
| `/activate`, `/password-reset`, `/mfa-recovery` | Single-use Core email links for activation, password reset and MFA recovery |
| `/admin/forgot-password`, `/admin/mfa-recovery`, `/auth/callback/:provider` | Core recovery requests and callbacks from Google or Telegram |
| `/admin`, `/admin/organizations`, `/admin/persons`, `/admin/accounts`, `/admin/rbac` | Core dashboard, organizations, people, accounts, roles and permissions |
| `/admin/modules`, `/admin/settings`, `/admin/audit` | Core modules, settings and audit log |
| `/admin/superadmin` | Service health and disk capacity for `core.superadmin` |
| `/admin/privacy`, `/admin/privacy/registry/:kind?` | Operator access to privacy requests and registries |
| `/admin/profile`, `/admin/profile/preferences`, `/admin/profile/consents` | Personal data, account preferences, and consents for the current Core account |
| `/admin/profile/privacy`, `/admin/profile/privacy/:id` | Core requests for yourself or someone you represent, status, deadlines, one-time responses and JSON download |
| `/admin/privacy/requests/:id` | Operators review evidence, apply corrections and track deadlines, restrictions and termination of processing. The operator can issue a response through this page for offline requests |
| `/admin/finance` | This previous address opens `/operator?registry=compensations`. The register requires a finance assignment. External compensation requires MFA and an independent reviewer |
| `/education/login`, `/education/contexts`, `/education/profile` | Sign in to Education, choose a context and manage the profile name and photo |
| `/education/student-activate`, `/parent/activate` | Activate a student or parent invitation |
| `/education`, `/today`, `/more` | `/education` redirects to `/today`. Teachers can find additional tools under `/more` |
| `/calendar`, `/calendar/new`, `/lessons/current`, `/lessons/new` | Schedule, event creation, current lesson and new lesson |
| `/lessons/:id`, `/lessons/:id/edit`, `/lessons/:id/participants`, `/lessons/:id/materials`, `/lessons/:id/results` | Lesson details, editing, participants, materials and results |
| `/people`, `/devices`, `/students/new`, `/students/:id`, `/groups/new` | People and devices, student enrollment and profile, and group creation |
| `/messages`, `/messages/new`, `/messages/:id`, `/notifications`, `/attention` | Teacher messenger, new conversation, selected room, notifications and items requiring attention |
| `/programs`, `/programs/:id`, `/programs/:id/modules/:moduleId` | Curricula and their modules |
| `/materials`, `/materials/upload` | Learning materials and file uploads |
| `/homework`, `/homework/new`, `/homework/:id`, `/homework/submissions/:id` | Homework list, creation, details and submission review |
| `/assessments`, `/assessments/new`, `/assessments/:id/edit` | List, create and edit assessments |
| `/assessments/:id/results`, `/assessments/:id/results/:attemptId` | Assessment results and individual attempt review |
| `/student`, `/student/home`, `/student/schedule`, `/student/diary`, `/student/diary/:id` | `/student` redirects to `/student/home`. Students can open their schedule, diary and lesson details |
| `/student/homework`, `/student/homework/:id`, `/student/documents` | Student homework, submission and documents |
| `/student/activities`, `/student/assessments/:id`, `/student/typing/:code`, `/student/logic/:code` | Exercises, assessment runner, typing and logic practice |
| `/student/progress`, `/student/achievements`, `/student/messages`, `/student/messages/:id`, `/student/notifications` | Student progress, achievements, conversations and notifications |
| `/parent`, `/parent/home`, `/parent/schedule`, `/parent/diary`, `/parent/homework` | `/parent` redirects to `/parent/home`. The schedule, diary and homework refer to the selected child |
| `/parent/progress`, `/parent/messages`, `/parent/notifications` | Child’s progress, parent messages and notifications |
| `/groups/:id`, `/groups/:id/attendance`, `/groups/:id/journal`, `/groups/:id/activities` | Tabs retain the group header. On phones the attendance view lists participants in the selected lesson and the journal lists lessons with expandable results. Wide screens also offer a table |

The journal restores the selected view, filters and page from the URL. On a phone, open a lesson row to see the result, attendance, publication status and comment. CSV export loads the selected period page by page with the same filters and shows how many lessons are ready. It stops when cancelled or when you leave the page. If any page fails, no file is created. On desktop, attendance headers include the date and time to distinguish lessons with the same name. If a save returns an uncertain result, the client checks the server state before another write.

## Demonstration data

Create demo plans, users and accounts only in a disposable project with a verified test profile. See [setup and commands](../operations/EMAIL_PREVIEW.en.md).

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

The catalog compares the selected plan with the published `scale` plan by default. When `scale` is selected or unavailable, the client chooses another available plan. The URL preserves manual selections. The public catalog hides internal version numbers.

Organization accounts use `/api/auth/login` with MFA where enabled. Personal sign-in uses a one-time code and `/api/auth/workspace-login`. Both flows receive permissions from `/api/auth/me`. [Console](../operations/ADMIN_CONSOLE.en.md) pages load on demand. Refocusing a tab refreshes permissions and organization membership. The session generation scopes caches and requests. Switching users clears local state and discards late responses.

During external account recovery the browser saves a one-time marker in `sessionStorage` with a hash of the state, the provider, purpose, expiry and non-secret client ID. After checking the state, it can reuse this ID to match the server-side sign-in or recovery request. It consumes the marker and clears the code and state from the URL. A normal new page gets a new ID. The OAuth test transport is available only in the isolated Core test environment. Real Google and Telegram sign-in requires separate credentials and redirect checks.

The billing page restores the billing profile, draft and pending documents, history and any open plan change from `/api/control/accounts/{accountId}/billing-state`. Requests are scoped to the session, account and current operation. An unpaid first subscription may have no period yet. The page shows a dash in that case. Disabling auto-renewal preserves the paid period. Immediate cancellation ends access. Refunds are a separate operation.

The invitation page reads `#token=…`, removes it from the URL and keeps the token in memory. The read-only public preview can load while the browser restores the session. Opening a different invitation cancels the previous preview. The password reset page reads `?token=…`, keeps it out of browser storage and removes it from the URL after a successful reset. Reset and resend responses do not disclose whether an account exists. The UI hides unavailable actions. The server checks permissions again on every change.

The client discards late responses after sign-out or an account switch using the session generation and request IDs. A 401 triggers a shared token refresh and at most one retry. The client distinguishes session expiry from temporary network errors. For sensitive operations, `useSensitiveAction` resumes the action after the required MFA or recent authentication check.

Core and Commercial display one-time recovery codes through `AppRecoveryCodes`. The component confirms copying and explains how to copy codes manually when the browser denies clipboard access.

`shared/browser` handles browser download handoff and clipboard writes. The module that obtains a file validates signed URLs and permissions. The owner revokes a sensitive export's temporary URL when the export closes or the session changes.

## Design and local resources

[design-tokens.json](../../apps/frontend/design/design-tokens.json) defines the design tokens. Run `npm run generate:tokens` to regenerate `src/shared/styles/tokens.css` with `scripts/generate-tokens.mjs`. Keep edits in the source file. `theme.css` maps tokens to the light and dark themes. Appearance settings control the system theme and custom palette. The [mobile SVG](../../apps/frontend/design/мобайл.svg) is a design reference and stays outside the application bundle.

Use `--space-*`, `--gap-*` and `--pad-*` for spacing that follows the density and spacing preferences. Pages and shells use `--pad-page-mobile-horizontal`, `--pad-page-mobile-vertical`, `--pad-page-tablet` and `--pad-page-desktop` for outer padding. Use `--control-h-*` and `--pad-button-*` for control dimensions so density applies only once.

**Icons.** `npm run generate:icons` creates a sprite from selected Solar Linear icons in `src/shared/Solar icons/`. `AppIcon` references symbols with `<use href="local-sprite.svg#symbol">`. Vite includes a hash in the sprite filename. Named exports keep the component types available for dynamic rendering. Icons inherit `currentColor`. Hide decorative icons from screen readers and give each action a localized accessible name. Chat reactions use Solar icons with the existing API keys. CI runs `check:icons` to detect external resources, system emoji and SVG icons outside the sprite. Charts, progress indicators and QR codes use separate SVGs. This check excludes user content and tests.

`npm run verify:catalog` checks responsive cards, navigation to item details and same-origin sprite and font loading on the catalog, comparison, settings and sign-in pages. Set `BASE_URL` to check a local build.

To add a Solar Linear icon, select a 24×24 SVG, map its symbol name to the source path in `scripts/generate-icons.mjs` and add a typed export in `src/shared/ui/icons/index.ts`. Run `npm run generate:icons` and `npm run check:icons`. The check compares selected sources, named exports and the sprite contents. See the [documentation for `<use>`](https://developer.mozilla.org/en-US/docs/Web/SVG/Reference/Element/use).

For compact actions, use `AppButton` with `icon` and a localized `label`, or pass an icon through the `AppIconButton` slot and supply the same `label`. The label provides an accessible name and a tooltip. For custom buttons and links, set `aria-label` and `v-tooltip="true"`. Keep visible text on primary form actions, choices and confirmations.

`AppButton` defines the button styles and behavior. It supports `primary`, `secondary`, `soft`, `ghost`, `text` and `danger`, sizes `xs`–`l`, and the `loading`, `disabled`, `block` and `icon` props. `to` renders a `RouterLink` and `href` renders an anchor. Disabled links have `aria-disabled` and block navigation. `AppIconButton` supports both link modes and requires a `label`. The default touch target is at least 44 px high. For compact actions in rows or toolbars, use `AppButton size="s" touch-target="compact"`. `AppCheckbox size="s"` retains the clickable label and keyboard focus.

Set `as` on `AppCard` to `div`, `article`, `section`, `aside`, `form`, `li`, `figure` or `details` to preserve the element semantics. Use `padding` for spacing. `AppInput` with `multiline` and `rows` keeps the label, hint, error, `name` and native form reset. `autoGrow` and `maxRows` let a message field grow up to a limit. Use `AppCheckbox` with `hideLabel` for an accessible name in grids and tables. `AppFileDropzone` shows a retry button after a network error. Education and Chat use the shared controls. Keep only the layout specific to each feature in local styles.

Use `AppItemList` for short lists. Set `ordered` for an ordered list and `flush` for rows with separators inside a single card. `AppProgress` displays learning progress, device synchronization, and file transfers. Supply an accessible label and pass the current and maximum values in the same units shown on screen. Set `value` to `null` when the amount of work is unknown.

Use `AppMetricGrid` and `AppMetricCard` for metrics. Pass a localized label, formatted values and actions. Show a separate value for each currency. `AppBarChart` displays horizontal, vertical and stacked bars on a shared scale. `AppTimeSeries` supports one or two series and an accessible data list. `AppCapacityMeter` shows quota usage, including exhausted quotas and a ring view. Each module loads its data, checks permissions and calculates metrics and monetary amounts.

`AppCard` uses the `stacked` prop to lay out content vertically with shared spacing. Inline notices use `.app-notice` with a modifier for information, success, warning, or error. Use `.app-notice--flush` when the surrounding layout controls spacing between blocks.

`AppFileDropzone` displays every selected file in a square `AppFilePreview` card. The same component renders attachment and Drive thumbnails. Images and video frames fit inside the card, and long filenames end in an ellipsis. Audio uses embedded ID3v2 or FLAC artwork when available. Files without a preview display a file-type icon. Temporary URLs are released when a file is removed, when the upload completes, or when the user leaves the page.

`AppTabs` manages focus for local tabs and tracks active links. `AppPagination` reserves space for the displayed range and page size to keep buttons in place when numbers change. When controls wrap, the toolbar animates the change unless motion is disabled. `AppPaginationPosition` opens the shared dialog when the total exceeds one page. The arrows adjust the page number locally. Enter or **Go** confirms a valid page. With at least three pages, the first and last page buttons navigate immediately. Cursor-based lists and lists with unknown totals omit arbitrary page numbers. `AppDataTable` handles borders, scrolling and responsive layouts for tables and matrices. `AppTableToolbar` shares the pagination controls across Core, Education and Commercial. `AppSearchField` includes search, a clear button and an accessible label. `AppProgress` shows progress and `AppRadioGroup` manages layout, focus and single selection.

The `segmented` variant for `AppRadioGroup` is designed for short mutually exclusive settings. It uses native radio buttons and one movable indicator. The radii of the components are taken from tokens and changed via the overall slider 'Radius of angles' in external appearance settings.

Tooltips open on hover and keyboard focus. Pointer events pass through them. When the pointer leaves the trigger, the tooltip closes if the trigger lacks keyboard focus. `Escape` also closes the tooltip. Reduced motion disables the dismissal animation. A regular tooltip prefers the space below, and the collapsed sidebar prefers the right side. Tooltips shift or flip at viewport edges and reposition on scroll and resize.

`AppMenu` shows a shortcut after 500 ms of hover or keyboard focus. For remappable commands, supply `shortcutAction`. The menu reads the platform-specific binding from the shared registry and respects **Show shortcuts in menus**.

**Fonts.** `fonts.css` connects local Inter variable 100–900 and Space Mono 400/700 in WOFF2. Roboto loads from local variable TTF files in regular and italic styles. Inter is used for the main text, Space Mono for codes/IDs. No Google Fonts or external dependencies. [notifications](../../apps/frontend/public/third-party-notices.txt) and original OFLs are provided in `public/licenses`.

**Typography.** At an effective scale of 1, `base.css` uses 13/18 px for body text below 768 px and 13/19 px from 768 px up. H1/H2/H3 use 19/25, 17/22 and 15/20 px on narrow screens and 22/28, 18/24 and 16/22 px on wide screens, all at weight 600. Each pair gives font size and line height. `appearance.css` multiplies the user scale by 0.96 at widths up to 479 px, 0.93 up to 399 px or 0.90 up to 359 px. Use the complete `--type-*` role from `typography.css`, including weight and letter spacing. `AppInput` uses the body size for M and 14/20 px for L before scaling. `class` and `style` apply to its wrapper. Field attributes and input handlers go to the native control.

## Appearance and motion

On wide screens, `AppSettingsPage` keeps the section list on the left. The fixed-width panel on the right scrolls independently and browser history restores its scroll position. `/settings` opens the first section and direct links open the selected section. Moving down the list brings the next panel in from below. Moving up brings it in from above. On phones, `/settings` opens the list and each section provides a back button and horizontal navigation. The shortcut recorder displays errors in the same bar as hints to keep the settings row height stable.

`AppSettingsSwitchRow` uses a shared row height and a help button. **Appearance** contains **Ruled lines in notes** and **Reduce transparency**. **Keyboard shortcuts** controls the recording hint. Errors remain visible. In **Navigation and hints**, users can turn off swipes and still switch sections by tapping them. The browser stores these preferences. Workspace restrictions on transparency still apply.

`shared/styles/theme.css` connects components to semantic tokens. Use `--surface`, `--card`, and `--overlay-surface` for fills, `--text-1` for body text, and `--border` for borders. Use `--accent-text` for accented labels and icons on these surfaces. The palette adjusts this color for contrast. Primary buttons use `--accent`, `--accent-hover`, and `--accent-pressed` for fills and `--on-accent` for their text. Semantic states use their own pairs, such as `--danger-soft` and `--danger-text`.

`app/theme/palette.ts` sets custom colors on the root element. **Full palette** uses one hue for the interface. **Accent + background** uses two colors and adjusts their lightness for the active theme. Button contrast accounts for normal, hover and pressed states. See the [user guide](../USER_GUIDE.en.md#language-theme-and-colors).

`app/appearance` owns validated settings and root CSS variables. `platform.appearance.v1` stores appearance preferences only. Changes apply immediately, sync across tabs and persist across reloads. The palette list supports scrolling and search. Hovering previews a palette. Clicking, tapping or choosing it with the keyboard saves the selection. If browser storage is unavailable, the current tab keeps the changes and warns that it cannot save them.

The “Balanced”, “Compact” and “Easy reading” presets adjust size and spacing while preserving the theme and effects. Undo keeps up to 20 changes in memory. A continuous drag counts as one change. You can undo both a full reset and a single slider reset. A change from another tab clears the old undo history. The “Contrast”, “Text and corners”, “Spacing and buttons” and “Animation settings” groups start collapsed. The interface reflects changes immediately.

A heading that repeats the navigation label can be visually hidden while remaining available to assistive technology. Question mark buttons in headings, sections and settings rows show optional help on hover, focus or tap. Warnings, errors and required instructions remain visible.

When scrolling through the list, the current color does not change. The preview is updated after stopping the scroll, if the pointer remains over the option.

`shared/navigation/shortcuts.ts` defines the shared keyboard shortcut registry. Users can record new combinations or restore defaults in `/settings/shortcuts`. Labels, context menus and handlers read the same values. System and browser shortcuts take precedence. Spotlight shows matching pages and commands immediately. It searches protected resources through the existing API in the active organization.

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

The shared CSS scale applies the user’s text size preference even when the base size decreases below a viewport width of 480 px. Touch controls are at least 44 px tall. If a bottom navigation label does not fit, the icon and accessible name remain available. The week view of `AppCalendarGrid` has seven equal columns and a separate calendar button. Dates support keyboard navigation.

`app/theme/palette.ts` selects text, link and focus outline colors for the background that gives each the lowest contrast. It checks standard, raised, tinted and hovered surfaces. Components use shared color tokens.

`shared/styles/appearance.css` defines `--motion-*-duration`, easing functions and `--theme-transition`. During a [view transition](https://developer.mozilla.org/en-US/docs/Web/API/Document/startViewTransition), the browser blends snapshots of the previous and new themes and nested color transitions are disabled. A new choice cancels any transition in progress. Browsers without this API apply the theme in one step. The device’s [reduced motion preference](https://developer.mozilla.org/en-US/docs/Web/CSS/Reference/At-rules/@media/prefers-reduced-motion) overrides the application setting.

## Dropdown and context menu

Each `MenuItem` in [`AppMenu`](../../apps/frontend/src/shared/ui/menus/AppMenu.vue) has an ID unique across the tree and a plain text label. Items can specify an icon, a description, a keyboard shortcut, selection and disabled states, and children. Local search includes the section path of each matching leaf. Children inherit a disabled parent’s state. The menu emits `select` for actions. For a leaf with `to`, it also resolves the link through Vue Router, marks the active destination and handles same-tab navigation. The caller supplies the data and handles HTTP requests.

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

`node --test scripts/architecture-boundaries.test.mjs` runs in CI as part of `node --test scripts/*.test.mjs`. It detects static import cycles in the SPA, checks that `shared/ui` stays independent of `core` and `modules`, and rejects static feature imports from `core`. Files longer than 800 lines trigger a review warning. Length alone does not fail the build.

Vitest checks components and modules without a database. `verify-responsive.mjs` covers public pages and route guards at 320–3440 CSS px, including portrait, landscape and short viewports. It checks themes, keyboard use, Russian text, overflow, duplicate DOM IDs, broken images and accessible names. `verify-responsive-navigation.mjs` covers the header, bottom navigation, active item, mobile menu, scroll locking, resize without reload, position restoration and touch targets. Signed-in scenarios have separate tests. `verify-appearance.mjs` checks CSS variables, storage, reduced motion, theme and dimensions against a production preview so development tools do not write to local storage. `verify-menus.mjs` covers search, focus, keyboard use, submenus, mobile back navigation, screen edges, modality and context menus. CI also runs `check:styles` to catch undefined variables even with fallbacks, custom durations and missing theme transitions. `token-contract.test.mjs` verifies generator output, single application of density and spacing, and duplicate declarations.

`npm run verify:typography` checks computed typography, overflow, a single `main` and `h1`, and the absence of duplicate workspace headers and sidebars. The cases are compared with every named route in the running Vue Router. The Core and Commercial matrix covers 320–1440 CSS px, RU/EN, light and dark themes, and 100/140% text. CI separately builds with `VITE_EDUCATION_ENABLED=1` and runs `npm run verify:typography -- --education-only`; this mode requires Education to be enabled and checks teacher, student, and parent routes at 320/1440 CSS px with scaled text and light, dark, and custom palettes. Checks cover shell persistence during navigation, calendars, assessments, Typing Arena records, documents, Classroom, and accessible control names. Safe HTTP fixtures cover populated, empty, and error states. The server lifecycle is covered by the separate `test:e2e:education` matrix. CI screenshots and JSON are stored in the Git-ignored `screenshots/` directory.

`verify-ux.mjs` covers cancellation, appearance options, exact increments, 30 menu cycles and 10 dialog cycles. The number of global event listeners must return to its initial value. Playwright timings include automation overhead. Component examples at `/__dev/components` are available in development and the optimized CI build with `--mode test`. Production builds omit that route. `verify-accessibility.mjs` runs axe-core with WCAG 2.0 and 2.1 A/AA tags on public pages, sign-in, settings, cascading menus, dialogs and mobile layouts in both themes. End-to-end tests cover authenticated pages, including MFA setup with a QR code. Combine this coverage with keyboard checks and visual review. Read about the [limits of automation](https://playwright.dev/docs/accessibility-testing).

`AppMediaCarousel` accepts an `items` array of `ViewerFile` objects and an optional `v-model` for the current slide ID. The `change` event returns the file and its position. Galleries can mix photos and videos, and use `MediaPlayer` for video. Configure `arrows`, `swipe`, `counter`, `thumbnails`, `zoom`, `fullscreen`, `hide-controls`, `loop`, and `slideshow` separately. The embedded carousel uses browser fullscreen or a shared `AppDialog`. Inside an existing dialog, `host-fullscreen` and `v-model:expanded` let it expand without opening a second dialog. Drive, chat, and documents all use the same carousel through the shared preview.

Horizontal gestures move neighboring photos along with the active slide. A short or canceled swipe snaps back. Gestures inside the carousel do not switch pages. Flip photos horizontally or zoom with a pinch, double-click, Ctrl + wheel, or Alt + wheel. Normal scrolling is untouched. Start the slideshow explicitly to advance photos every 5 seconds. It stops at the end unless `loop` is enabled, on video, on manual interaction, or when the tab is hidden. A single file does not show a counter, thumbnails, or slide navigation.

`load-commercial.mjs` verifies isolation before seeding data. It alternates four GET requests in one session, checking JSON for a published catalog with at least three synthetic plans, prices and features, the current user, a nonempty account list and the active session. Each profile limits concurrency and stage duration. Transport, HTTP status and contract errors are counted separately without automatic retries. Empty and undersized stages fail. CI runs `smoke`. The `standard` and `stress` profiles are available locally. Production capacity estimates require representative data, infrastructure and agreed service objectives.

The browser job starts isolated PostgreSQL, Commercial, Mailpit, the outbox worker, Vite and Chromium. `e2e-account-workspace.mjs` and `e2e-invitation-lifecycle.mjs` exercise accounts, billing, usage, analytics, audit, export, invitations, MFA and membership. Accessibility checks for signed-in users cover the security center, MFA setup, recovery codes and second-factor verification. Mobile menu checks cover synchronized movement of the header, page and bottom navigation, scroll locking, Escape, focus restoration and closing the menu after navigation.

`e2e-auth-recovery.mjs` checks a self-service resend after reload, replacement of a verification token, delivery of the reset email, opening a new tab, single use, invalid and missing tokens and URL cleanup. The isolation check requires a fresh nonce confirmed by the server. CI resets the disposable Commercial schema between browser flows so previous requests cannot consume another scenario’s rate limit.

The proxy uses `http.Agent({ keepAlive: false })` without `Connection: close`, which caused ECONNRESET on the fast Core. The proxy transport error gives 502; the client repeats **one idempotent GET** after the network error/502. Server 5xx and POST do not repeat. Working databases are not used; resources are deleted after the task.

### Checkboxes, switches, and ranges

`AppCheckbox` and `AppSwitch` in `shared/ui/fields` accept a Boolean `v-model`, required `id` and `label`, a description, a disabled state and a name. The checkbox also supports `indeterminate`, `required` and `value`. Native inputs support Space, Tab, label clicks and form submission. Manage the indeterminate state separately. The label provides the accessible name and `aria-describedby` includes the tooltip.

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

`verify:core-profile` checks responsive layouts and accessibility with mocked HTTP responses and axe. `test:e2e:core-profile` uses a disposable Core, PostgreSQL and Redis stack to check persistence across sign-out and sign-in and concurrent PATCH requests.

### Core passkeys and external accounts

`AdminPasskeysView` and `AdminIdentitiesView` are tabs in `/admin/security` available to any Core session. `shared/api/core/credentials.ts` defines the API data and methods. `shared/webauthn.ts` converts base64url options to `ArrayBuffer` values and serializes responses to JSON. Serialization and cancellation follow [WebAuthn Level 3](https://www.w3.org/TR/webauthn-3/). User verification is required. The server verifies the relying party, origin, challenge, session, client, signature and counter. The private key remains on the authenticator.

Passkey sign-in uses `adminAuthStore.accept` and continues to the same MFA or password change forms when required. Core, Education and Commercial share the MFA input and keep their own session rules. The form submits a six-digit authenticator code once when complete. Recovery codes require a button press. Confirmation appears only after the server responds. An `AbortSignal` scopes the system prompt to the active operation. Cancellation, navigation, sign-out or a new attempt invalidates a late result. Core checks the current password via `/api/auth/me/security-confirmation` or uses a recent sign-in for passwordless accounts. The server binds confirmation to the session and credential version. Sensitive operations still enforce MFA. Expired confirmation blocks changes. Removing the last sign-in method returns 409. A passkey label may be `null`. The edit form allows up to 160 characters.

`auth/externalLink.ts` opens a popup on the user’s click and clears `opener`. It writes a single-use OAuth marker to the popup’s `sessionStorage` with a state hash, provider, expiry, purpose and client ID. The callback cleans the URL, consumes the marker and returns the code through a `BroadcastChannel` named using a SHA-256 digest of the state. Core session storage never receives the OAuth code or tokens.

The original tab completes linking with its own Core session only if the provider and state match. The popup does not reuse the tab ID. Cancellation, component unmount or a session generation change closes the channel and popup. The flow ignores late callbacks and handles blocked popups, timeouts, provider cancellation, ownership conflicts, incomplete discovery and removal of the last external identity. A token refresh in the same session is supported.

On narrow screens the tab bar scrolls horizontally, keeping the active tab visible without moving the page. Forms share dialogs, buttons, fields and CSS tokens. Messages react to Russian and English language changes. CI runs `verify:core-credentials` with mocked responses, axe, responsive layouts and a virtual authenticator. `test:e2e:core-credentials` uses an isolated server, a virtual authenticator, synthetic OIDC and PostgreSQL checks. It signs in again and sends 100 authenticated reads at concurrency 20.

## Core personal data self-service

Users can open `/admin/profile/privacy` and `/admin/profile/privacy/:id` without operator permissions. The [API client](../../apps/frontend/src/shared/api/core/privacy.ts) validates responses for eight request types, including requests submitted by representatives. The [store](../../apps/frontend/src/core/admin/privacyRequestsStore.ts) loads metadata in pages of 25, deduplicates rows by ID and compares `pagination.offset` plus the returned item count with `pagination.total`. It discards stale responses when the request or session changes. A failed next page preserves the current rows and retry offset.

Users can act for themselves or choose an active, verified and unrevoked authorization to represent another person. The server limits available actions to its scope. The form has no global person search and reveals neither evidence nor supporting links. Erasure and termination of processing require confirmation. If submission may have succeeded, check the list before trying again. The form never automatically resubmits the POST. Permission to submit alone allows a receipt but does not guarantee access to the request.

The server supplies statuses, deadlines and overdue flags. It issues personal data or processing information only for a request `in_progress`, rechecks authorization and completes the request. This GET changes state on success. `coreAdminHttp.document` preserves the raw response and disables automatic retries on transient errors. The shared token refresh still handles 401. Metadata reads and submission time out after 15 seconds and issuance after 60 seconds. A timeout does not create another request. The access hint waits until loading finishes.

`AppJsonResponseDialog` accepts an optional description and an action slot. It formats the preview and preserves the exact response bytes for download. The client checks the subject and schema before showing the document. The component holds the document in memory through metadata refresh errors, releases the blob URL and clears the document on navigation or sign-out. Reloading a completed request does not reissue the document.

`verify:core-privacy` checks substitutions, adaptability/axe, rights, errors, duplicates, uncertainty, and timeouts. `test:e2e:core-privacy` is a real protected Core/PostgreSQL/Redis, with four own/presentational outputs, SHA256/database size, authority review, isolation and pagination/load. Only operator-visible information that is exposed is synthetic: `CORE_PRIVACY_BROWSER_FIXTURE=1` requires a test environment, separate DB/Redis and proof of isolation; unsafe is prohibited. Production organizations, address and goals are configured separately; incompleteness blocks. [Contract](../../contracts/openapi/core-privacy.yaml).

## Personal data operator requests and presence

`AdminPrivacyView` uses typed `PrivacyOperatorRequests` instead of a general table. The delete restrictions and additional actions tabs are typed. The server filters status, type, overdue and pages 25, not just loaded data. It is discarded later; an error in continuation preserves the previous state. Reading and management are separate; people/contact details require `core.persons.read` separately, a full off-page request is not available.

[Operator adapter](../../apps/frontend/src/shared/api/core/privacyOperator.ts) preserves the actual camelCase fields of the request and the snake_case fields of the block. `requests/options` only provides goal codes. The human correction is related to the request subject; contact and resource limitation are only related to its contacts. Several fields are sent together; null/logical value does not become an empty string. External requests require actual identity verification and existing reference evidence. Browser ISO dates are normalized to seconds, otherwise 422.

There is no manual transition to the final state. The confirmation triggers a correction period; correction, issuance, and termination are handled by server-side execution services. Extension is only one, calculated by the server. Deletion applies to the selected record. Termination allows partial completion or failure due to incomplete registries; data is not deleted, failure is not replaced by success.

DTO has a nullable `intakeChannel`; operator output is only for offline submissions. Without a field, the button is hidden during incremental updates. Yii `Route::defaults` converts scalars to strings: the previous `operator === true` did not work. Server-side string mode `intake` is applied with preserved permissions and subject/channel checks. Preview/download use the original transmission, one-time only, without session lifetime as self-service.

The [presence store](../../apps/frontend/src/core/admin/presenceStore.ts) sends heartbeats only for an active human Core session with a saved `show_online_status=true` preference while the page is visible and the browser is online. It schedules the next request 30 seconds after an `online` response. Requests time out after 10 seconds. An error or `unknown` state delays the next heartbeat by 60 seconds, then 120 seconds on subsequent failures. Requests never overlap. Hiding the page, going offline, unmounting the component, disabling the preference or changing sessions cancels the timer and request. Late results cannot change the next session. The server TTL is 90 seconds. A temporary `X-Client-Instance-ID` held in page memory identifies the matching entry on heartbeat and logout. `PresenceVisibilityPolicy` and module relationships govern visibility.

For local HTTPS, Vite selects HTTP/1.1 through [Node’s ALPNCallback](https://nodejs.org/api/tls.html#tlscreateserveroptions-secureconnectionlistener) to prevent requests from stalling in the development proxy. Only isolated test contexts accept self-signed certificates. The cross-browser test retains Chromium’s default HTTP/2 support.

## Core configuration: modules, values, and publishing

`/admin/modules` uses the shared table with search, pagination and row actions. Both enabling and disabling a module require confirmation. `/admin/settings` displays system settings, feature flags and the public configuration. Before editing or deleting a record, the client reads the current value by key or code. The [API contract](../../contracts/openapi/core-configuration.yaml) covers 17 configuration operations and a separate disk diagnostics endpoint.

`ConfigCollectionPanel` lists settings, flags and the public configuration. `ConfigValueEditor` handles scalars, objects and arrays recursively. It preserves `false`, `0` and `null`, validates numbers and property names, rejects duplicate keys and limits the serialized value to 16 KiB. Module settings have no `isPublic` field. Publishing a system setting requires separate confirmation. The preview requests public values without cookies or a bearer token and displays them without applying them to the application. Both the server and the [client](../../apps/frontend/src/shared/api/core/configuration.ts) reject keys that resemble secrets.

Feature flags have an optional module, an on/off switch, a rollout percentage from 0 to 100 and a configuration object. Without module read access, the form preserves the current module code and skips the module list request. The server determines whether a feature is available. The version is metadata. The API provides no per-key business schema.

`useConfigCollection` discards rows, forms and pending responses when the Core session changes. A list request that returns `401`, `403` or `404` clears the rows. A `503` preserves them and blocks editing until a successful refresh. If the outcome of a write is unknown, reload the list before trying again, even if the dialog has closed. Reading and managing settings require separate permissions.

CI runs `verify-core-configuration.mjs` with simulated HTTP responses to check responsive layouts, accessibility with axe, both languages, read-only access and lost write responses. `e2e-core-configuration.mjs` signs in an operator with MFA in a disposable Core, PostgreSQL and Redis environment. It checks public and private settings, module changes, feature flags, access restrictions and the saved records in PostgreSQL.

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

The recurring billing browser scenario uses a real scheduler, HTTP, PostgreSQL, SMTP, MFA and a synthetic external payment transport. Only `compose.billing-clock.yaml` selects the test clock images. PHP and PostgreSQL share a read-only time offset file. The console uses the same guarded entry point. Production mode, an unexpected database or a missing isolation check or nonce blocks startup. The standard production images and Compose configuration expose neither a clock offset nor an HTTP clock API.

Before downloading, the test pauses its two containers, changes the file, and resumes. Node time and monotonic timers are real. This does not prove real passage of time: libfaketime intercepts calendar time, not all internal timers PostgreSQL/Go. [Description of libfaketime](https://github.com/wolfcw/libfaketime).
