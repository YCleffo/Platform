# Core email delivery

[Русский](README.md) · English

A module calls `EmailService::queue` with a `QueueEmailCommand` in the transaction that records its business operation. The service adds `communication.email.requested` to `core.outbox_events`. The `php yii communication:process-email` command processes the queue. There is no public HTTP endpoint for sending arbitrary messages.

The `locale` field contains a BCP 47 tag such as `ru-RU` or `en-US`. The service normalizes `ru` and `en` and resolves a supported locale before storing the event. See [event contracts, locale selection and error handling](../../../../../../docs/architecture/COMMUNICATION.en.md).
