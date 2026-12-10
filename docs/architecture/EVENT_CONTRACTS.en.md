# Events between processes

[Русский](EVENT_CONTRACTS.md) · English

`contracts/events/envelope.v1.schema.json` sets the event ID, type, and version, time, provider, aggregate, connection to the common chain, and cause, content. Versioned schemas and valid test data exist for `control_user.email_verification_requested`, `deployment.provision_requested`, and `entitlement.issued`.

Change of mandatory structure requires a new version and compatible consumer. Test data is verified by the Core module set. The internal audit event or outgoing queue does not automatically become an integration contract.

## Delivery

The Commercial outgoing queue stores `schema_version`, lease duration, number of attempts, and completed status or impossibility of further processing. The mail handler processes registered mail events. Delivery allows duplicates; the consumer is responsible for duplicate prevention by event identity. Core has an incoming queue with uniqueness `(event_id, consumer)` for supported incoming operations.

Universal publishing transport between Commercial and Core is not implemented. The existence of a JSON schema and a outbound queue table does not imply the presence of such transport.

## Permissions documents

The issuance of a new signed version records `entitlement.issued` in the same transaction. The content includes `entitlement_document_id`, `installation_id`, `document_sha256`. The bytes of the document, signature, and private keys are not copied to the outbound queue. The unchanging source does not create a new version or event.

Core receives the document via authenticated M2M acquisition and checks the signature, trusted key, installation, expiration, and increasing sequence. The outbound queue event does not replace the receipt and verification of the document.

`subscription.activated`, `subscription.cancelled`, `subscription.auto_renew_disabled` are internal Commercial events. They have no client installation consumer. Installation permissions are resolved through receipt of the last signed document, including repeated or delayed synchronization.

[Signed delivery](M2M_SERVICE_AUTHENTICATION.en.md) · [Background processes](BACKGROUND_JOBS.en.md)
