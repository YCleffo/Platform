# Platform business processes

[Русский](README.md) · English

Russian Mermaid sources use `.mmd` and their images are in `svg/`. The matching English versions use `*.en.mmd` and `svg/*.en.svg`. For physical database structure, see the [database reference](../database/README.en.md).

| Process | Diagram | Code and checks |
| --- | --- | --- |
| Core, Commercial, and customer installation boundaries | [Architecture](svg/01-boundaries.en.svg) | [Core invariants](../architecture/CORE_INVARIANTS.en.md), cross-system tests |
| Customer registration and email confirmation | [Registration](svg/02-registration.en.svg) | `AuthService`, `ControlAuthTest`, `OutboxEmailTest` |
| Core sign-in, MFA, and session revocation | [Authentication](svg/03-core-auth.en.svg) | `AuthenticationRuntimeCest`, `MfaAuthenticationCest`, `SessionLifecycleCest` |
| User permissions and service credentials | [Authorization](svg/04-authorization.en.svg) | RBAC, organization scope, `ServiceCredentialsCest` |
| Plan creation and publication | [Catalog](svg/05-catalog.en.svg) | `CatalogManagement`, `CatalogOperator`, `CatalogLifecycleTest`, `OperatorWorkspaceTest`, PostgreSQL constraints |
| First purchase | [Purchase](svg/06-purchase.en.svg) | `CreateSubscription`, `IssueInvoice`, `CreatePayment`, `PaymentSettlementTest` |
| Plan upgrade or downgrade | [Plan change](svg/07-plan-change.en.svg) | `RequestSubscriptionPlanChange`, `SubscriptionPlanChangeTest` |
| Renewal and disabling auto-renewal | [Renewal](svg/08-renewal.en.svg) | Renewal and dunning jobs, `SubscriptionAutoRenewCancellationTest` |
| Refund and manual compensation | [Refund](svg/09-refund.en.svg) | Refund and external compensation services, `RefundLifecycleTest` |
| Deployment and delivery of entitlements | [Customer installation](svg/10-provisioning.en.svg) | Provisioning worker, signed documents, HTTP and CLI tests |
| Email and redelivery | [Email](svg/11-email.en.svg) | Core Communication, Control Plane outbox, Mailpit smoke check |
| Personal data | [Privacy](svg/12-privacy.en.svg) | Consent, representation, requests, legal holds, and erasure |
| Background jobs and recovery | [Workers](svg/13-workers.en.svg) | [Background jobs](../architecture/BACKGROUND_JOBS.en.md), restart and concurrency tests |

[Registration](../architecture/COMMERCIAL_SECURITY.en.md) starts with an email address in the Control Plane. Valid requests within the rate limit receive the same `202 verification_required` response for new and existing addresses. The recipient uses a one-time link to set the password. Resending invalidates the previous link. On the first [personal sign-in](../architecture/AUTHENTICATION_AUTHORIZATION.en.md#personal-platform-sign-in) after verification, Core creates the profile and personal workspace. Organizations retain their invitation and activation workflows. Matching emails do not merge records.

Code and SQL constraints validate a new plan. The public catalog reads published plans. `/api/control/operator/catalog` manages drafts and versions and publishes them only for a separately assigned `commercial.catalog_operators` user. Publication locks the terms. The editor is at `/operator/catalog`. Commercial also has customer, billing, usage, analytics, audit, security, and other operator screens.

Optional [Education](../architecture/EDUCATION_BACKEND.en.md) uses Core accounts and owns its schema. These diagrams cover shared Platform processes, not the complete Education workflow.

Redelivery preserves operation identity. Financial idempotency keys, provider request keys, inbound event IDs, provisioning operation IDs, and signed-document sequences serve distinct purposes. Each must be checked.
