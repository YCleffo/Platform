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
| `invoices`, `receipts` | Unchangeable contact photos of account and receipt | Only matching contact fields with the subject. Financial documents are preserved; the duration is not generated |
| Payment and fiscal records | Provider links, amounts, payment proof and fiscalization | Financial policy of storage is required. Deleting the user does not remove these records |
| `audit_events` | ID of performer/resource, limited permitted metadata | Only addition via normal path; controlled cleanup by time and deletion restrictions |
| `outbox_events` | Confirmation ID and delivery metadata | New events are stored only with ID; recipient is read from Control User before sending. Migration 021 removes previous recipients from the queue and clears published email data. Cleanup of completed and unprocessed events is limited by policy |
| Independence and frequency limitation | Request hash or network indicators | Hashes do not appear in the own export. Approved timelines and limited cleanup |

`ControlPersonalDataExporter` combines typed providers for personal, security, and Commercial information, records the event of bodyless response. `ControlUserErasure` is disabled until policy setup is approved. When enabled, it checks the active destruction prohibition and exclusive ownership, deletes security data, revokes membership, clears matched modified contacts, and disables account details.

For a linked account's financial history, the personal connection remains with result `partially_completed`; without it, email is replaced by a stable pseudonym. Pseudonymization does not equate to anonymity: references in documents, audits, and other records may remain.

`control:security:cleanup` works by default without deletion, accepts category and limited batch size, only displays counters. `control_privacy_retention_days` contains verified positive durations; unknown category blocks action. Database lifecycle configuration does not separate roles. Production installation must limit the command by role as operator/BDB and protect copies and destruction after restoration.

Verified own export: `GET /api/control/privacy/me/export`, response `no-store`. Approved destruction initiates a privileged operator through `control:privacy:erase`. Until the policy flag and explicit identity/contact dates, it is blocked. Zero days means approved deletion by event; positive date requires an earlier established date `archived_at` that has already passed.

Installation separately sets `control_privacy_processing_roles` for operator purposes or processing on request, and retains external references to requests/contracts. Providers, primarily YooKassa and SMTP, require approved inventory of recipients and transfers. Specific mail, payment, refund, and invoice gateways verify target, category, country, reference for proof, and notification status for foreign transfer before the outgoing request.

`control:privacy:check` — read-only verification; incomplete durations, roles, provider statuses, residency, and security details result in rejection. This technical inventory does not establish a legal duration or confirm compliance with requirements.

## Invitations

`commercial.commercial_account_invitations` contains normalized recipient email, role, sender, status, and duration. The open token is not stored. Export of the subject includes invitations where he is the sender, accepted or invited. Deletion removes waiting invitations to his address and pseudonymizes the email.

Storage category `invitation` is set through `CONTROL_PRIVACY_RETENTION_DAYS`; without a value, cleanup and readiness checks do not pass. Outgoing invitation email requires separately approved targets and categories; no automatic approval.
