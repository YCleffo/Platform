# Presence and Privacy

[Русский](PRESENCE.md) · English

## Account activity

The [Core heartbeat](../../contracts/openapi/core-privacy.yaml) uses authenticated `POST /api/auth/me/presence/heartbeat`. The browser sends it for an account linked to a Person while the saved `privacy.show_online_status` setting is true, the tab is visible and the device is online. It waits 30 seconds after a successful request. Failed requests increase the delay to 60 and then 120 seconds.

`PresenceService` stores the last activity time and client instance identifier under `presence:{accountId}` in Redis for 90 seconds. Sign-out attempts to clear the entry only if the identifier matches. The write returns `online` on success or `unknown` on Redis failure. An expired key means `offline`. This signal cannot establish that a session is valid. The service writes no heartbeat record to PostgreSQL, audit or the outbox.

## Presence within an organization

[Realtime](REALTIME_ARCHITECTURE.en.md) uses a separate `presence:org:{organizationId}:person:{personId}` key. An `online` entry lasts 60 seconds. When someone explicitly goes `offline` while sharing presence, the last activity time stays available for up to seven days. If the entry is absent or Redis cannot return a state, `GET /api/realtime/presence` shows a visible person as `offline` with `lastSeenAt: null`.

People can always see their own state. For other viewers, `PresenceVisibilityPolicy` checks sharing permissions on publication and read. An off, missing, restricted or unreadable setting produces `hidden` with `lastSeenAt: null`. Each module also checks access in its own context, such as chat membership. There is no public `isOnline(accountId)` endpoint.

When someone turns sharing off, Realtime sends `hidden` to other viewers. It deletes an `offline` entry. An active entry remains visible to the person with `shared=false`. Turning sharing back on publishes `online` if the entry is still active. If Redis fails, the next pulse checks visibility again. The ephemeral `presence.changed` event has no outbox record or replay. Clients treat unknown status values as hidden.
