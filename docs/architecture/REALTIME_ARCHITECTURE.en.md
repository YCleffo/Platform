# Realtime Platform

[Русский](REALTIME_ARCHITECTURE.md) · English

PostgreSQL stores state and event sequence in `realtime.outbox_events`. Redis Pub/Sub delivers events to WebSocket processes. Modules record changes through their server services and publish events via `RealtimeService`.

## Access and Restoration

- `POST /api/realtime/ticket` issues a short-lived ticket for the current session and organization. The ticket contains `jti` and is accepted by the WebSocket Gateway only once: reuse is rejected through Redis `SET NX` with TTL longer than the ticket's lifespan. `GET /api/realtime/events` rechecks the channel permission and returns the event page after `sinceSeq`.
- Channels `org:`, `user:`, `room:`, `activity:`, and `assessment:` check the current organization, membership, permissions, and access to resources. Personal events are limited to recipients. Subscriptions are reviewed upon revocation of access and during periodic checks; revoked session receives `4001` and is not automatically reconnected.
- `REALTIME_ALLOWED_ORIGINS` separates the list of allowed origins with a comma. An empty value leaves the signed ticket verification unchanged; in production, the list is required and matches the public origin of the application. The signature secret is taken from `REALTIME_TICKET_SECRET` or `AUTH_TOTP_ENCRYPTION_KEY`; there is no default built-in secret, and if the key is missing, ticket issuance ends at `503`, and verification is rejected.
- The application shell client manages connections, subscriptions, and recovery. In supported browsers, Web Locks selects one connection for tabs within a single session and organization. BroadcastChannel transmits status and events in the same context. Other sessions authenticate independently.
- When the WebSocket Redis subscription closes, it is closed; new connections are rejected until the subscription is restored. The client restores subscriptions from the last position, requests remaining pages, and deletes duplicates based on `eventId` and `seq`. Channel cursors experience reconnection; when a session or organization changes, they are cleared.
- The client responds to `online`/`offline` and the tab returning from the background: breaking the dead connection, resetting the backoff, and immediately reconnecting when available network is available. Reconnect uses exponential delay with jitter and frequency limit, heartbeat, and reissue of the ticket. After restoration, Messenger receives the last page and missed events without manual restart.

## Events

| Family | Source | Subscribers |
| --- | --- | --- |
| `chat.*`, `presence.changed` | Chat and Real-Time | Messenger |
| `notification.*`, `notifications.updated` | Notifications | Center and Global Counter |
| `media.asset.ready`, `workspace.operation.updated` | Media and Workspace | Media and background operations |
| `storage.file.changed` | Storage | Student documents |
| `classroom.session.updated` | Device Management | Device card |
| `activity.*` | Activity | Assignments and execution |

Typing and presence are delivered as short signals. The impulse `typing=true` is frequency-limited, and `typing=false` is not discarded by the limit: otherwise the indicator remains until the TTL expires. The server stores the flag in Redis for no more than 6 seconds. Message history and files are loaded via API with current permissions.

Initial room data includes member presence. After reconnection the client reloads the room list and verifies access to the active room. It queries `GET /api/realtime/presence` in the current organization for participants missing from the fresh presence data, in batches of up to 100 unique UUIDs. Newer `presence.changed` events take precedence over an in-flight response. Changing the room, organization or session cancels the refresh.

## Checks

The target browser scenario Messenger is launched on a isolated Docker stack (PostgreSQL, Redis, Realtime Gateway, S3) with two independent contexts:

```bash
cd apps/frontend
E2E_RUNTIME=isolated-ci E2E_ISOLATED_DB=1 E2E_ALLOW_MUTATIONS=1 \
E2E_ISOLATION_PROOF=<nonce> E2E_PASSWORD=<test-password> \
APP_URL=<frontend-url> CORE_API_URL=<backend-url> \
node scripts/e2e-platform15-b-messenger.mjs
```

The scenario checks delivery, absence of duplicates, editing/removal, saving position during history loading, button to navigate to latest messages, unread, replay after offline, attachments and ACL, isolation of organization, membership cancellation, re-entry and logout. `E2E_VIEWPORT_WIDTH=390 E2E_VIEWPORT_HEIGHT=844` runs the same scenario for mobile width. The scenario itself closes contexts and browser; test containers and fixtures must be removed after execution.

[OpenAPI Realtime](../../contracts/openapi/realtime.yaml) · [Realtime schema](../database/realtime/Realtime_v1.dbml) · [Chat](CHAT_ARCHITECTURE.en.md)
