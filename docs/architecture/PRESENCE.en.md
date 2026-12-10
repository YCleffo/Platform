# Presence and Privacy

[Русский](PRESENCE.md) · English

The authenticated `POST /api/auth/me/presence/heartbeat` updates the ephemeral Redis key `presence:{accountId}` with a TTL of 90 seconds. The key stores the last activity time and a client instance hint. The expiration of TTL means no presence in the network; exiting may clear the key. The activity signal does not generate SQL statements, audit events, or outgoing queues. A Redis failure causes an unknown state, without disrupting authentication.

Public API `isOnline(accountId)` is not available. Internal consumers must use `PresenceVisibilityPolicy` which returns “hidden” at `privacy.show_online_status=false`. Domain modules are responsible for access at the relationship level (chat membership, blocking, school roles).
