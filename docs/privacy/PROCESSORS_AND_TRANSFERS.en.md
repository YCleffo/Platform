# Processors, recipients and cross-border transfers

[Русский](PROCESSORS_AND_TRANSFERS.md) · English

## What Core checks

[Deployment settings](../../deployment/privacy/README.en.md) define the registries of processors, recipients and transfer decisions. Entries in `privacyProcessorDefinitions` and `privacyRecipientDefinitions` identify the provider, purposes, data categories, country, effective dates, evidence references, security requirements and localization compatibility. Verify actual routing separately. The configured country code cannot establish where the data travels.

Before sending an email, [SmtpEmailSender](../../apps/backend/src/Core/Communication/Infrastructure/SmtpEmailSender.php) passes the provider code `smtp`, the purpose of the email and the categories `contact` and `message_content` to [CrossBorderTransferPolicy](../../apps/backend/src/Core/Privacy/Application/CrossBorderTransferPolicy.php). The policy looks up the processor first and falls back to the recipient registry if there is no matching entry. It requires an active record, confirmed security requirements, localization compatibility and approval for the purpose and every category sent.

- For a provider in `RU`, this completes the delivery check.
- For other countries, a separate active decision in `privacyTransferDefinitions` must cover the same provider, country and purpose and permit all categories sent. The [decision check](../../apps/backend/src/Core/Privacy/Application/CrossBorderTransferDefinition.php) considers effective dates, adequacy status, notification date and evidence, and the regulator's decision. The statuses `restricted` and `prohibited` block delivery. For `non_adequate`, the review period must have elapsed.

The [readiness check](../../apps/backend/src/Core/Privacy/Application/ComplianceReadinessChecker.php) reports empty registries and missing decisions for foreign providers by purpose. The delivery path checks whether a specific email is allowed. For the `processor_by_instruction` role, provide the instruction reference, operator, allowed categories and operations, security confirmation, incident notification obligations and deletion or return terms.

## Data flows by integration

| Integration | Data involved | Deployment checks |
| --- | --- | --- |
| SMTP | Recipient address and name, email content including account links | Provider, purposes, categories, country and transfer conditions for each sending system |
| Google and Telegram | The [OIDC client](../../apps/backend/src/Core/Auth/Infrastructure/SecureOidcClient.php) redirects the browser to the provider and exchanges an authorization code for tokens. The provider supplies the subject identifier and profile claims | Provider, callback address and requested claims. The SMTP check does not cover these requests |
| GeoIP | The [MaxMind provider](../../apps/backend/src/Core/Geo/Infrastructure/MaxMindGeoIpProvider.php) looks up the IP address in a local file. An unavailable database or lookup error results in an unknown location | Verify `GEOIP_DATABASE_PATH` and file access in the container. The lookup makes no external request |
| [Web Push](../architecture/NOTIFICATIONS.en.md#web-push) | Subscription endpoint and encrypted delivery payload. The preview mode determines which fields are present | Allowed hosts in `WEB_PUSH_ALLOWED_HOSTS` and the `WEB_PUSH_PREVIEW` mode |
| [Calls](../architecture/CHAT_ARCHITECTURE.en.md) | Room and participant identifiers, audio, video and screen sharing over WebRTC | LiveKit location and actual media traffic routes |
| [Object storage](../operations/STORAGE_02.en.md) | Object contents and transfer details, including direct requests using presigned URLs | Provider, bucket location, internal and browser-facing endpoints |
| YooKassa (Commercial) | Payment references, billing contact and fiscal data | Decisions for payments, refunds and receipts |
| Yandex Metrica and Google Analytics (Commercial) | Public page path, browser identifiers, network data and counter ID for reports | Verify recipient and country for each service. Optional collection requires visitor consent. [Configuration](../operations/ENVIRONMENT.en.md#payments-and-website-statistics) |

## What Commercial checks

[ControlProviderEgressPolicy](../../apps/control-plane/src/Privacy/ControlProviderEgressPolicy.php) uses separate decisions for SMTP, payments, refunds, fiscal receipts and website statistics. It requires `status=allowed`, a two-letter country code, an evidence reference and approval for the purpose and every data category. A missing or blocked decision stops the outgoing request.

For countries outside Russia the decision also needs `adequacy_status`, a `regulator_decision` of `pending` or `no_restriction`, a notification submission date no later than the current time and a notification evidence reference. For `non_adequate`, the `regulator_review_until` date must have been reached and cannot be earlier than submission.
