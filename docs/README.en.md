# Platform documentation

[Русский](README.md) · English

Start with the project map if this is your first time here. For an existing installation, use the upgrade runbook before applying migrations.

## Getting started

- [Installation and start commands](../README.en.md).
- [Project and module map](PROJECT_GUIDE.en.md).
- [Using the app](USER_GUIDE.en.md).
- [Running and checking the Vue app](../apps/frontend/README.en.md).
- [Routes, components, and design system](frontend/README.en.md).
- [Core backend](../apps/backend/README.en.md).
- [Commercial backend](../apps/control-plane/README.en.md).
- [Windows Agent](../apps/agent/README.en.md).

## Operations

- [Environment, ports, and secrets](operations/ENVIRONMENT.en.md).
- [Core admin sign-in and operation](operations/ADMIN_CONSOLE.en.md).
- [Deploying and rolling back a release](operations/RELEASE.en.md).
- [Safe database upgrades](operations/SAFE_DATABASE_UPGRADE.en.md).
- [Backup and recovery](operations/BACKUP_RESTORE.en.md).
- [PostgreSQL roles](operations/DATABASE_ROLES.en.md).
- [S3 object storage](operations/STORAGE_02.en.md).
- [Provisioning dedicated deployments](operations/PROVISIONING.en.md).
- [Docker maintenance](operations/DOCKER_MAINTENANCE.en.md).
- [Email previews and sample catalog](operations/EMAIL_PREVIEW.en.md).
- [Compensating plan changes](operations/EXTERNAL_COMPENSATION.en.md).
- [Container image checks](operations/IMAGE_SECURITY.en.md).
- [Release criteria](operations/READINESS.en.md).
- [Service objectives and measurements](operations/SLO.en.md).
- [Observability, metrics, and alerts](../infra/observability/README.en.md).
- [Windows Agent VM deployment](../apps/agent/VM_DEPLOYMENT.en.md).
- [Windows Credential Provider](../apps/agent/CREDENTIAL_PROVIDER.en.md).
- [Building the Credential Provider](../apps/agent/Service/Native/CredentialProvider/README.en.md).
- [Synthetic data for local Education](../scripts/dev/education/README.en.md).

## Architecture

- [Modularity and ownership](architecture/MODULARITY.en.md).
- [Core invariants](architecture/CORE_INVARIANTS.en.md).
- [Core backend](architecture/CORE_BACKEND.en.md).
- [Commercial Control Plane](architecture/COMMERCIAL_CONTROL_PLANE.en.md).
- [Commercial security](architecture/COMMERCIAL_SECURITY.en.md).
- [Core authentication and authorization](architecture/AUTHENTICATION_AUTHORIZATION.en.md).
- [Service authentication](architecture/M2M_SERVICE_AUTHENTICATION.en.md).
- [Organization access](architecture/ORGANIZATION_ACCESS.en.md).
- [Education setup and API](architecture/EDUCATION_BACKEND.en.md).
- [Education foundation and device management](architecture/EDUCATION_FOUNDATION.en.md).
- [Family links and parent workspace](architecture/EDUCATION_PARENT.en.md).
- [Activity Engine](architecture/ACTIVITY_ENGINE_V3.en.md).
- [Learning plugin contract](architecture/ACTIVITY_PLUGIN_CONTRACT.en.md).
- [Assessments, versions, and attempts](architecture/ASSESSMENT_ARCHITECTURE.en.md).
- [Typing trainer](architecture/TYPING_3_ARCHITECTURE.en.md).
- [Chats](architecture/CHAT_ARCHITECTURE.en.md).
- [Media](architecture/MEDIA_ARCHITECTURE.en.md).
- [Realtime](architecture/REALTIME_ARCHITECTURE.en.md).
- [Workspace, search, operations and trash](architecture/WORKSPACE_ARCHITECTURE.en.md).
- [Email delivery](architecture/COMMUNICATION.en.md).
- [Notifications](architecture/NOTIFICATIONS.en.md).
- [Presence](architecture/PRESENCE.en.md).
- [User settings and privacy](architecture/USER_SETTINGS_PRIVACY.en.md).
- [UI and API localization](architecture/INTERNATIONALIZATION.en.md).
- [Cross-service events](architecture/EVENT_CONTRACTS.en.md).
- [Background jobs](architecture/BACKGROUND_JOBS.en.md).
- [Database architecture](architecture/DATABASE.en.md).
- [Roadmap](roadmap/PLATFORM_ROADMAP.en.md).

## Schemas and contracts

- [PostgreSQL, catalogs, and DBML](database/README.en.md).
- [Tables, columns, and foreign keys](database/SCHEMA_REFERENCE.en.md).
- [Data model and owners](core-data-model.en.md).
- [Direct Core/Runtime source and test references](core-database-coverage.en.md).
- [Direct Education source and test references](education-database-coverage.en.md).
- [Business process diagrams](processes/README.en.md).
- [OpenAPI HTTP contracts](../contracts/openapi).
- [Event schemas](../contracts/events).
- [Core account session API](../apps/backend/src/Core/Auth/Api/SESSIONS.en.md).
- [Email delivery integration contract](../apps/backend/src/Core/Communication/Api/README.en.md).
- [Updating and verifying documentation](../scripts/documentation/README.en.md).

## Security and personal data

- [Authentication, MFA, and passkeys](security/AUTHENTICATION_AND_MFA.en.md).
- [Transport, client, and secrets hardening](architecture/SECURITY_HARDENING.en.md).
- [Personal data in Core](architecture/PRIVACY_COMPLIANCE_CORE.en.md).
- [Module contributors to data processing](architecture/PRIVACY_MODULE_CONTRIBUTORS.en.md).
- [Retention, restrictions, and erasure](architecture/RETENTION_ERASURE.en.md).
- [Core data inventory](privacy/CORE_DATA_INVENTORY.en.md).
- [Commercial data boundary](privacy/CONTROL_PLANE_PRIVACY.en.md).
- [Data residency](privacy/DATA_RESIDENCY.en.md).
- [Distribution consent](privacy/DISTRIBUTION_CONSENT.en.md).
- [Personal data system security matrix](privacy/ISPDN_SECURITY_MATRIX.en.md).
- [Destruction evidence](privacy/PERSONAL_DATA_DESTRUCTION_EVIDENCE.en.md).
- [Data processing request response](privacy/PROCESSING_INFORMATION.en.md).
- [Processors and transfers](privacy/PROCESSORS_AND_TRANSFERS.en.md).
- [Production data processing policy](privacy/PRODUCTION_PROCESSING_POLICY.en.md).
- [Deployment privacy configuration](../deployment/privacy/README.en.md).

## Licenses and contributing

- [Third-party notices](../THIRD_PARTY_NOTICES.en.md).
- [Icon design and attribution](../apps/frontend/src/shared/ui/icons/NOTICE.en.md).
- [OFL 1.1 font license](licenses/OFL-1.1.en.md).
- [Repository contribution rules](../AGENTS.en.md).
