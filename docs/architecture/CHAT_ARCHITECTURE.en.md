# Canonical Chat Engine

[Русский](CHAT_ARCHITECTURE.md) · English

Messenger uses a public application boundary `App\Chat\Application\ChatService`, routes `/api/chat/*`, and tables `chat.*`. `ChatService` is a thin dispatcher without business logic: rooms and membership are managed by `ChatRoomService`, message logging/responses/cursors/backups — `ChatMessageService`, history reading and search — `ChatMessageQueryService`, normalization and message input validation — `ChatMessageComposer`, contacts and organizations — `ChatDiscoveryService`, general access and string loading checks — `ChatAccess`, post-commit publishing — `ChatAfterCommit`. One component `UniversalMessenger` serves working spaces of Core, teachers' and students' rooms, and the family room. A commercial room opens the same Messenger through Core, which verifies the session and membership of the organization. Context screens Education and Commercial transmit `contextType`/`contextId` and permissions, but do not create their own models, API, or messaging storage.

## Contexts and access

The last owner cannot leave or remove themselves. In non-direct rooms the owner chooses an active participant and confirms the transfer via `POST /api/chat/rooms/{id}/transfer-ownership` with `personId`. The former owner becomes a regular member. A sole remaining owner may close the room via `POST /api/chat/rooms/{id}/delete` with `confirmed: true`. This archives the room and revokes access while retaining history for the usual erasure process. Mandatory revocation on relationship changes still applies. Transfers and closures are audited. Rejoining the organization cannot reopen a closed room through the personal archive, search or Realtime.

A transfer on behalf of an unavailable owner requires an open, non-direct room with exactly one owner. Core must confirm that the owner left the organization or that all their human accounts are disabled or archived. A temporary login lock, offline status or hidden profile does not qualify. The recipient must be another active participant who can access the room.

- A designated moderator or room administrator selects the recipient in the member list. The transfer request includes the `ownershipRecoveryVersion` from the room details.
- An active member of the same organization with the `core.admin` or `core.superadmin` role selects the organization in Messenger, opens “Replace an unavailable owner” and enters the exact room and person IDs. `GET /api/chat/rooms/{id}/ownership-recovery` returns only the version. After the administrator reviews and confirms the recipient, the client sends `personId` and the version via `POST` to the same path. This action requires no room membership and grants no access to the conversation, room title or participant list.

An active restriction on processing the owner's data for the room or its education thread blocks recovery even after account deactivation or departure from the organization. Moderators receive no recovery version. Organization administrators get the same `404` as for an unavailable room. If the restriction takes effect after a preview, transfer fails with the generic `409 room_ownership_changed`. The interface discloses neither the owner's identity nor the reason for the restriction.

The server rechecks authorization and owner availability in the transaction. A stale version returns `409` if the owner has changed or become available again. Erasure remains blocked when no authorized person or eligible recipient is available.

Core records `chat.room.ownership_transferred` in the same transaction. The audit event identifies the acting account in `actorAccountId` and the room in `resourceId`. Its `metadata` includes `organizationId`, the previous owner in `previousOwnerPersonId` and the new owner in `personId`. A value of `recovery: true` indicates replacement of an unavailable owner. A value of `false` indicates a transfer by the owner. Older events without this flag do not establish how the transfer took place.

Only `core.superadmin` can read the log through `GET /api/core/audit-events`. During recovery, Chat and Realtime do not publish the hidden owner's ID or the recovery flag. The retention period and legal holds for the `audit` category apply to the entire record.

Creating an organization channel with `includeAllOrgMembers` reads every page of eligible contacts. Creation events are written in batches in the same transaction as the memberships.

Inviting a former participant back restores a regular member role with write access and unarchives the room. A repeated invitation keeps an active participant’s role and preferences. Sending, editing and reacting all check write access while holding the room lock.

When `chat` is disabled, the Chat API returns `404 module_unavailable`. Saved links cannot open a room. The server hides conversations, attachments and message notifications and stops delivering chat events. History is preserved. After the module is enabled again, access depends on current permissions and room membership.

The room has a type `direct`, `group`, `organization`, `support`, or `context`. The domain passes `contextType` and `contextId` and defines allowed participants through `ChatContextPolicyInterface`. The family room passes the identifier of the selected student in all requests for the list, search, and room opening. When canceling guardianship or removing a student from the Education group, membership is canceled through the Chat Engine. Explicitly added participants must have an active membership in the organization and an active profile; this is verified on the server and when creating a room, and when adding a participant.

A person may appear more than once in `/api/chat/contacts`. The selection key for a family conversation consists of `personId`, `contextType=student` and the student’s `contextId`. The `contextName` distinguishes children. A teacher or parent chooses the appropriate row in the common chat. The client sends `roomType=context` with that student’s ID. A `recipient` parameter alone never chooses a child automatically.

Reopening a conversation for the same pair and student reuses the room. A different child has a separate room. Replaying the first message with the same key does not duplicate it. The key cannot be reused for another child. Losing the family link or `education.parent.use`, or a processing restriction on the child, closes access to that family conversation even if the parent retains `chat.use`. This applies to chat, search, attachments, notifications and [Realtime](REALTIME_ARCHITECTURE.en.md) delivery.

Presentation `chat.active_members` combines room membership, active organization membership, and active processing restrictions. Chat, Realtime subscriptions, access to Media, notifications, Activity, and Workspace search rely on this presentation. `chat.visible_messages` applies processing restrictions to messages and their attachments. Changing the room roles and sending messages are serialized on the room line. Self-removal applies to history, search, quotes, and attachment delivery. Media verifies the permission when issuing a ticket and when reading a stream.

## Recording and Delivery

If the creator omits the room title, Chat generates it in the creator’s account language. Message notifications use the stored room title. Switching languages does not rename existing rooms.

Deleting a message for everyone clears the text, edit history, notification previews, message copies and quotes in Realtime events in one transaction. Other participants’ replies remain. Deleting a message for oneself hides it only from that participant.

The Chat Engine records messages, reactions, archives, locks, and drafts in `chat.*`. Sending with a repeat `clientKey` returns the same UUID; a unique index `(room_id, sender_person_id, client_key)` and room locking protect against duplicates during repeated HTTP request delivery. Creating a room and recording the first message are performed in one transaction. Events are added to the existing outbox Realtime and become available after the transaction is committed.

Message is in state `draft → pending (optimistic) → sending → persisted → delivered → read`. The client stores `clientKey`, blocks re-send from cleaned composer, combines HTTP response and Realtime event via `id`/`clientKey`, applies persisted messages in order `seq` and does not create a duplicate if the server saved the message without an answer. Unsent messages remain in the tab queue on temporary failure and are repeated with the same key after network recovery. States `delivered` and `read` are shown only for confirmed cursor participants.

Delivery and read cursors belong to each room member and advance monotonically. A message is marked read only when the tab is visible and the feed is at the newest messages. Reading older history does not clear unread messages. The server supplies the unread count (`unreadCount`). The client increments it only for a new message by someone else while the open feed is not at the bottom. The user channel signals changes to the room list. The room channel delivers history events only to current participants. `NotificationsService` respects the recipient's settings and muted rooms and deduplicates each event.

## Messenger calls

The room header offers audio and video calls. Incoming calls appear in the workspace shell. A participant can accept, decline, minimize, return from another page, switch the microphone, camera and speakers, and share a screen. The call window shows active speakers, connection status and duration. Output selection and screen capture depend on browser support. Camera and microphone access follows a user action. A user who denies access can listen and retry enabling the device.

`CallService` manages calls through `ChatService`. Invitations go to current room members with `chat.use`, `realtime.connect` and write access. `ChatRoomVisibility` checks the organization, context, Education relationships and processing restrictions. Only a confirmed participant can request their own media ticket. New room members receive invitations on the next call. A room can have one open call. A person can join one call at a time. Groups support up to 24 participants.

- `POST /api/chat/rooms/{id}/calls` starts a call with `kind=audio|video` and `clientKey`. The `opening` state reserves the room in PostgreSQL. Once the media room exists, the server publishes `ringing`. Invitations expire after 45 seconds.
- `POST /api/chat/calls/{id}/join` binds participation to a session and attempt key. The first answer changes the state to `active`. A retry with the same key and session returns a ticket for the same participant. A different attempt receives a conflict. To rejoin a group after leaving, the client sends a new key and the previous `mediaId`.
- `decline` rejects an invitation. `leave` ends participation for the current `mediaId`. Either participant can end a direct call by leaving. Other participants can continue a group call. `end` ends the call for everyone when requested by the joined initiator, owner, administrator or moderator.
- `GET /api/chat/calls` lists calls available in the current organization. `GET /api/chat/calls/{id}` returns a revisioned snapshot. Switching organization, session or selected child closes media and cancels requests from the previous context.
- The `chat_calls` scheduler checks due records every five seconds. It verifies membership, permissions, sessions and media presence, expires invitations and retries failed cleanup. A participant leaves after 40 seconds without confirmed media presence. Access changes take effect at the next check. Missed calls create a `chat_call_missed` notification subject to room muting and user preferences.

The server and client `MediaProvider` interfaces keep call state independent of transport. The server adapter issues a 45-second LiveKit ticket with an opaque participant ID and permission to publish microphone, screen and screen audio. It adds camera access only when `chat.calls.video` is enabled for the account and organization. The server checks this permission each time it issues a ticket, including audio calls and repeat joins.

The browser loads the SDK on connection. The default camera resolution is 1280 × 720 at 30 frames per second. Simulcast, adaptiveStream and dynacast select layers for the viewport and network. The SDK handles reconnection. WebRTC transports audio and video. Personal exports include participation metadata. Tickets stay in memory and calls are unrecorded.

The debug panel samples tracks every second while open. It displays codec, resolution, bitrate, FPS, RTT, jitter, packet loss, ICE state and selected transport for each stream. A metric can be missing at startup, after a layer change or when the browser omits it. See the [environment guide](../operations/ENVIRONMENT.en.md#messenger-calls) for deployment.

## History, Search, and Status

Media checks new attachment readiness and ownership through `ChatMediaLookup`. It resolves attachments for a page of history in a batch under the media access rules. Notifications apply the read cursor through Chat’s visible message projection.

History uses `seq` as the canonical page order. `beforeSeq` loads a older page, `afterSeq` loads a newer one, `aroundMessageId` opens a page around the message; the response contains `hasMore` (there are older ones) and `hasNewer` (there are newer ones). The client holds no more than 400 messages in DOM: when loading an old history, the window tail is separated, and the 'to the latest messages' action reloads the last page. The full history is never loaded into the DOM.

The message window has a single `messages` source and a generation number for the active room. Obsolete HTTP responses are not applied after switching rooms, exiting, or changing organization. When loading an old history and changing the media height, the visible anchor at `data-message-id` and offset is preserved; when receiving a new message, the bottom of the list is scrolled, but the reading position for the story remains unchanged. The button to go to the last messages remains mounted until the actual scroll completion, so it cannot be lost between verification and click. When reconnecting, the client receives the last page and the events skipped by the cursor, applies them idempotently.

Message search is performed based on the FTS-index `chat_messages_fts_idx` with prefix word matching and is limited by permissions `chat.active_members`/organization. Search results use `limit`/`offset` and a stable order `created_at DESC, id DESC`; the client loads the next page with the same query. The global search Workspace (`ChatSearchProvider`) returns a route `?messageId=…` that opens the desired history page and highlights the message.

A list of rooms and search results for contacts use server-side pagination `limit`/`offset` with `hasMore`. The order of rooms is determined by `pinned_order`, `last_activity_at DESC, id DESC`; the order of contacts is `name ASC, person_id ASC`, so identical names do not cause gaps or duplicates between pages. Contact search is performed by the server: partial match by `display_name`, name, surname, full name, and context of Education without client-side re-filtering. The request is normalized according to Unicode NFC, spaces are collapsed, symbols `%`/`_`/`!` are encoded, and case insensitivity ensures `ILIKE`; the current user and unavailable participants are excluded, and the landlord is limited by the organization. Room search uses the same rules.

Core runs `delete` for `chat.account` only after evaluating lawful processing grounds and retention policy. An ongoing call or sole owner of an active group blocks processing. Core also checks ownership before erasing the corresponding organization membership and before anonymizing the account. The owner retains access to transfer ownership or confirm closing an empty room. Ownership is never assigned automatically.

To inspect messages previously deleted for everyone, run `php yii chat:deleted-texts --organization=<UUID>`. The default read-only mode reports counts of affected messages, edits, events and previews. Messages hidden by individual recipients are excluded. After owner approval, add `--execute --confirm=<same UUID> --limit=100`. Each run cleans 1–1000 messages at most. Only a known author, an eligible deletion under the configured retention policies and no active restrictions allow cleanup. Each cleanup and its audit record share a transaction. Recount after any interruption. The scheduler never runs this command.

An erased message keeps its place in the thread with `senderPersonId=null`. Personal edits, drafts, metadata, previews and author references are cleared. Peer replies, original comments on forwarded messages and completed call histories are preserved. A forwarded exact copy of the source text is cleared with it. A `chat.message.deleted` event with `authorErased=true` clears the sender and quotations in an open client. Late updates cannot restore deleted messages. A separate Media policy governs source files.

## Interface state

`UniversalChatPage.vue` checks `chat.use`. For a room link, the client queries `/api/chat/organizations?roomId=…` and selects the room’s organization from the permitted list. Switching organizations manually first closes the previous conversation. If access to the open room is revoked, `useChatSession` discards its send queue, cancels attachment uploads and stops playback.

`UniversalMessenger.vue` connects room state, Realtime and chat components. The following composables own the behavior.

- `useChatSession.ts` — room loading, generation protection, subscriptions, and Realtime event handling;
- `useChatTimeline.ts` — pagination of history, anchor saving, single timer for markers/reads;
- `useChatMessages.ts` — single message window, merging optimistic/persisted via `id`/`clientKey`/`seq`;
- `useChatComposer.ts` — drafts, typing impulses and their cleanup;
- `useChatOutbound.ts` — send queue, idempotent retries and editing;
- `useChatAttachments.ts` — loading of nested structures and cancellation;
- `useChatRoomList.ts` — list of rooms, tabs, server search, debounce, cancellation of outdated requests, and pagination of rooms/search;
- `useChatMessagePresentation.ts` and `useChatMessageMenu.ts` — message presentation, metadata, and actions;
- `chatLabels.ts` supplies shared labels for statuses, room types and attachments.

Presentation boundaries: `ChatConversationList.vue`, `ChatRoomHeader.vue`, `ChatComposer.vue`, `ChatMessageItem.vue`, `ChatMessageSearchResults.vue`, `ChatNewChatDialog.vue`, `ChatRoomMembersDialog.vue`, `ChatForwardDialog.vue`. `timelineScroll.ts` defines the bottom of the banner and visual anchor, `chatMedia.ts` converts the message into a global Media/player element.

Drafts are stored on the server, restored when opening a room, and undergo switching and leaving from the page. Typing is sent no more than once every 2 seconds, stops immediately upon clearing the composer or sending, lasts no more than 6 seconds on the server and is not saved as a message.

`ChatNewChatDialog` holds temporary creation state including the selected participants, search query, name, first message, room type, errors and contact pages. Closing or cancelling clears this state and cancels pending requests. Switching organizations clears participants and reloads available contacts. A context change revalidates the selection. Switching the room type removes unavailable choices. A server-side lock on the pair of participants and a unique idempotency key prevent concurrent requests from creating duplicate direct rooms.

The Chat API contract is automatically compared with routes and actual query parameters in `scripts/ci/control-config-lint.php`: CI detects documented endpoints without routes, routes without contract, and differences in the set of query parameters.

## Contracts

- [Chat API](../../contracts/openapi/chat.yaml)
- [Media API](../../contracts/openapi/media.yaml)
- [Notifications API](../../contracts/openapi/notifications.yaml)
- [Chat schema](../database/chat/Chat_v1.dbml)
- [Realtime](REALTIME_ARCHITECTURE.en.md)
