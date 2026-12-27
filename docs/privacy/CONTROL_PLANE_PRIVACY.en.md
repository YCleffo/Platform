# Boundary of personal data Control Plane

[Русский](CONTROL_PLANE_PRIVACY.md) · English

`ControlPlane/Privacy` operates directly with the Commercial DB and does not depend on the Yii Core DB. The commercial account is an organizational and accounting area, not a subject of personal data. The subject may be a Control User, the contact person of the payer, or another person in the immutable financial snapshot. The own export is allowed by ID Control User; it does not export data of all people in the commercial account.

| Storage | Personal data | Output: Export and storage |
| --- | --- | --- |
| `control_user_passkeys` | Label, WebAuthn credential ID and public key, timestamps | Export includes only the internal ID, label and timestamps. Erasure removes the record subject to applicable holds |
| `control_users` | Email, status, identity timestamps, password hash | Only secure personal fields; hash is not exported. Pseudonymization requires approved policy and no financial relationship |
| `control_sessions`, update history | Hashes of tokens and IP, User-Agent, security timestamps | Only safe statuses and times. Expired sessions and associated history are cleared in batches after the approved time and check of destruction restrictions |
| Email confirmations | Token hash and duration | Hash not uploaded. Clearing after expiration and additional approved time |
| `commercial_account_memberships` | User connection and account, role | Only own memberships. The single active owner blocks destruction until ownership is transferred |
| `billing_profiles` | Contact name/email, legal entity, tax and address fields | Contacts are uploaded when the sender's email matches. Destruction clears the matching modified contacts while preserving the business profile |
| `invoices`, `receipts` | Immutable contact snapshots on invoices and receipts | Only fields matching the subject are exported. The separate `financial_documents` retention category applies |
| Payment and fiscal records | Provider links, amounts, payment proof and fiscalization | Financial policy of storage is required. Deleting the user does not remove these records |
| `checkout_acceptances`, `legal_publications` | Author, attempt, version, offer acceptance time and separate recurring instruction | Immutable snapshots. Only merchant details and document text appear in the public version |
| `receipt_fiscal_data` | Time with offset, storage and document numbers, fiscal signature, register and tax system | The payment or refund receipt belongs to the source account. The API checks `account.read` |
| `integration_secrets` | Encrypted shop and report credentials | Each service and identifier has a separate context. The operator sees whether a key exists |
| `site_analytics_consents` | Hash of a random ID, counter, version, grant, expiry and withdrawal timestamps | Browser-level choice. This table has no account link or stored IP address |
| `audit_events` | ID of performer/resource, limited permitted metadata | Only addition via normal path; controlled cleanup by time and deletion restrictions |
| `outbox_events` | Confirmation ID and delivery metadata | New events are stored only with ID; recipient is read from Control User before sending. Migration 021 removes previous recipients from the queue and clears published email data. Cleanup of completed and unprocessed events is limited by policy |
| Independence and frequency limitation | Request hash or network indicators | Hashes do not appear in the own export. Approved timelines and limited cleanup |

`ControlPersonalDataExporter` combines typed providers for personal, security, and Commercial information, records the event of bodyless response. `ControlUserErasure` is disabled until policy setup is approved. When enabled, it checks the active destruction prohibition and exclusive ownership, deletes security data, revokes membership, clears matched modified contacts, and disables account details.

For a linked account's financial history, the personal connection remains with result `partially_completed`; without it, email is replaced by a stable pseudonym. Pseudonymization does not equate to anonymity: references in documents, audits, and other records may remain.

Set `financial_documents` in the `CONTROL_PRIVACY_RETENTION_DAYS` JSON object to the approved financial document retention period as a positive integer number of days. There is no default. When the field is absent, `control:privacy:check` reports `retention.financial_documents`. The period for editable billing contacts in `CONTROL_PRIVACY_BILLING_CONTACT_RETENTION_DAYS` does not apply to documents.

The period is used for readiness checks. Until the starting event and handling of expired documents are approved, the system preserves financial history without calculating a destruction date. The scheduler and `control:security:cleanup --category=all` exclude this category. An explicit `--category=financial_documents` is rejected both in dry runs and with `--execute`.

`control:security:cleanup` defaults to a dry run, accepts a category and bounded batch size, and reports only counts. Each eligible category requires an approved positive duration. Production deployments must restrict the command by operator role and database privileges, protect backups and reapply deletions after restoration.

Verified own export: `GET /api/control/privacy/me/export`, response `no-store`. Approved destruction initiates a privileged operator through `control:privacy:erase`. Until the policy flag and explicit identity/contact dates, it is blocked. Zero days means approved deletion by event; positive date requires an earlier established date `archived_at` that has already passed.

Installation separately sets `control_privacy_processing_roles` for operator purposes or processing on request, and retains external references to requests/contracts. Providers, primarily YooKassa and SMTP, require approved inventory of recipients and transfers. Specific mail, payment, refund, and invoice gateways verify target, category, country, reference for proof, and notification status for foreign transfer before the outgoing request.

For each permitted provider, `control:privacy:check` matches purposes against `CONTROL_PRIVACY_PROCESSING_ROLES`. SMTP requires `control_email_verification`, `control_account_invitation`, `control_password_reset` and `control_security_notification`. Refund review notices also require `control_refund_review_notification` with `contact_email` and `refund_review_notification`. Before enabling SMTP, record the approved scope in `CONTROL_PRIVACY_PROVIDER_DECISIONS` and the corresponding role in `CONTROL_PRIVACY_PROCESSING_ROLES`. Local Mailpit permissions apply only to the test environment. Password reset needs `contact_email` and `reset_link`, while security notices need `contact_email` and `security_notification`. Preview messages use the same permissions. YooKassa requires `payment`, `refund` and `fiscal_receipt`. Each entry must list all the categories of that purpose in `data_categories`. A `processing_roles.<purpose>` error identifies a missing or incomplete entry. Blocked providers require no transfer roles.

Visitors choose each counter separately. Consent lasts one year or until withdrawal. The browser stores an identifier, version and expiry in `localStorage`. The browser checks the configuration before sending a new public page. A changed version or new counter requires a new choice. Withdrawal removes the frame, propagates to other tabs and sends `DELETE /api/control/site-analytics/consents`. If the network fails, the browser keeps the ID to retry withdrawal on the next save. After browser data is cleared, server records remain subject to the deployment retention policy.

Counters receive only the public catalog paths `/`, `/plans` and `/plans/{code}` without queries or fragments. The dedicated `/metrics-frame.html` restricts script sources and network destinations. Yandex Metrica disables session replay, click maps and link tracking. GA4 disables advertising features. The measurements and recipient country must match the service configuration. [Metrica setup](https://yandex.ru/support/metrica/ru/code/counter-initialize) [Google consent](https://developers.google.com/tag-platform/security/guides/consent) [Setup and publication](../operations/ENVIRONMENT.en.md#payments-and-website-statistics)

`control:privacy:check` — read-only verification; incomplete durations, roles, provider statuses, residency, and security details result in rejection. This technical inventory does not establish a legal duration or confirm compliance with requirements.

## Invitations

`commercial.commercial_account_invitations` contains normalized recipient email, role, sender, status, and duration. The open token is not stored. Export of the subject includes invitations where he is the sender, accepted or invited. Deletion removes waiting invitations to his address and pseudonymizes the email.

Storage category `invitation` is set through `CONTROL_PRIVACY_RETENTION_DAYS`; without a value, cleanup and readiness checks do not pass. Outgoing invitation email requires separately approved targets and categories; no automatic approval.
