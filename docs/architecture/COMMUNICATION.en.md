# Message delivery in Core

[Русский](COMMUNICATION.md) · English

## Scope and ownership

`Core/Communication` renders and sends transactional Core emails. An application module saves its business change and queues an event in `core.outbox_events` in the same PostgreSQL transaction. It calls `EmailService::queue` with a `QueueEmailCommand`. The service has no public HTTP endpoint for sending arbitrary messages.

`EmailOutboxProcessor` claims and validates email events, selects a template and passes an `EmailMessage` to `EmailSenderInterface`. The SMTP adapter implements this interface. Auth owns sign-in flows and security emails. For [product notifications](NOTIFICATIONS.en.md), Notifications checks recipient preferences when queuing a message, and the worker checks recipient eligibility again before sending. [Commercial](COMMERCIAL_CONTROL_PLANE.en.md) has its own database, queue and email worker.

## Event contract

| Core event | Template selection |
| --- | --- |
| `communication.email.requested` | Requires `payload.templateCode`. This is the type queued by `EmailService`. |
| `auth.password.reset.requested` | `auth.password.reset` |
| `auth.email.verification.requested` | `auth.email.verification` |
| `auth.account.created` | `auth.account.created` |

This version 1 `payload` for `communication.email.requested` uses the account creation template.

```json
{
  "schemaVersion": 1,
  "recipient": {
    "address": "user@example.test",
    "name": "Example"
  },
  "locale": "en-US",
  "templateCode": "auth.account.created",
  "variables": {
    "displayName": "Example",
    "signInUrl": "https://example.test/sign-in"
  }
}
```

For email verification, password reset and password change notices, `EmailRequest::recipientForTemplate` removes the recipient name and clears `displayName`. This applies to previously queued events as well. Action link templates receive `actionUrl`. Before writing the event, `EmailService` replaces that link with `actionUrlCiphertext` and `actionUrlKeyVersion`. The worker restores the link for rendering. Never include a password, password hash, TOTP secret, private key or SMTP credentials in template variables.

## Templates and localization

`EmailService` resolves the locale at queue time. `SupportedLocales` matches the exact tag or a supported language, including `ru` and `en`. A valid tag for an unsupported language resolves to English when available. A missing or malformed signal at queue time uses the configured default. A queued event must contain a nonempty `locale`. The [language selection rules](INTERNATIONALIZATION.en.md) also depend on who initiated the message.

Each template code requires three files in `apps/backend/resources/email/<locale>/`.

- `<code>.subject.txt` for the subject
- `<code>.html` for HTML
- `<code>.txt` for plain text

The renderer reads only the resolved locale. A missing file in this set causes a template error. An optional `_layout.html` in that directory wraps the HTML body. The renderer checks every `{{ variableName }}` placeholder across the three files. Values must be scalars or `null`. It escapes substitutions in HTML and uses plain text in the subject and text body. See [previewing both languages](../operations/EMAIL_PREVIEW.en.md).

## Delivery and retries

The worker atomically claims an event in `processing` for `MAIL_OUTBOX_LEASE_SECONDS` (60 seconds by default). After the lease expires, another worker can reclaim an unfinished event. The stable `Message-ID` combines `event_id` and `MAIL_MESSAGE_ID_DOMAIN`.

| State | Meaning |
| --- | --- |
| `published` | SMTP accepted the message. This does not confirm that anyone read it. |
| `failed` | Delivery failed. The next attempt is scheduled for `available_at`. The delay starts at `MAIL_OUTBOX_RETRY_BASE_SECONDS` (30 seconds) and doubles up to `MAIL_OUTBOX_RETRY_MAX_SECONDS` (3600 seconds). |
| `dead` | Attempts ran out (`MAIL_OUTBOX_MAX_ATTEMPTS`, default 5), the payload or template was invalid, or the recipient check blocked a product notification. |

For the email events above, a transition to `published` or `dead` clears `payload` and `headers`. The worker does not claim them again. If another message is needed after fixing the problem, use the relevant business flow, for example a new password reset request. Changing the status alone cannot recover the cleared content.

SMTP and PostgreSQL cannot acknowledge delivery in the same transaction. If a worker crashes after SMTP acceptance but before recording `published`, retrying can deliver a duplicate. The stable `Message-ID` helps correlate attempts. The business flow must prevent duplicate events for a single transition.

## Running the worker

From the backend directory, `php yii communication:process-email` processes one batch. The `--limit` option accepts 1 to 100 and defaults to 50. Use `--loop` for a supervised long-running process and `--worker` to set its name. SMTP and sender settings come from the environment. The local Compose configuration defaults to Mailpit, available at [http://localhost:8025](http://localhost:8025) on `MAILPIT_UI_PORT`.
