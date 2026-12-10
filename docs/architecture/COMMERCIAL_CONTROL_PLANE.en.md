# Commercial Control Plane

[Русский](COMMERCIAL_CONTROL_PLANE.md) · English

`apps/control-plane` — a separate Symfony application. It owns the DB `platform_commercial`, schema `commercial`, central users, commercial accounts, catalog, and calculations. Yii Core has separate accounts and DBs. Matching email or UUID does not link the records in the system.

[DB schema](../database/README.en.md) · [Processes](../processes/README.en.md) · [HTTP-contract](../../contracts/openapi/control-plane.yaml)

## User and commercial account

`control_users` stores the user of the office; `commercial_accounts` is the customer to whom subscriptions and financial history belong. Access is linked to `commercial_account_memberships`; contact and payment details are in `billing_profiles`.

Registration through one transaction creates a user `pending_verification`, one-time confirmation, audit, and outgoing event. Email confirmation moves the user to `active`. Passwords and access/token updates are stored as hashes. The update changes the token; reusing a used token revokes the session family. MFA and repeated identity confirmation are described in [security](COMMERCIAL_SECURITY.en.md).

Account creation atomically records it, owner membership, audit, outgoing event, and result of immutability. Changes to owners are serialized through account blocking; delayed triggers prohibit fixation without an active owner. Roles `owner`, `admin`, `billing`, `technical` are verified by `AccountAuthorization`; they do not match with RBAC Core.

## Catalog and permissions

`plans`, `plan_prices`, `plan_features` define a versioned contract. The subscription selects a published price. Published conditions, subscription lines, and released balance are protected by PostgreSQL restrictions. A new price creates a new version with history preservation.

`EffectiveEntitlements` calculates permissions from the current subscription and immutable conditions. There is no separate mutable table `commercial.entitlements`. Usage is independent operational state: periods and counters limit quotas, but do not create payment beyond limits.

## First purchase

1. `CreateSubscription` creates a draft and lines at the published price.
2. `IssueInvoice` issues a statement of account with photos of conditions, details, quantity, currency, and amount in minimum units.
3. `CreatePayment` links the payment to the exact account amount. External attempts are kept separately in `payment_attempts`.
4. A verifiable payment confirmation atomically completes the attempt and payment, activates the subscription, opens the usage period, records the audit, and generates the outgoing event.

A zero account statement creates a historical successful payment without a fictive external attempt. The activation of the subscription is not a arbitrary user HTTP command. The start of the paid period is taken from the confirmed payment; the future time is limited by the current DB time.

## Provider, notifications, and fiscalization

YooKassa supports payment on its page via CBP/card and allowed saved methods. Provider secrets are resolved through `secret_ref` from external configuration and are not stored in payment statements. Real seller settings are required; the adapter code does not prove integration readiness.

The provider's incoming notification is just a message. The incoming queue removes duplicates; the application receives a reliable state through the provider's API and checks the amount, currency, and local IDs. The JSON notifications do not prove payment. The request key is saved for repeated attempts; an undefined timeout does not allow new deductions with a new key.

The network call is performed outside of a financial transaction. The reconciliation restores the balance after an uncertain response or delay. A check has a separate life cycle: a non-zero payment successful is created a fiscal obligation, which the processor sends later with a separate stable key. A check error does not cancel the paid account. Zero payments for checks do not create any obligation.

## Extension and cancellation

The extension account fixes the next period. An early payment funds it, preserving current limits until transition. Upon transition, the old usage period closes, and a new one starts with zero counters.

Payment collection uses only the active saved method of the account. Management of overdue payments handles limited retries, lack of method, discount period, and exhaustion of attempts. The short payment completion time and client discount period are different policies.

Disabling auto-renewal preserves the paid access, preventing new charges and deductions. Unpaid local operations that are allowed are also canceled. Any attempt by the provider to complete the transaction before cancellation is required to be completed successfully before cancellation. The paid next period remains intact. Immediate cancellation of the subscription is a separate action.

Renewal, payment confirmation, expiration, and tariff change follow the same locking procedure. After final expiration, late payment for a regular renewal is recorded in history, but does not cancel the expired subscription.

## Rate change

`subscription_plan_changes` stores the source, replacement, immutable calculation, period boundary, account, and operation status. `ProrationCalculator` calculates shares based on UTC and exact minimal units, rounding up by half. Currency conversion, calculation period change, and transition to equal price do not fall under the current policy.

The increase creates a surcharge, and is applied only after reliable confirmation. The decrease maintains the rights until the end of the paid period. The planner implements the replacement conditions; free access applies at the border, paid access after payment. Late payment of an already issued decrease statement starts a completely new period upon confirmation, it does not open up the old subscription and does not create a second account.

The unpaid replacement can be canceled without an external attempt. An open replacement blocks incompatible cancellation of the original subscription. A similar repeat returns the saved result; the same key with a different request or financial operation is rejected.

If the paid upgrade cannot be applied, it becomes `paid_unapplied`. When YooKassa is fully configured, a refund is reserved; confirmation converts the change into `refunded`. Otherwise, operational restoration is required. `compensation_status` distinguishes `pending`, `recovery_required`, `succeeded`; successful compensation does not delete the financial history.

## Refunds and external compensation

`refunds` and `refund_items` distribute the refund to original lines. Payment blocking and DB restrictions prohibit exceeding the confirmed amount, including competitive requests. A successful refund creates a separate fiscal obligation.

External compensation restores the corresponding shift `paid_unapplied`. Two different active financial operators with recent MFA confirm the same evidence and external transfer. The commercial account owner does not become an operator automatically. Approval fixes the certificate and completes compensation, without sending money or creating a fake provider refund. See [operator order](../operations/EXTERNAL_COMPENSATION.en.md).

## installations and signed rights

`deployments` and `deployment_operations` maintain the desired and confirmed installation state. M2M service data with limited authority defines the installation by the server; the client-provided account ID does not replace this binding.

Commercial generates an immutable Ed25519 certificate. The same source returns the same bytes, signature, and sequence. The new version atomically creates the certificate and `entitlement.issued`; the outgoing queue contains the ID and hash. The closed key is read from an external file; Core receives only trusted open keys.

During initialization, Core verifies the certificate, checks readiness, and reports the applied sequence to M2M. Commercial accepts readiness only for the appropriate operation and document, activates the installation, and removes initial authority. Rejected data and old sequences cannot be restored.

The local provider of the dedicated installation supports creation, update, and deletion of infrastructure; the current Compose does not include it. HTTP Commercial has no Docker socket. Update changes `current_release_id` only after verification in the new environment; there is no automatic rollback to the database. See [preparation of installations](../operations/PROVISIONING.en.md).

Commercial financial events remain in the Commercial database and are not written directly to Core. For the Core deployment credential, deployment, and `GET /api/m2m/billing/events?recipient_contract=1`, Core takes the canonical stream. Financial events are limited to the actual owner of the aggregate, the commercial account, and one confirmed binding of the recipient in this installation. The binding requires the consent of the current Commercial owner and the specified Core account. Revocation by the owner, replacement of the recipient, or removal of consent closes access. See [Notifications](NOTIFICATIONS.en.md).

## Operation and implementation boundaries

`control-scheduler` and `control-outbox-worker` use the image and API settings. The scheduler performs limited tasks and marks activity; the email process captures queue rental and repeats delivery. SMTP allows repetitions: a stable `Message-ID` does not guarantee strictly one-time delivery.

The schema contains licensing and support basics; the table does not prove user scenario readiness. Production infrastructure, DNS/TLS, client activation, automatic rollback, other providers and payment by usage of the current local installation are not confirmed.

HTTP paths and fields match OpenAPI and contract tests. CI performs modular, integration and intersystem checks independently. Working databases are not used for reset.

## Invitations for Commercial Account

`commercial.commercial_account_invitations` stores email invitations. Roles — `admin`, `billing`, `technical`; `owner` is not assigned via invitation. Token — domain-divided HMAC `TokenCodec::invitationToken`; re-posting changes version. Only `token_hash` in DB. Statuses: `pending`, `accepted`, `declined`, `revoked`, `expired`. Partial unique index prevents two pending invitations to one email account; expired transactions are transferred to `expired` upon creation.

API:

- `POST/GET /api/control/accounts/{id}/invitations` — creation and list; creation requires `Idempotency-Key`, `membership.manage` and MFA sensitive action.
- `DELETE .../{invitationId}` — rejection; `POST .../{invitationId}/resend` — new token and period, previous is invalid.
- `POST /api/control/invitations/preview` — public minimum: organization, role, status, period, masked email; state remains unchanged.
- `POST /api/control/invitations/accept|decline` — only the newly logged-in user with confirmed matching email. Transaction acceptance: account → invitation → membership. Reuse, foreign email, expired/revoked token are rejected. Active membership does not change role; it is not created until acceptance.

The letter is put into queue with event `commercial_account.invitation_requested`, without email and token in the content. `InvitationEmailProcessor` restores `/invitation#token=…` from ID/version and sends via SMTP for purpose `control_account_invitation`. Without a confirmed provider decision, sending is prohibited.

Critical RBAC protection: `MembershipService::add()` checks permissions within the transaction after locking the account, considering current and new roles. Another role of active participant gives 409 — requires PATCH. The same role is idempotent; addition does not lower the owner, the last owner is protected.
