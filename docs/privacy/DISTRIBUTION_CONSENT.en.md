# Consent to public distribution

[Русский](DISTRIBUTION_CONSENT.md) · English

Core migration 026 stores the consent for distribution separately from the general consent for the purpose. Grant defines the subject and actor or confirmed representative, purpose, category, and field codes, conditions, restrictions, version/hash of the document, issuance time, and revocation time. The default setting is denial. `DistributionConsentService::allows()` checks the active selected grant, requested category/field, channel restrictions, and mandatory conditions.

Modules that later publish avatars, names, achievements, or profiles must trigger this decision along with their access checks. Ordinary consent for processing and interface settings is not sufficient for public distribution.
