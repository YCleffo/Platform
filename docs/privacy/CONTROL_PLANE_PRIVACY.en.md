# Personal data in the Control Plane

[Русский](CONTROL_PLANE_PRIVACY.md) · English

`ControlPlane/Privacy` reads the Commercial database independently of Yii Core. A commercial account defines an organization and billing scope. A data subject may be a Control User, a billing contact or another person recorded in an immutable financial snapshot. A self-service export is scoped to the signed-in Control User ID. It excludes other people’s records in the same account.

| Storage | Personal data | Export and retention |
| --- | --- | --- |
| `control_user_passkeys` | Label, WebAuthn credential ID and public key, timestamps | Export includes only the internal ID, label and timestamps. Erasure removes the record subject to applicable holds |
| `control_users` | Email, status, timestamps, interface preferences and password hash | The export includes identity metadata and preferences. It excludes the hash. Approved erasure disables sign-in, replaces the email with a stable alias and clears preferences |
| `control_sessions` and refresh history | Token and IP hashes, user agent and session timestamps | The export includes the session ID, issue and expiry times, revocation time and reason. Cleanup processes revoked or expired sessions and related history in batches, subject to retention and holds |
| Email verification, password reset and authentication challenges | Token hashes and expiry | The export omits the hashes. Each cleanup category uses its approved retention period after expiry and checks holds |
| `control_user_totp_factors`, `control_user_recovery_codes` | Encrypted TOTP secret, recovery code hashes and lifecycle metadata | The export contains only the factor ID, status and timestamps. Approved erasure removes factors and recovery codes |
| `commercial_account_memberships` | User, account, role and membership dates | Only the user’s memberships are exported. A sole active owner must transfer ownership before erasure |
| `billing_profiles` | Contact name and email, legal entity, tax and address details | The export includes contacts on linked accounts when the email matches the user’s normalized address. Erasure clears the matching contact name and email and preserves the business profile |
| `invoices`, `receipts` | Immutable contact snapshots | The export selects snapshots by account membership and matching email. Financial records have a separate `financial_documents` retention category |
| Payments and fiscal records | Provider references, amounts, proof of payment and fiscal data | The deployment must define a financial retention policy. Erasing a user preserves these records |
| `checkout_acceptances`, `legal_publications` | Actor, payment attempt, version, offer acceptance time and separate recurring payment authorization | Immutable snapshots. Only merchant details and document text appear in the public version |
| `receipt_fiscal_data` | Timestamp with offset, fiscal drive and document numbers, fiscal signature, cash register and tax system | The payment or refund receipt belongs to the originating account. The API checks `account.read` |
| `integration_secrets` | Encrypted shop and report credentials | Each service and identifier has a separate context. The operator sees whether a key exists |
| `site_analytics_consents` | Hash of a random ID, counter, version, grant, expiry and withdrawal timestamps | Browser-level choice. This table has no account link or stored IP address |
| `audit_events` | Actor and resource IDs, allowlisted metadata | Normal operations only append events. Cleanup enforces retention and checks for active holds |
| `outbox_events` | Business event payloads, identifiers, delivery metadata and language for user emails | Verification and invitation events refer to records by ID. The processor resolves the recipient before sending. Cleanup selects only `published` and `dead` after retention and checks for active holds |
| `idempotency_keys`, `rate_limit_counters` | Request hashes and network identifiers | The export excludes these hashes. Cleanup is bounded and keeps pending idempotency records |

`ControlPersonalDataExporter` combines `control_identity`, `control_security` and `control_commercial`. It records the subject, actor and count in `privacy_export_events` without the response body. `ControlUserErasure` checks policy approval, retention, active holds and sole ownership. Once allowed, it deletes security records, stops outstanding user deliveries, revokes memberships, clears matching editable contacts and disables the user.

Erasure replaces the user’s email with a stable alias even when financial evidence exists. If any account linked by a membership has invoices or receipts, those records remain and the result is `partially_completed` with `financial_evidence_retained`. This count includes historical memberships and does not require the contact email to match. With no such documents, the result is `completed` with `identity_pseudonymized`. References in cases, audit events and other records can still identify the person.

Set `financial_documents` in the `CONTROL_PRIVACY_RETENTION_DAYS` JSON object to the approved financial document retention period as a positive integer number of days. There is no default. When the field is absent, `control:privacy:check` reports `retention.financial_documents`. The period for editable billing contacts in `CONTROL_PRIVACY_BILLING_CONTACT_RETENTION_DAYS` does not apply to documents.

The period is used for readiness checks. Until the starting event and handling of expired documents are approved, the system preserves financial history without calculating a destruction date. The scheduler and `control:security:cleanup --category=all` exclude this category. An explicit `--category=financial_documents` is rejected both in dry runs and with `--execute`.

`control:security:cleanup` defaults to a dry run, accepts a category and bounded batch size, and reports only counts. Each eligible category requires an approved positive duration. Production deployments must restrict the command by operator role and database privileges, protect backups and reapply deletions after restoration.

Authenticated users request their own export via `GET /api/control/privacy/me/export`. The response sets `Cache-Control` to `no-store`. A privileged operator runs `control:privacy:erase`. Erasure requires an approved policy and explicit, nonnegative retention periods for identity and billing contacts. With both periods set to zero, the event itself satisfies the time condition. Otherwise, the longer period must have elapsed since `archived_at`.

Each deployment configures `control_privacy_processing_roles` and records references to the relevant instructions or agreements. The operator must document recipients and transfers for providers such as YooKassa and SMTP. Before sending mail or submitting payments, refunds or receipts, the corresponding gateway checks the purpose, categories, country, evidence reference and cross-border transfer notification status.

For each permitted provider, `control:privacy:check` matches purposes against `CONTROL_PRIVACY_PROCESSING_ROLES`. SMTP requires `control_email_verification`, `control_account_invitation`, `control_password_reset` and `control_security_notification`. Refund review notices also require `control_refund_review_notification` with `contact_email` and `refund_review_notification`. Before enabling SMTP, record the approved scope in `CONTROL_PRIVACY_PROVIDER_DECISIONS` and the corresponding role in `CONTROL_PRIVACY_PROCESSING_ROLES`. Local Mailpit permissions apply only to the test environment. Password reset needs `contact_email` and `reset_link`, while security notices need `contact_email` and `security_notification`. Preview messages use the same permissions. YooKassa requires `payment`, `refund` and `fiscal_receipt`. Each entry must list all the categories of that purpose in `data_categories`. A `processing_roles.<purpose>` error identifies a missing or incomplete entry. Blocked providers require no transfer roles.

Visitors choose each counter separately. Consent lasts one year or until withdrawal. The browser stores an identifier, version and expiry in `localStorage`. The browser checks the configuration before sending a new public page. A changed version or new counter requires a new choice. Withdrawal removes the frame, propagates to other tabs and sends `DELETE /api/control/site-analytics/consents`. If the network fails, the browser keeps the ID to retry withdrawal on the next save. After browser data is cleared, server records remain subject to the deployment retention policy.

Counters receive only the public catalog paths `/`, `/plans` and `/plans/{code}` without queries or fragments. The dedicated `/metrics-frame.html` restricts script sources and network destinations. Yandex Metrica disables session replay, click maps and link tracking. GA4 disables advertising features. The measurements and recipient country must match the service configuration. [Metrica setup](https://yandex.ru/support/metrica/ru/code/counter-initialize) [Google consent](https://developers.google.com/tag-platform/security/guides/consent) [Setup and publication](../operations/ENVIRONMENT.en.md#payments-and-website-statistics)

`control:privacy:check` reads the configuration and fails if required periods, roles, provider decisions, residency evidence or security details are missing. The technical inventory does not determine legal retention periods or certify compliance.

## Invitations

`commercial.commercial_account_invitations` stores the normalized recipient email, role, sender, status and expiry. It omits the plaintext token. The export includes invitations sent or accepted by the user and invitations matching their email. Erasure revokes pending invitations to that address and replaces the address with the alias on all matching invitations.

Set `invitation` in `CONTROL_PRIVACY_RETENTION_DAYS`. Without it, cleanup and readiness checks fail. Sending an invitation requires prior approval of the purpose and data categories.
