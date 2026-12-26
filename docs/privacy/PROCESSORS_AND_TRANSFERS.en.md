# Processors, recipients, and cross-border transfer

[Русский](PROCESSORS_AND_TRANSFERS.md) · English

Core defines registrations for processors and recipients with purpose, category, country, reference to contract/evidence, security confirmations and localization, as well as dates of operation. Decisions on transmission are individual and by default prohibited. `CrossBorderTransferPolicy` rejects unknown SMTP providers and any missing or unapproved transmission decision before sending. The contract text is not stored in the database.

| Integration | Possible outgoing data | Deployment decision |
| --- | --- | --- |
| SMTP | Email/recipient name and the formed email that may contain security references | Register the provider, purposes, categories, country, and transfer decision. |
| Google Authentication | Login request, reverse call identifiers and profile claims | Register the authentication provider and classify allowed claims before inclusion. |
| Telegram Authentication | Telegram identifier and profile fields from the reverse call | Register the provider and allowed fields before inclusion. |
| GeoIP | Network address sent to the external provider (if external) | Register the provider/location or perform a local search. |
| YooKassa (Commercial) | Payment references, billing contact and fiscal data | Record approval for payments, refunds and receipts |
| Yandex Metrica and Google Analytics (Commercial) | Public path, browser identifiers, network data and counter ID for reports | Verify recipient and country separately for each service. Optional collection requires visitor consent. [Configuration](../operations/ENVIRONMENT.en.md#payments-and-website-statistics) |

Deployment must verify the actual routing and country of the provider. The country code only in the application configuration does not prove routing. For `processor_by_instruction` the role entry should include a reference to order/contract, allowed categories and operations, security confirmation, incident notification and deletion/return obligation. Unknown role or transmission status indicates failure of readiness.

Commercial uses `ControlProviderEgressPolicy` for SMTP, payments, refunds, fiscal receipts and website statistics. The permitted solution must match the purpose and data categories, indicate the country and evidence reference, and mark the transfer outside of Russia as notified. An absent or blocked solution stops the outgoing request. Its deployment configuration is independent of the Core registry.
