# Message delivery in Core

[Русский](COMMUNICATION.md) · English

## Appointment and boundaries

`Core/Communication` is responsible for forming transaction messages, delivery rules, transport adapters, and processing of mail events from the transaction outgoing queue. It does not own account scenarios, authentication, users, and other domain areas.

Dependency orientation:

```text
Domain or application module
  -> outbox event
  -> Communication application service
  -> transport interface
  -> SMTP adapter
  -> SMTP provider
```

The domain module publishes an event in a single PostgreSQL transaction with its business change. It does not trigger SMTP directly and does not depend on Symfony Mailer.

## Responsibilities

Communication:

- verifies versioned data of the mail event;
- matches the supported event type with the stable template code;
- Formulates a letter from template files, taking into account the language.
- creates an independent of transport `EmailMessage`;
- send via `EmailSenderInterface`;
- updates the status of the existing outgoing queue and applies repetition rules;
- provides an application service for placing general email requests into the queue.

It does not store a second copy of the letter, does not provide a public HTTP API, and does not implement authentication scenarios.

## Event contract

The following events are supported:

| Event type | Template code | Source |
| --- | --- | --- |
| `communication.email.requested` | `payload.templateCode` | Any internal module |
| `auth.password.reset.requested` | `auth.password.reset` | Authentication |
| `auth.email.verification.requested` | `auth.email.verification` | Authentication |
| `auth.account.created` | `auth.account.created` | Authentication |

Event data version 1:

```json
{
  "schemaVersion": 1,
  "recipient": {
    "address": "user@example.test",
    "name": "Пользователь"
  },
  "locale": "ru-RU",
  "templateCode": "auth.account.created",
  "variables": {
    "displayName": "Пользователь",
    "actionUrl": "https://example.test/action"
  }
}
```

`templateCode` is required only for `communication.email.requested`; named authentication events use the above table. Canonical language codes are `ru-RU` and `en-US`; previous `ru` and `en` are normalized for compatibility. The sender can send in `variables` a short one-time link, but not password, its hash, secret TOTP, secret key or SMTP credentials. Event data and the formed message body are not logged.

## Message lifecycle

1. The sender adds a business change and outgoing event in one transaction.
2. `EmailOutboxProcessor` atomically captures only supported email events for a limited rental period.
3. The handler checks the data and forms topic, HTML, and text from `resources/email/<locale>/`.
4. The SMTP adapter sends the message with a stable `Message-ID` calculated from `event_id`.
5. Success converts the record to `published`. A transport error converts it to `failed` and sets a later `available_at`. An unrecoverable input error immediately gives `dead`.

`published` and `dead` entries are not re-captured. Rent prevents multiple processing by the same entry with different processors. An overdue rent `processing` can be captured again, so the process failure does not result in a message loss.

## Semantics of delivery and idempotency

Delivery is guaranteed at least once. Atomic capture and PostgreSQL update prevent duplicates during normal operation; a stable `Message-ID` allows subsequent systems to recognize the repetition. SMTP does not have a common transaction with PostgreSQL for confirmation: if the process stops after receiving the email by the SMTP server, but before `published` is recorded, a retry delivery is possible. The guarantee of strictly one email via normal SMTP without an idempotent API provider is impossible.

In a narrow failure window, a possible duplicate instead of the silent loss of security email is allowed. The domain handler must not create multiple events for a single business transition.

## Replay Policy

- Transport errors are repeated with an exponentially growing delay from the configured base.
- The number of attempts is stored in `core.outbox_events`.
- After the specified maximum, the event becomes `dead`.
- Data, template, or address errors are considered permanent and immediately give `dead`.
- Le lease duration can be adjusted; overdue leases can be claimed again.

The repetition parameters come from environment variables. The error message before storage is limited in length and should not contain the email body or account details.

## Templates and localization

Templates are files, not PHP strings. They use the same language code contract:

```text
resources/email/<locale>/<template-code>.subject.txt
resources/email/<locale>/<template-code>.html
resources/email/<locale>/<template-code>.txt
```

Language selection normalizes old codes, checks the canonical and compatible supported language, then uses the system default value. Substitutions are defined as `{{ variableName }}`. Missing mandatory variable or multi-dimensional value causes an error. HTML is escaped; topic and text receive ordinary text. The template is selected explicitly by language; switching to the default language is possible only when no file package of the requested language is present.

## Data storage solution

`notification_deliveries` is not needed for a separate migration and table. The migration `010` relates to international settings and session security. The existing record `core.outbox_events` stores the event ID, status, attempts, availability, rental, publication time, and last error.

A separate delivery table would duplicate the life cycle and not ensure SMTP uniqueness. It should be implemented based on specific needs: visible user history, multi-channel sending, or provider notification comparison.

## Configuration

The SMTP address and port, user name, password, encryption, sender address, and name come from the environment through application parameters and dependency implementation. No production account data in the source code. Local Compose sends email to Mailpit; viewing is available at `http://localhost:8025`.

Yii `php yii communication:process-email` handler must work on a scheduled basis or under the supervision of process manager. `core.outbox_events` supports leasing, limited repetitions, and state `dead`. Monitor pending and unprocessed events; after removing the cause, explicitly return them to the queue without introducing endless repetitions. Handle confirmation emails Commercial, which is processed by an independent process with a separate DB: [Commercial Control Plane](COMMERCIAL_CONTROL_PLANE.en.md).
