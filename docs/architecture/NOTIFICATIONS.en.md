# Platform notifications

[Русский](NOTIFICATIONS.md) · English

The Notifications module owns the `notifications` schema and provides `NotificationsService` to Core and other modules. It creates a record in `notifications.items`, applies receiver server settings, publishes a Realtime event, and sets transport tasks. The application uses `/api/notifications` for history, counter, settings, bulk actions, and Push subscription management. In the family room `X-Platform-Student` it selects a separate audience after verifying the existing connection with the child and processing constraints. [OpenAPI](../../contracts/openapi/notifications.yaml)

Canonical types and categories are described in `NotificationTypeRegistry`: `message`, `homework`, `assessment`, `activity`, `schedule`, `family`, `security`, `system`, `storage`, `media`, `devices`, `billing`, `general`. A new type is added to the registry, without creating a separate delivery infrastructure. An unknown category is replaced by a type category, so the controller cannot invent a random category.

The Notifications module owns the inbox tables. Producers call `NotificationsService::notify` or `notifyBatch` with the organization, one or more recipients, and a `NotificationRequest`. It carries the content, audience constraints, resource and event key. Only single deliveries of completed family activation events may specify a historical timestamp.

## HTTP API

All paths in the table begin with `/api/notifications`. The receiver and scope are determined on the server. [Full contract](../../contracts/openapi/notifications.yaml)

| Path method and suffix | Purpose |
| --- | --- |
| `GET` without suffix | History with filters and pagination |
| `GET /summary` | Counters |
| `POST /{id}/read`, `POST /read-all`, `POST /bulk-read` | Read one record, all or marked |
| `POST /bulk-archive` | Archive selected records |
| `GET, PUT /preferences` | Category and channel settings |
| `GET, PUT /delivery-settings` | Silent hours, time zone, and delivery parameters |
| `GET /push-status` | Web Push accessibility and subscription status |
| `GET, POST /push-subscriptions`, `DELETE /push-subscriptions/{id}` | View, register, or cancel device subscription |
| `GET /push-click/{id}` | Allow targeted route by token in Push |
| `GET /billing-recipients/{organizationId}` | Read your recipient address and nomination status in the current installation |
| `PUT, DELETE /billing-recipients/{organizationId}/{bindingId}` | Confirm or cancel receipt of Commercial notifications |

Short messages about action results are displayed globally via `AppToast` through `useToast`. Copying and successful deletion are not recorded in the inbox through this mechanism. Pop-up display of incoming Realtime notifications uses the same component and depends on `displayToasts`. The cancellation of a Workspace action uses the same lower area, preserving its duration and status request.

## Recipients and policy

Recipients need an active profile, an active account with `notifications.use` and current organization membership. The inbox, unread count and saved Web Push links check the same account. Message notifications also require access to the room and the message.

When `notifications` is disabled, the inbox, settings and Web Push links return `404 module_unavailable`. No new items are created. Web Push delivery and billing event imports pause without advancing the import cursor. Once the module is enabled again, history and pending deliveries are subject to fresh access checks. Chat remains available. Core Auth sends transactional security emails independently of the notification center.

Security notifications are not disabled via settings. Custom categories apply server-side settings for in-app, Realtime, Web Push, email, and sound. Category settings are stored in `notifications.preferences`, silent hours and vibrations parameters are stored in `notifications.delivery_settings`. Settings are published in Realtime, so tabs and devices see the change without restarting. Sound plays only through the active tab via the common controller, considering browser autoplay limitations.

## Grouping and deduplication

`event_key` protects against duplicate processing of a business event. Messages use message key and room group, tasks use assignment key, evaluations use review check. Grouping considers recipient, category, source, and business entity; different organizations never mix together. Duplicate delivery of Outbox event does not create a second notification or send a duplicate Push.

## History and counters

History, read state, and archive live in PostgreSQL. The header button opens a compact list of the last five notifications. All Notifications uses `AppDataTable` with the shared search toolbar, pagination, filters, and scrollbar. The server searches titles, body text, and localized event labels before paginating the results. Family history searches localized event labels. The Select button reveals checkboxes and bulk actions. Delivery settings are available above the table. Both views share the API, notification content and action components, and `useNotifications` state. Realtime events carry the unread count and are scoped to the account and family. After reconnection, the page refreshes its state from the server. Delivery to the browser Push Service does not mark a notification as read.

`NotificationsCenterView.vue` assembles the notification center. `useNotificationInbox.ts` manages pagination, filters, and bulk actions. `usePushSubscription.ts` handles permissions and devices, while `useNotificationPreferences.ts` manages delivery settings. The table and compact list both use `NotificationItemContent.vue` and `NotificationItemActions.vue`.

`notificationTarget` opens the current section’s chat and passes `messageId` to locate the message. Without Education, personal notifications open `/chat/{roomId}`. The client hides the link for an unavailable resource, a different child or a missing family route.

The server checks access with the resource owner before displaying a link or sending Web Push or email. For example, the linked student can open a document, while the authorized device owner can see technical session details. For records retained with `resourceAvailable=false`, the server hides the text, event details and link. Search excludes hidden text before counting or paging. A saved push link to an unavailable resource returns `404`.

For `activity_assigned`, the server checks `resourceId` against the current assignment through `ActivityAccess` before counting or paging, when changing read status and before sending push or email. Losing access hides the stored record from the recipient. Even for a room assignment, `resourcePath` opens `/activities/{activityId}/run?assignmentId={assignmentId}` and `roomId` stays null.

## Web Push

The server and scheduler need `WEB_PUSH_ENABLED=1`, `WEB_PUSH_VAPID_SUBJECT`, `WEB_PUSH_VAPID_PUBLIC_KEY`, `WEB_PUSH_VAPID_PRIVATE_KEY`, and a precise list `WEB_PUSH_ALLOWED_HOSTS`. The secret key is transmitted through the environment secret. VAPID is verified when the handler starts; if keys are missing, Push is honestly shown as unconfigured. The browser is subscribed only upon user action in a protected context. On iOS and iPadOS, Web Push works for a home screen web application with system support. [WebKit](https://webkit.org/blog/13878/web-push-for-web-apps-on-ios-and-ipados/)

A pair of VAPID is created once by a trusted tool Minishlink/WebPush and stored in a secret repository; the container does not generate it upon restart. The public key is passed to the browser, while the secret remains only on the backend. During rotation, the client compares `applicationServerKey`, forms a new subscription, and registers it again; until a new subscription is established, delivery to the old device ends with a transport error, not a false success.

`WEB_PUSH_PREVIEW` manages the content of the system notification: `generic` (default) does not display user text, `title` adds a header, `full` adds a short text and path. Even in `full` only necessary fields are transmitted, and the payload is size-limited. Secrets, tokens, payment data, and full messages do not go into Push. The click uses an opaque delivery token; Service Worker does not navigate to arbitrary URL from payload.

The queue stores one delivery and subscription at a time. The scheduler rechecks the account, organization, message access, and recipient settings. During quiet hours it shifts deliveries to the specified local time; critical security and urgent notifications are not delayed. Rebooting the handler preserves the queue and expired leases. 404 and 410 responses terminate the subscription. Temporary errors repeat with delay and jitter up to five attempts, `Retry-After` is considered. Permanent errors close the delivery without endless repetitions. Technical delivery logs are cleared by the scheduler after 90 days; user history is not deleted automatically.

Subscriptions are linked to an account, person, and organization; endpoints and keys are not returned to other users. The device list only shows secure metadata, and the cancellation of one subscription does not affect other subscriptions. When leaving the account, the browser cancels server-side subscriptions for the current session until the token is cleared; if the server is unavailable, the browser-based subscription is removed locally. Browser permissions and Service Workers are preserved, so re-enabling it by the same user requires no new system request. The reading status is synchronized between devices via the server, not through a separate subscription.

## Service Worker and PWA

`/platform-web-push.js` — the only canonical Service Worker of the application. It is registered upon application launch, handles `push`, `notificationclick`, `notificationclose`, `message`, and `pushsubscriptionchange`, does not cache private responses, and does not replace Web Push with a WebSocket connection. Older SW versions are compatible with token-based payload; the payload version is verified. The PWA manifest and icons are described in `platform.webmanifest`; the installed application uses the same routes and is updated via the standard Service Worker lifecycle. A full offline mode is not declared: without network, the application displays a honest state, rather than a fake successful operation.

## Realtime

Events `notification.created`, `notification.read`, `notification.unread`, `notifications.updated`, and `notification.settings.updated` proceed through the existing personal channel. The server restricts events to the target account; users cannot subscribe to other users' channels. The client ignores `notification.*` upon organization change and clears the state upon exit. Event re-delivery is deduplicated by event id.

Drive confirms a batch upload once and includes the file count. Processing each file still creates an inbox entry. On success, `notification.created` carries `present=false` so the client refreshes the unread count without another toast or sound. Only a non-family `media` processing failure may carry `kind=media_processing_failed`. The client counts these failures separately from other updates. File names and notification content stay out of these events.

For personal file processing notifications, `GET /api/notifications` may include `fileName` in both the list and grouped items on success or failure. Media looks up current names in one batch per page for files the recipient owns in the current organization. Renames also appear in older entries. Family notifications, inaccessible files and items in the trash omit this field. The notification does not store the name or send it via Realtime, Web Push or email.

## Email

Email headings and system text use the application catalog in the recipient’s language. Lesson, homework and activity names are preserved as authored. An activity result provides numeric `score` and `maxScore` or only `requiresManualReview` while awaiting grading. Billing emails use the amount and currency or the relevant period end date. An email queue failure rolls back to a savepoint and preserves the notification.

Transactional emails and security notifications go through the existing `core.outbox_events` and `EmailService`. Product notifications may be duplicated by an email only when the category is explicitly enabled and `NOTIFICATIONS_EMAIL_LINK_BASE` is set; without a absolute application address, the email channel is honestly disabled in the interface. The template `notifications.alert` has RU/EN HTML and plain-text options, encodes variables, and does not contain secrets. Silent hours for regular notifications do not delay critical recovery emails. Mailpit — a test transport, not a production sender.

## Constraints and usage

Core forms the recipient address from the installation, organization and signed-in account IDs. The address grants no access. When a member opens the panel, Core checks the exact tuple using `POST /api/m2m/billing/recipient/status` with the `entitlements.read` and `usage.write` scopes. Other recipients are never returned. When Commercial is disconnected, the panel reports that billing notifications are disabled.

An owner with recent MFA reads `GET /api/control/accounts/{accountId}/billing-recipients`. Browser assignments include the installation ID from the address and require revoking any previous nomination first. After a remote confirmation, Core keeps the pending status until consent is also saved locally. If remote revocation fails, Core keeps delivery blocked and the recipient can retry.

Actual Web Push delivery depends on browser, OS, system permissions, PWA installation on iOS, and background restrictions in Android. The acceptance of a Push Service message is not a confirmation of display or reading.

Financial events from Control Plane reach the general inbox only after verification by both parties. The owner of a commercial account, after checking MFA, assigns specific Core organization ID and account ID for their deployment. The recipient confirms the connection via the authenticated API Core with active membership and `notifications.use`. Installations and recipients are not matched by email address. [contract Commercial](../../contracts/openapi/control-plane.yaml) and [contract Notifications](../../contracts/openapi/notifications.yaml) are used. During the update, stop old email and push processors. First, update Commercial to allow previous clients to receive empty pages. Restart processing after updating Core, which rejects previously created notifications without attachment.

Core with deployment credential reads M2M-stream `GET /api/m2m/billing/events?recipient_contract=1`. Commercial does not access the Core database. During confirmation, the stream fixes the upper boundary of already completed records, so financial events before this binding are not delivered. The page is read after a short barrier for already started records outbox, otherwise row numbers cannot be used as commit order. Core shifts the cursor of the active binding in one transaction with notification. The check `event_id` does not replace atomicity. Unavailability of Commercial or PostgreSQL does not shift the cursor. Web-inbox and email and push waiting sends verify current consent, owner, account, and membership. Upon rejection, access is terminated, and during temporary unavailable, the record is hidden and sending is repeated with limited normal mechanism. Already sent emails cannot be revoked.

Metrics `platform_notification_push_*` show queue, attempts, and delivered shipments; they do not represent user delivery rate. Diagnostic correlation-identifiers are stored in technical logs, but private payloads, password keys, VAPID private key, and SMTP credentials are not written to logs. Schema: [Notifications DBML](../database/notifications/Notifications_v1.dbml).
