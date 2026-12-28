# Commercial Control Plane

[Русский](COMMERCIAL_CONTROL_PLANE.md) · English

`apps/control-plane` — a separate Symfony application. It owns the DB `platform_commercial`, schema `commercial`, central users, commercial accounts, catalog, and calculations. Yii Core has separate accounts and DBs. Matching email or UUID does not link the records in the system. For [personal Platform sign-in](AUTHENTICATION_AUTHORIZATION.en.md#personal-platform-sign-in), the Control Plane confirms the user identifier and parent session status through its API. Core owns the profile, personal workspace and workspace permissions.

[DB schema](../database/README.en.md) · [Processes](../processes/README.en.md) · [HTTP-contract](../../contracts/openapi/control-plane.yaml)

## User and commercial account

`control_users` stores cabinet users. `commercial_accounts` represents customers that own subscriptions and financial history. `commercial_account_memberships` links a user to an account. `billing_profiles` stores contact and billing details. `saved_payment_methods` stores saved payment methods with a reference to the provider.

Registration creates the user in `pending_verification`, the one-time verification record, an audit entry, and an outbox event in one transaction. Email verification moves the user to `active`. Passwords and tokens are stored as hashes. For bearer authentication, reuse of a rotated refresh token revokes the session family. The browser cabinet uses a separate cookie session. [Sessions and MFA](COMMERCIAL_SECURITY.en.md)

Account creation records the account, owner membership, audit entry, outgoing event and idempotent result in one transaction. Ownership changes lock the account. Deferred triggers prevent a commit without an active owner. `AccountAuthorization` checks the commercial roles `owner`, `admin`, `billing` and `technical` independently of Core RBAC.

When a user picks a plan, the cabinet requests `GET /api/control/accounts?permission=billing.manage`. The server checks active membership and billing permissions before counting `total` and paging the results. The regular account list and switcher remain unfiltered. A single match opens billing directly. With several matches the user chooses the account, and with no matches they can create an account. Only the selected account's billing page receives `planPrice`. If the catalog no longer offers that price, the user selects another one explicitly. Refreshing the profile preserves their selection.

By default, `GET /api/control/accounts/{accountId}` returns the original permissions. The shared client adds `?include=manage_account` on initial load and refresh to request `permissions.manage_account`. Unsupported values for `include` or `permission` return HTTP 422. Owners and administrators can confirm the catalog in the account overview. Owners can also confirm it in billing. `POST /api/control/accounts/{accountId}/onboarding/catalog-reviewed` checks `account.manage`, an active billing profile and the `catalog_selection_pending` state before moving the account to `ready_for_subscription`. The `billing` role's `billing.manage` permission alone does not grant catalog confirmation.

## Catalog and permissions

`plans`, `plan_prices`, `plan_features` define a versioned contract. The subscription selects a published price. Published conditions, subscription lines, and released balance are protected by PostgreSQL restrictions. A new price creates a new version with history preservation.

The `module.<code>` keys of a plan list the Core modules it allows. A plan without such keys does not restrict modules. The first key turns on the strict rule, so a new plan version must list every paid module. [Core rules](CORE_INVARIANTS.en.md#installation-limits-and-optional-features)

`EffectiveEntitlements` calculates permissions from the current subscription and immutable conditions. There is no separate mutable table `commercial.entitlements`. Usage is independent operational state: periods and counters limit quotas, but do not create payment beyond limits.

## First purchase

1. `CreateSubscription` creates a draft and lines at the published price.
2. `IssueInvoice` issues an invoice with snapshots of the terms, billing details, quantity, currency, and amount in minor units.
3. `CreatePayment` ties the payment to the exact invoice amount. External attempts are stored separately in `payment_attempts`.
4. Authoritative payment confirmation atomically completes the attempt and payment, marks the invoice as paid, activates the subscription, opens the usage period, and records the audit and outbox event.

A zero-amount invoice creates a successful payment record without an external attempt. The confirmed payment supplies the start of the paid period, capped at the current database time.

The cabinet restores an unfinished purchase and shows history through `GET /api/control/accounts/{accountId}/billing-state`. The history projection includes invoices, payments, and plan changes. Separate routes provide payment, refund, and receipt details. The `account.read` permission covers the summary and billing contact details. Updating billing details and performing financial operations requires `billing.manage`. [HTTP contract](../../contracts/openapi/control-plane.yaml)

`IssuedInvoiceWriter` records billing and line snapshots, the amount due, the audit entry, and `invoice.issued` in one transaction. First purchases, renewals, and plan changes use the same writer with their own pricing and idempotency rules.

Cabinet analytics requests `GET /api/control/accounts/{accountId}/analytics?currency_breakdown=1` and displays `billing.by_currency`. Monthly recurring value, payments, and open invoices are grouped in the minor units of each currency. Annual prices are prorated to a month and the total is rounded after aggregation per currency. The original amount fields still report the active subscription's currency.

## Provider, notifications, and fiscalization

Commercial stores merchant settings per installation. `PaymentProviderRegistry` registers `PaymentProvider` adapters tagged `control.payment_provider`. Each adapter declares currencies, methods, shop verification and gateways for payments, refunds and receipts. To add an acquirer, implement this contract and verify its notifications. Each attempt identifies the original shop. Reconciliation and refunds use that shop after an operator changes the active connection. Missing or ambiguous providers block the operation.

YooKassa accepts RUB via SBP and bank cards on its hosted page. The acquirer handles card networks. The catalog can contain other currencies. The cabinet reads available methods per currency, saving eligibility, shop mode and publication version from `billing-state.payment_providers`. [Operator setup](../operations/ENVIRONMENT.en.md#payments-and-website-statistics)

For a verified shop, `checkout` requires `offer_version`. Saving a card requires a separate `recurring_version`. The server validates both against the current publication for a new attempt. `checkout_acceptances` records the customer, attempt, version and confirmation time. Resuming a pending attempt preserves the shop, method, consent and request key. Older CLI-configured shops may have no publication until an operator verifies them.

The customer chooses whether to save a card. For `sbp` the client sends `save_payment_method=false`. To resume checkout, the client loads the payment and continues the open attempt from `attempts` with its existing `method_type`. A `pending` response with `confirmation.url` allows opening the payment page. For `waiting_for_capture` or a pending response without a link, the customer can check the status. A zero-value invoice can settle without contacting the provider.

Payment, refund and receipt reconciliation gives priority to the oldest check, using creation time until the first check. The payment attempt check is recorded before contacting the provider so a timeout does not block the queue.

When the merchant returns `pending` or `waiting_for_capture` after a notification, the service verifies the reference, metadata, amount and currency. It stores the reference internally in `observed_provider_payment_id`. Checkout, renewal and reconciliation use GET for that payment. Its reference cannot be replaced and the attempt cannot be closed as missing. A subsequent read confirms the binding. Subscription changes still require confirmed payment. Reconcile outstanding observations before reverting `Version20261227000400`.

When the payment creation response is lost, an unbound attempt receives `reconciliation_status=pending_reconciliation`. If the worker stops before recording the failure, the next scheduled run includes the attempt. An empty search within the idempotency window leaves the attempt open for the original response. The scheduler searches the original merchant's payments for the internal `metadata.attempt_id`, saving its progress between pages. A single match requires a separate payment lookup. Ambiguous results, a provider without lookup support or no match after the idempotency window lead to `manual_review`. A temporary provider failure keeps the attempt in automatic reconciliation regardless of its age. A verified webhook can resolve either state. The system never automatically creates another payment with a new key.

A definitive rejection of a repeat with the same key does not prove that the first request created no payment. The attempt closes with the rejection code only when a complete provider search finds nothing. Otherwise it stays in reconciliation.

Under Payment reconciliation, a financial operator with recent MFA enters the provider payment ID. Control Plane verifies its link to the original attempt using the scheduler's checks. The operator cannot set the payment result. If the request never reached the provider, the operator selects “Close: provider has no payment”: after the retry window Control Plane searches all pages again, closes the attempt with `provider_payment_not_found`, and the invoice can be paid again. A failed search or several matches leave the attempt open. The `platform_financial_backlog_items` metric reports refund requests (`refund_review`) and attempts in manual review (`payment_review`). The customer portal displays the review status. During the first 24 hours a billing manager can explicitly continue the same uncertain YooKassa checkout when the payment attempt has a future `resume_until`. The client refreshes the payment and posts an empty object to `/api/control/accounts/{accountId}/payments/{paymentId}/attempts/{attemptId}/resume`. The server rechecks recent MFA, account permission, shop, original agreements, method and deadline. It reuses the stored provider key and payment parameters. A different or closed attempt, manual review, provider evidence, automatic renewals and expired requests cannot create another payment through this action. A missing or null deadline provides no retry option. If a verified YooKassa webhook settles the attempt while the request is in flight, the server returns the final attempt status without a checkout link. A late `pending` response cannot reopen it.

After 24 hours an attempt without a provider reference can no longer issue a payment creation request, including automatic renewal. If the original merchant dashboard supplies the reference, an operator can run `php bin/console control:payments:reconcile-yookassa --attempt-id=<UUID> --provider-payment-id=<ID>`. The command fetches the payment from the original merchant account and checks the reference, metadata, amount and currency before binding it. The attempt remains open until authoritative confirmation.

After a confirmed attempt cancellation the customer can explicitly start a new payment attempt for the unpaid invoice. If the response is lost, the client checks the current state and reuses the original `Idempotency-Key` for the same request. After a reload, the server resumes the existing attempt with its original payment method and provider key.

Set `CONTROL_YOOKASSA_RETURN_URL` to the absolute URL of `/payments/return` on the customer site. The server adds `paymentId` to the query while preserving other parameters and the fragment. The page uses the current session, including in another tab. After sign-in it calls `GET /api/control/me/payments/{paymentId}/return`. Only current members with `billing.manage` can read the status. A missing identifier or inaccessible payment leaves a path back to the account list. The page ignores status parameters in the URL. The response carries `Cache-Control: no-store`. A verified provider event or reconciliation determines the payment status.

The page displays the status recorded by Commercial. Customers can check again while confirmation is pending. Returning to the site never changes a payment or activates a subscription. Settlement relies on a verified provider response.

The provider's incoming notification is just a message. The incoming queue removes duplicates; the application receives a reliable state through the provider's API and checks the amount, currency, and local IDs. The JSON notifications do not prove payment. The request key is saved for repeated attempts; an undefined timeout does not allow new deductions with a new key.

Network calls run outside financial transactions. Reconciliation recovers the result after an uncertain response or failure. With fiscalization enabled, settlement of a nonzero provider payment creates a fiscal obligation. After commit, the processor can submit the receipt immediately with a separate stable key. The scheduler reconciles and processes remaining obligations. A receipt submission failure leaves the invoice paid.

The cabinet reads receipts from `/api/control/accounts/{accountId}/payments/{paymentId}/receipt` and `/api/control/accounts/{accountId}/refunds/{refundId}/receipt`. Access checks use the source account. Each refund has its own receipt. `receipt_fiscal_data` stores the register details and registration time offset. The seller snapshot comes from the accepted publication. Renewals use the publication linked to the saved payment method.

The HTML file includes the same items and details as the receipt dialog, embedded Cyrillic Inter, print styles and a test shop label when applicable. A QR code requires a confirmed RUB receipt with registration time, fiscal storage number, fiscal document number and fiscal signature. Historical records can have partial details. Buyer data stays in billing. The cash register sends the electronic receipt by email.

## Publications and website statistics

`legal_publications` retains immutable snapshots of the merchant profile and six documents in Russian and English. Identical content shares an ID. Before connecting a shop, the operator can publish the documents with `publish_documents`. The public list at `/legal` shows publications for active integrations and the latest version before a shop is connected. Each version is available at `/legal/{id}/{document}`. Direct links keep working for previous versions. The templates live in [Legal/Documents](../../apps/control-plane/src/Legal/Documents/). After a text change, the operator confirms the relevant integration settings again.

`SiteMetrics` registers adapters tagged `control.site_metric`. The server checks identifiers, transfer approvals and reporting credentials. A new provider needs a `SiteMetricProvider` implementation, its settings fields and a handler in `public/metrics-frame.js` with appropriate CSP restrictions. Public catalog pages load explicitly approved counters in individual sandboxed frames. The public API returns only counter identifiers, the website and configuration versions. [Data processing](../privacy/CONTROL_PLANE_PRIVACY.en.md)

## Extension and cancellation

The renewal invoice sets the next service period. Early payment funds it while preserving the current period until the transition. At the boundary the old usage period closes and the new counters start at zero. `PaymentCreator` settles a zero-total renewal locally without a saved payment method or a provider call. Such an invoice does not make the subscription past due.

Collection uses an active saved method belonging to the account. Dunning handles bounded retries, missing payment methods, the grace period, and the exhaustion of attempts. Closing a failed attempt and updating collection commit in one transaction. The counter and event for an attempt are recorded when it leaves `pending`. An unexpected failure of one invoice does not stop the others: the invoice is deferred with a growing delay of up to one hour, and its unfinished attempt is later reconciled with the provider instead of being replaced by a new one. A method the shop does not support is handled like a missing one. The payment completion window and the billing grace period are separate policies.

Disabling auto-renewal preserves the paid access, preventing new charges and deductions. Unpaid local operations that are allowed are also canceled. Any attempt by the provider to complete the transaction before cancellation is required to be completed successfully before cancellation. The paid next period remains intact. Immediate cancellation of the subscription is a separate action.

Renewal, payment confirmation, expiration, and tariff change follow the same locking procedure. After final expiration, late payment for a regular renewal is recorded in history, but does not cancel the expired subscription.

## Rate change

`subscription_plan_changes` stores the source, replacement, immutable calculation, period boundary, account, and operation status. `ProrationCalculator` calculates shares based on UTC and exact minimal units, rounding up by half. Currency conversion, calculation period change, and transition to equal price do not fall under the current policy.

An upgrade that requires an additional charge takes effect after authoritative payment confirmation. An upgrade with a zero additional charge takes effect immediately. A downgrade preserves access until the end of the paid period. The scheduler prepares the replacement. A free replacement takes effect at the period boundary, and a paid replacement takes effect after payment. Late payment of an issued downgrade invoice starts a full new period at confirmation, keeps the source subscription closed, and uses the issued invoice.

Renewal dates use the UTC day of the first usage period. Short months clamp the date to the last day, and the original day returns when the next month permits it. An upgrade preserves the billing cycle and a downgrade starts a new one. Existing invoices retain their recorded dates.

At the period boundary an unpaid upgrade can no longer take effect. If no external attempt is pending, the scheduler cancels it and invoices the current plan in one transaction. Preparing renewals in advance preserves the entire upgrade payment window. Pending external payments require reconciliation. Until it finishes, or until an unapplied payment is refunded, the current subscription does not end: once the attempt is cancelled, the scheduler issues the renewal invoice.

The unpaid replacement can be canceled without an external attempt. An open replacement blocks incompatible cancellation of the original subscription. A similar repeat returns the saved result; the same key with a different request or financial operation is rejected.

If the paid upgrade cannot be applied, it becomes `paid_unapplied`. When the original provider can issue a refund, the system reserves it. Confirmation moves the change to `refunded`. Otherwise, operational restoration is required. `compensation_status` distinguishes `pending`, `recovery_required`, `succeeded`; successful compensation does not delete the financial history.

## Refunds and external compensation

`refunds` and `refund_items` allocate a refund to the original lines. Payment locks and database constraints keep concurrent refunds within the confirmed amount. With fiscalization enabled, a successful refund creates a separate fiscal obligation.

Control Plane respects the [YooKassa idempotency window](https://yookassa.ru/developers/using-api/interaction-format). Replays with the same key are limited to 24 hours after approval or creation of an automatic compensation. Network errors do not extend the window. When the provider refund ID is known, reconciliation reads its status. Otherwise, after the window closes, Control Plane searches the original merchant’s [refund list](https://yookassa.ru/developers/api) by payment ID and the `Refund <UUID>` description. A match must be unique across all pages. Incomplete, empty or ambiguous results require manual review. Transient network failures stay queued.

One worker at a time can send or reconcile a refund. The `RefundProviderGateway::createRefund` adapter calls `beforeDispatch` exactly once after checking the configuration and resolving credentials, immediately before the POST. The callback rechecks eligibility after waiting for locks, records the attempt and checks the deadline again after commit. An exception prevents dispatch. Another worker skips the request while it is in flight. Provider notifications are handled independently.

The amount remains reserved until the outcome is confirmed. The `refund_review` metric includes both approval requests and manual reconciliation. For a `manual_review` row, a financial operator with recent MFA selects “Verify refund with provider” and supplies the original merchant’s refund ID. `POST /api/control/finance/refund-requests/{refundId}/reconcile` retrieves the status and checks the payment, local refund identity, amount and currency. The operator cannot set the outcome. Unconfirmed refunds cannot be resubmitted or automatically canceled, and the reservation is retained.

A late webhook can settle the refund. The provider response must identify the refund named in the notification and come from the original merchant account for the payment. If the refund ID is already bound, the server uses the original merchant even after a change of active merchant. Both manual reconciliation and webhook processing reject a local marker that contradicts an existing binding.

Manual review details show the time of a completed search when the full refund list for the original payment contained no marker for the request. This does not prove that the provider has no refund. The transition to manual review and the `refund.lookup.marker_not_found` event are recorded atomically. Only financial operators can read `marker_not_found_at` in `GET /api/control/operator/refund-requests`. No time is displayed for incomplete or ambiguous searches or where no evidence exists for the current review. Opening the details does not contact the provider.

An unbound refund is eligible for an absence check only after the original dispatch window closes and at least 24 hours after the latest submission. The server records `missing_check_after` immediately before each POST in case the process crashes. When the outcome remains unknown, the full 24-hour wait starts from the recorded transport failure. Preparation without dispatch and read-only lookups leave the deadline unchanged. The POST retry window never extends. For unresolved historical attempts that shared a timestamp with lookups, the upgrade takes the later of the last recorded attempt and the original dispatch deadline capped at upgrade time. The 24-hour wait starts from that conservative bound.

A Control Plane administrator with an active financial grant and recent MFA confirms the action when `can_close_missing=true`. The requester cannot close their own request. Organization ownership alone does not grant this permission. The command `POST /api/control/finance/refund-requests/{refundId}/close-missing` reads all pages of the original merchant's refund history for the payment again. Every refund must match a different local record by identifiers, amount, currency and status. Errors, unknown refunds, incomplete histories or revoked permissions block closure. Once absence is confirmed, the server marks the request `canceled` and audits the decision in one transaction. Repeating the command creates no new cancellation event or transfer.

Closing an ordinary customer request releases its reservation. System compensations for plan changes include `plan_change_id` in the operator queue. The `paid_unapplied` debt remains outstanding after closure. It blocks new customer requests, approval and dispatch of older customer requests, including after a definitive provider rejection or restoration of fiscal settings. The scheduler moves the canceled compensation to `recovery_required` for external settlement verification. It never automatically repeats a transfer.

A webhook or a complete payment history check can reveal success after closure. The server checks all requests previously closed for absence, even when the provider already accepted the replacement or the operator is reviewing another payout. Each verified discrepancy enters `refund_late_conflicts`, blocks new payouts on that payment and appears in the operator queue with `late_provider_conflict=true`. The server records an accepted replacement without resubmitting it, including after the POST window closes. Two verified payouts with the same marker remain in the conflict history even if one disappears from a later list. After discovering a new payout, the operator repeats the check before releasing an absent replacement or completing the review. The original payout must match the evidence and the full merchant history.

When `can_resolve_late=true`, a financial administrator with recent MFA, independent of the requester, sends an empty object to `POST /api/control/finance/refund-requests/{refundId}/resolve-late`. The server retrieves the full history and the individual refund again, checking the payment, merchant, amount, currency, status and original marker. Ambiguity, insufficient payment or line balance, or a proposed or approved external transfer leaves the case open. A second financial operator can reject an incorrect external proposal. Two actual payouts require separate investigation.

The original `canceled` record remains immutable. After verification the server creates one linked `succeeded` entry with the original lines, accounts for it in the balance and applies the usual receipt rules. A replay returns the same ID. A duplicate webhook with the original marker cannot create another payout. For a plan change, the scheduler counts the linked entry as provider settlement.

Technical reconciliation events, including `refund.late_provider_conflict`, remain in the internal audit log. The account journal publishes only `refund.requested`, `refund.approved`, `refund.rejected`, `refund.canceled` and `refund.succeeded` with the date, amount, currency and any separately published rejection reason. Operator IDs, `correlation_id` and internal codes are hidden. Account analytics counts the same public events. Operator requests to reconcile a payment or confirm its absence stay internal. Financial events omit the correlation ID, and payment attempts omit internal failure details.

An owner can disable automatic renewal independently of a refund. A customer request requires `billing.manage` and recent MFA. It reserves funds with `pending` and `review_status=requested`. Under Refund requests, a different user with an active financial operator grant and recent MFA checks eligibility under the refund rules and applicable law. The decision is audited. The scheduler can send the customer refund to the provider only after `approved`. Declining sets `rejected` and `canceled`. A replay of the same decision by the same operator is safe. System compensations and transactions predating this review have `review_status=null`.

To decline a request, the operator form requires a one-line explanation for the customer of up to 500 characters. The `customerReason` field sent to `/reject` is immutable. The customer's refund details display only `customer_rejection_reason`. Older records and empty requests from earlier clients keep a `null` value. Internal reasons and notes stay private.

On submission Commercial queues a `refund.review_notification_requested` outbox event for each active financial operator with a verified address except the requester. A replay with the same key queues no additional mail. Before sending, `control:outbox:process-email` checks access, verified address and pending review again. Obsolete notices are consumed without sending. The bilingual notice directs operators to Refund requests and contains no customer data, amount, identifiers or decision links. Failed delivery uses the shared retry policy with a stable Message-ID. [SMTP permissions](../privacy/CONTROL_PLANE_PRIVACY.en.md)

The payment's `refundable_minor` accounts for refund amounts in `pending` and `succeeded` states. The available amount is zero before provider settlement, when fiscal configuration is incomplete, while a `paid_unapplied` obligation is outstanding or when an external compensation claim is `proposed` or `approved`. A replay with the same key and payload returns the existing record.

The customer portal calculates the remaining balance of each line in minor units. If 1,500 remains on a line of two units priced at 1,000 each, the form offers 1,000 first. The remaining 500 requires a separate refund and confirmation. A `201` response means the request was created. Its `status` specifies the result.

For external compensation of a `paid_unapplied` plan change, two distinct active financial operators with recent MFA verify the same completed transfer. Commercial account ownership does not grant operator privileges. If a system refund or a previously approved customer request for the payment was closed, the server fetches the complete refund history for the payment before the proposal and again before approval. Before approval it verifies both active operator grants, original payment, merchant configuration revision and all matching records in a transaction. The debt remains outstanding if the result is uncertain. Approval records the evidence and completes compensation without a new payout. See the [operator procedure](../operations/EXTERNAL_COMPENSATION.en.md).

## installations and signed rights

`deployments` and `deployment_operations` maintain the desired and confirmed installation state. M2M service data with limited authority defines the installation by the server; the client-provided account ID does not replace this binding.

Commercial generates an immutable Ed25519 certificate. The same source returns the same bytes, signature, and sequence. The new version atomically creates the certificate and `entitlement.issued`; the outgoing queue contains the ID and hash. The closed key is read from an external file; Core receives only trusted open keys.

Collection for the next period starts after the current one ends. To keep an installation entitled meanwhile, rights of a subscription with automatic renewal stay valid for `CONTROL_RENEWAL_SETTLEMENT_GRACE_SECONDS` plus `CORE_ENTITLEMENT_SYNC_INTERVAL_SECONDS` after the period end. The set of rights, `billing_status` and `grace_until` do not change. Without automatic renewal the rights end with the period. An expired or cancelled subscription grants no rights.

During initialization, Core verifies the certificate, checks readiness, and reports the applied sequence to M2M. Commercial accepts readiness only for the appropriate operation and document, activates the installation, and removes initial authority. Rejected data and old sequences cannot be restored.

The local provider of the dedicated installation supports creation, update, and deletion of infrastructure; the current Compose does not include it. HTTP Commercial has no Docker socket. Update changes `current_release_id` only after verification in the new environment; there is no automatic rollback to the database. See [preparation of installations](../operations/PROVISIONING.en.md).

Core reads a projection of Commercial events for its inbox through `GET /api/m2m/billing/events?recipient_contract=1`. The projection takes allowlisted event types and fields from the Commercial outbox. Requests without the version parameter receive an empty page. Reading requires `entitlements.read`. Confirmation and revocation from Core also require `usage.write`. The credentials identify the deployment. The actual account that owns the financial aggregate and the deployment's single confirmed recipient binding restrict delivery.

The binding requires consent from an active Commercial account owner and the specified Core account. Loss of owner eligibility, recipient replacement, or withdrawal of consent ends access. Confirmation sets the starting cursor for eligible delivery. Confirmation and page reads use a brief outbox lock to wait for writes already in progress. Core stores its own notifications and cursors. Invoices, payments, refunds, and subscriptions remain in Commercial. [Notifications](NOTIFICATIONS.en.md) · [HTTP contract](../../contracts/openapi/control-plane.yaml)

Core presents subscription expiry through `subscription.expired`. The internal dunning exhaustion and former combined expiry events remain in Commercial history. An unsuccessful collection attempt has its own `subscription.renewal_collection_failed` event.

## Operation and implementation boundaries

`control-scheduler` and `control-outbox-worker` use the image and API settings. The scheduler performs limited tasks and marks activity; the email process captures queue rental and repeats delivery. SMTP allows repetitions: a stable `Message-ID` does not guarantee strictly one-time delivery.

[DeploymentEntitlementIssuer](../../apps/control-plane/src/Entitlement/Application/DeploymentEntitlementIssuer.php) stores signed deployment entitlements in `commercial.deployment_entitlement_documents`. Deployment updates read `commercial.releases`.

Production infrastructure, DNS/TLS, activation at customer sites, automatic rollback, additional providers and usage-based billing require separate verification.

HTTP paths and fields match OpenAPI and contract tests. CI performs modular, integration and intersystem checks independently. Working databases are not used for reset.

### Reserved licensing and release tables

Five tables in the `commercial` schema remain in the migrations for compatibility with existing installations. Commercial application services neither populate them nor use them to grant access. Purchases, renewals and deployment updates should leave these tables untouched.

| Table | Purpose and lifecycle |
| --- | --- |
| `licenses` | Subscription or perpetual account license with a validity period and installation limit. The database prevents deletion and records revocation in `revoked_at`. |
| `maintenance_contracts` | Support periods for a specific license. Each period has a start and an end. The database prevents deletion. |
| `license_installations` | Installation bindings for a license. Only bindings without a revocation date count toward the limit. |
| `issued_entitlement_documents` | Immutable history of signed license documents with a unique sequence per installation. |
| `release_entitlements` | Feature requirements for each release. Only drafts accept changes. Publishing or retiring the release preserves its requirements. |

The [licensing migration](../../apps/control-plane/migrations/Version20260924000400.php) and [release migration](../../apps/control-plane/migrations/Version20260924000500.php) define these constraints. Retirement requires a separate migration that checks data and dependencies on each installation and preserves history. Rolling back the original migrations would also drop `signing_keys` and `releases`, which the application still uses.

## Invitations for Commercial Account

`commercial.commercial_account_invitations` stores email invitations. Roles — `admin`, `billing`, `technical`; `owner` is not assigned via invitation. Token — domain-divided HMAC `TokenCodec::invitationToken`; re-posting changes version. Only `token_hash` in DB. Statuses: `pending`, `accepted`, `declined`, `revoked`, `expired`. Partial unique index prevents two pending invitations to one email account; expired transactions are transferred to `expired` upon creation.

API:

- `POST/GET /api/control/accounts/{id}/invitations` — creation and list; creation requires `Idempotency-Key`, `membership.manage` and MFA sensitive action.
- `DELETE .../{invitationId}` — rejection; `POST .../{invitationId}/resend` — new token and period, previous is invalid.
- `POST /api/control/invitations/preview` — public minimum: organization, role, status, period, masked email; state remains unchanged.
- `POST /api/control/invitations/accept|decline` — only the newly logged-in user with confirmed matching email. Transaction acceptance: account → invitation → membership. Reuse, foreign email, expired/revoked token are rejected. Active membership does not change role; it is not created until acceptance.

The letter is put into queue with event `commercial_account.invitation_requested`, without email and token in the content. `InvitationEmailProcessor` restores `/invitation#token=…` from ID/version and sends via SMTP for purpose `control_account_invitation`. Without a confirmed provider decision, sending is prohibited.

Critical RBAC protection: `MembershipService::add()` checks permissions within the transaction after locking the account, considering current and new roles. Another role of active participant gives 409 — requires PATCH. The same role is idempotent; addition does not lower the owner, the last owner is protected.
