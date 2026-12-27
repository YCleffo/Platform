# Presence and Privacy

[Русский](PRESENCE.md) · English

The authenticated `POST /api/auth/me/presence/heartbeat` updates the ephemeral Redis key `presence:{accountId}` with a TTL of 90 seconds. The key stores the last activity time and a client instance hint. The expiration of TTL means no presence in the network; exiting may clear the key. The activity signal does not generate SQL statements, audit events, or outgoing queues. A Redis failure causes an unknown state, without disrupting authentication.

Public API `isOnline(accountId)` is not available. Presence leaves the server only through `PresenceVisibilityPolicy`, which returns “hidden” at `privacy.show_online_status=false` and whenever the setting is missing, restricted or unreadable. Domain modules are responsible for access at the relationship level (chat membership, blocking, school roles).

[Realtime](REALTIME_ARCHITECTURE.en.md) shows the status inside an organization through `GET /api/realtime/presence`, the `presence.changed` event and chat member entries. The policy is checked in a batch on read and again on every publication. A hidden member has the `hidden` status without `lastSeenAt`, and their activity produces no events for others. People always see their own status.

Turning the setting off immediately publishes `hidden` and deletes the stored last visit. Turning it on publishes the current status without a reconnect. If Redis is unavailable at that moment, the next activity signal withdraws the status shown earlier. Clients treat an unknown status as hidden.
