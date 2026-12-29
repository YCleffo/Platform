# Events between processes

[Русский](EVENT_CONTRACTS.md) · English

`contracts/events/envelope.v1.schema.json` defines the event ID, type, version, time, producer, aggregate, correlation and causation IDs, and payload. The repository includes versioned schemas and fixtures for `control_user.email_verification_requested`, `deployment.provision_requested` and `entitlement.issued`.

Changing required fields requires a new version and a compatible consumer. Core unit tests validate the fixtures. Integration contracts and internal audit or outbox events can have different payloads.

## Delivery

The Commercial outbox records the `schema_version`, lease, attempt count and final status of each event. The mail worker handles registered email events. Delivery can repeat, so consumers must deduplicate by event ID. The Core inbox enforces uniqueness of `(event_id, consumer)` for supported operations.

There is no general transport that publishes all Commercial events to Core. An outbox entry or a JSON schema alone does not provide delivery.

## Email verification

The [v1 integration schema](../../contracts/events/control_user.email_verification_requested.v1.schema.json) for `control_user.email_verification_requested` requires `recipient`. Registration does not publish this document. The internal `commercial.outbox_events` entry with the same name and `schema_version = 1` contains only `user_id`, `verification_id` and the [email language](INTERNATIONALIZATION.en.md) `locale`. Neither the address nor the token enters the queue.

`VerificationEmailProcessor` resolves the address before sending. The user must still be in `pending_verification`. The verification must belong to this user and remain valid and unused. A resend invalidates the earlier verification. If the earlier job is still pending, the worker marks it `dead` with `invalid_event`. On successful delivery, the worker sets the status to `published` and clears `payload` to `{}`.

## Entitlement documents

Issuing a new signed version records `entitlement.issued` in the same transaction. The payload includes `entitlement_document_id`, `installation_id` and `document_sha256`. The document bytes, signature and private keys stay out of the outbox. If the source is unchanged, no new version or event is created.

Core retrieves the document over authenticated M2M and verifies the signature, trusted key, installation, expiry and increasing sequence number. Core must still retrieve and verify the document even if the outbox event exists.

`subscription.activated`, `subscription.cancelled` and `subscription.auto_renew_disabled` are internal Commercial events. Customer installations do not consume them. Each installation synchronizes its entitlements by retrieving the latest signed document, including after delayed or repeated synchronization.

[Signed delivery](M2M_SERVICE_AUTHENTICATION.en.md) · [Background jobs](BACKGROUND_JOBS.en.md)
