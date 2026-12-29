# Realtime Platform

[Русский](REALTIME_ARCHITECTURE.md) · English

PostgreSQL stores state and event sequence in `realtime.outbox_events`. Redis Pub/Sub delivers events to WebSocket processes. Modules record changes through their server services and publish events via `RealtimeService`.

A direct Redis publish and the outbox relay can deliver the same event concurrently. The first success recorded in PostgreSQL sets `dispatched_at` and clears the lease, error and retry state. A later result for the same event cannot move its dispatch time or put it back in the queue. Clients identify duplicates by `eventId`.

## Personal data lookup

For inventory, export and erasure, Realtime looks up people and their linked accounts in events outside `chat.*`. The `realtime.retention_keys` function extracts IDs from the actor, the `user:` channel, recipients, the `presence` aggregate and the `personId`, `senderPersonId`, `accountId` and `targetAccountId` payload fields. UUID matching is case-insensitive. Person and account keys remain distinct even for identical UUIDs. The full inventory reads the same fields across all subjects.

Realtime migration 004 builds a partial GIN index on this function for existing events. During an [upgrade](../operations/SAFE_DATABASE_UPGRADE.en.md), allow space for the index and a window when outbox writes may wait for the build to finish. PostgreSQL updates the keys immediately on write so that a subject lookup does not have to scan a pending list of index updates. This increases the cost of non-chat writes. When changing the function, rebuild the index in the same migration. Retention policies determine how long to keep events.

## Access and Restoration

On resubscription the [server](../../apps/backend/src/Realtime/Application/RealtimeService.php) returns authorized events after the cursor. Among channel rows with `sinceSeq < seq ≤ resumeSeq`, it also includes pending events and those sent to Redis at or after the start of the cursor event’s transaction. PostgreSQL supplies both timestamps. This includes late commits. When the cursor row has been erased, the server finds the closest earlier row by `seq` in the same organization and uses its creation time minus one day as the dispatch threshold. Only if no such row remains does it remove the time threshold. Current access checks apply in every case.

The `replay_required` frame carries the original subscription cursor as `resumeSeq`. Clients retain it across HTTP pages while advancing `sinceSeq` to the last returned row. Delivery may repeat events. Handlers must update state idempotently and reconcile with the data owner if retained history is exhausted.

Live delivery and history replay on a `user:` channel check module availability and current grants. Chat events require `chat.use`, notification events require `notifications.use`, and message notifications require both grants. The author of a private draft must still have access to the room. Disabling a module leaves the connection open for other authorized events.

- `POST /api/realtime/ticket` issues a short-lived ticket for the current session and organization. The ticket contains `jti` and is accepted by the WebSocket Gateway only once: reuse is rejected through Redis `SET NX` with TTL longer than the ticket's lifespan. `GET /api/realtime/events` rechecks the channel permission and returns the event page after `sinceSeq`.
- Channels `org:`, `user:`, `room:`, `activity:` and `assessment:` check the organization, membership, permissions and resource access. Only intended recipients receive personal events. HTTP and WebSocket use the same Core Auth checks for the session, account lock and person binding.
- A confirmed denial ends the handshake with `401` or closes an existing connection with `4001`. If authorization is temporarily unavailable, delivery stops and the server returns `503` during the handshake or closes the socket with `1013`. In that case the client keeps the session, requests a fresh single-use ticket with backoff and resumes subscriptions from the last position only for the current organization.
- `REALTIME_ALLOWED_ORIGINS` lists allowed browser origins separated by commas. Ticket verification still runs with an empty list. In production, configure an explicit list that includes the public application origin.
- [Core configuration](../../apps/backend/config/common/di/chat-realtime-notifications.php) passes `AUTH_TOTP_ENCRYPTION_KEY` to `RealtimeService` for signing and verifying tickets. If the service receives no key, it checks the process environment for `AUTH_TOTP_ENCRYPTION_KEY` first, then `REALTIME_TICKET_SECRET`. Standard Compose forwards only the first variable. Production Core requires it at startup. A running service without a key returns `503 realtime_configuration_missing` on issue and rejects ticket verification.
- The application shell client manages connections, subscriptions, and recovery. In supported browsers, Web Locks selects one connection for tabs within a single session and organization. BroadcastChannel transmits status and events in the same context. Other sessions authenticate independently.
- When the WebSocket Redis subscription closes, it is closed; new connections are rejected until the subscription is restored. The client restores subscriptions from the last position, requests remaining pages, and drops duplicates by `eventId`. The `seq` number does not prove the commit order: an event below the cursor that the client has not seen yet is delivered to subscribers, and the cursor never moves back. The client remembers the last thousand events of each channel. Channel cursors experience reconnection; when a session or organization changes, they are cleared.
- The client responds to `online`/`offline` and the tab returning from the background: breaking the dead connection, resetting the backoff, and immediately reconnecting when available network is available. Reconnect uses exponential delay with jitter and frequency limit, heartbeat, and reissue of the ticket. After restoration, Messenger receives the last page and missed events without manual restart.

## Events

| Family | Source | Subscribers |
| --- | --- | --- |
| `chat.*`, `presence.changed` | Chat and Real-Time | Messenger |
| `notification.*`, `notifications.updated` | Notifications | Center and Global Counter |
| `media.asset.ready`, `media.processing.completed`, `media.processing.failed` | Media | File readiness and processing results in Drive |
| `workspace.operation.updated`, `workspace.trash.updated` | [Workspace](WORKSPACE_ARCHITECTURE.en.md) | Operation and trash updates after rechecking `workspace.use` |
| `storage.file.changed` | Storage | Student documents |
| `classroom.device.updated`, `classroom.session.updated` | Device Management | Computer list and details |
| `activity.*` | Activity | Assignments and execution |
| `activity.modules.changed` | Activity | Catalog and learning views of the current organization |
| `activity.mafia.lobbies.changed` | Activity | Open online lobbies |
| `game.updated` | Activity | The host and participants of a Mafia game |

The `org:<organizationId>` channel carries `activity.modules.changed` with `code` and `enabled`. Delivery and replay require `activity.use`. The client reloads the catalog for the current user.

The `game:<gameId>` channel requires an authorized host or seat in the current game. `game.updated` carries only `gameId` and `revision`. A vote notifies its author and the host. The client calls `GET /api/activity/mafia/games/{id}` for a private snapshot after subscription acknowledgement, on a newer revision and after reconnect. Revocation clears the snapshot and stops replay. Tabs of the same session and organization share subscription acknowledgements and revocations.

Before live delivery or replay on `user:`, the resource owner checks current access to the assignment, student file, computer or session. Moving a file to trash still invalidates its owner's list. Events do not carry the file content. For a room channel, Chat checks the message belongs to that room and remains visible to the reader. Hidden events neither consume a page slot nor interrupt other deliveries.

Consumers of `subscribeUserEvents` share one subscription for the person in the current organization. Reconnection reconciles open lists with the server. Disabling notifications leaves Drive, student documents and [computer updates](EDUCATION_BACKEND.en.md) active.

Typing and presence are delivered as short signals. The impulse `typing=true` is frequency-limited, and `typing=false` is not discarded by the limit: otherwise the indicator remains until the TTL expires. The server stores the flag in Redis for no more than 6 seconds. Message history and files are loaded via API with current permissions.

Another person's status is available only while they keep `privacy.show_online_status` on: the [presence policy](PRESENCE.en.md) is checked on publication and on read, otherwise the status is `hidden`.

Initial room data includes member presence. After reconnection the client reloads the room list and verifies access to the active room. It queries `GET /api/realtime/presence` in the current organization for participants missing from the fresh presence data, in batches of up to 100 unique UUIDs. Newer `presence.changed` events take precedence over an in-flight response. Changing the room, organization or session cancels the refresh. For the `hidden` status and for unknown values the interface shows neither "online" nor "offline" nor the last visit.

The `user:<personId>` channel delivers `chat.call.updated` when a call revision changes. Its payload contains `roomId`, `callId` and `revision`. The server verifies room visibility during replay. Clients fetch the authorized snapshot from `GET /api/chat/calls/{id}` and ignore older revisions. On subscription recovery they fetch `GET /api/chat/calls`. Only starting or joining a call returns a media ticket. LiveKit uses a separate connection for WebRTC negotiation.

## Checks

Run the Messenger scenario from the repository root in a disposable CI project with PostgreSQL, Redis, the Realtime Gateway, S3, Mailpit and the frontend. It uses two independent browser contexts. Supply the project name, the running `backend-test` container ID, three origins without paths and a comma-separated hostname allowlist. Provide the test password and a fresh isolation nonce of at least 32 characters from the test environment. Before writing, the scenario verifies container labels, the nonce through both Core and the frontend proxy, and database and storage isolation.

```bash
cd apps/frontend
: "${COMPOSE_PROJECT_NAME:?}" "${CORE_TEST_CONTAINER:?}"
: "${APP_URL:?}" "${CORE_API_URL:?}" "${MAILPIT_URL:?}" "${E2E_ALLOWED_HOSTS:?}"
: "${E2E_ISOLATION_PROOF:?}" "${E2E_PASSWORD:?}"
export COMPOSE_PROJECT_NAME CORE_TEST_CONTAINER APP_URL CORE_API_URL MAILPIT_URL
export E2E_ALLOWED_HOSTS E2E_ISOLATION_PROOF E2E_PASSWORD
E2E_RUNTIME=isolated-ci E2E_ISOLATED_DB=1 E2E_ALLOW_MUTATIONS=1 \
  node scripts/e2e-platform15-b-messenger.mjs
```

The scenario checks delivery without duplicates, edits and deletion, scroll position when loading history, the jump to the latest message, unread counts, replay after reconnecting, attachment access, organization isolation, membership revocation, signing back in and signing out. For a mobile run, set `export E2E_VIEWPORT_WIDTH=390 E2E_VIEWPORT_HEIGHT=844` before the command. Opening a search result in the current conversation closes mobile search and restores focus to the search button. Signing out closes the shared Realtime connection. The scenario closes the browser and removes its fixture. Afterward, remove only the resources of this disposable project.

For calls, enable the `calls` profile and scheduler in the disposable stack. Set `E2E_CALLS_CAMERA` to a synthetic 1280 × 720 Y4M camera file at 30 FPS and `E2E_CALLS_MIC` to a synthetic WAV file. Run `npm run test:e2e:chat-calls`. The test verifies the isolated project and Core nonce before creating actors.

Select a scenario with `E2E_CALLS_MODE`. The default `desktop` connects Chromium and Firefox and checks decline, audio, video, device controls and tab sharing. `group` connects three participants. `layout` exercises 320 CSS pixels, 140% text, palettes and keyboard input. `reconnect` temporarily pauses the isolated LiveKit service and verifies resumed streams. `turn-udp` and `turn-tls` constrain ICE and check the selected route for both participants. For `android`, provide a local `E2E_CALLS_CDP` address for Chrome on the dedicated test device with the app open. For containerized Chromium, `E2E_CALLS_BROWSER_WS` can point to a local Playwright server with access to the same synthetic files and a trusted TURN test certificate.

[OpenAPI Realtime](../../contracts/openapi/realtime.yaml) · [Realtime schema](../database/realtime/Realtime_v1.dbml) · [Chat](CHAT_ARCHITECTURE.en.md)
