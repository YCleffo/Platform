# Security Deployment Matrix ISPn

[Русский](ISPDN_SECURITY_MATRIX.md) · English

This deployment checklist records the evidence to collect. The responsible person determines the protection level and measures using the approved threat model. See [deployment-checklist.json](deployment-checklist.json) for the machine-readable fields.

| Domain | Technical hook or required evidence | Deployment reference link |
| --- | --- | --- |
| Threat model and damage assessment | Approved documents for the deployed system and entities | Required, not specified |
| Security level | Determined from the deployment threat model | Required, not specified |
| Authentication and authorization | Accounts Core/Control Plane, restricted rights, privileged CLI | Role revision required |
| Access logging and event recording | Allowed audit events and incidents | Storage and access storage revision required |
| Backup and recovery | Restore drills, retention and replay of erasures after recovery | Evidence required |
| Vulnerabilities and updates | Scanning, patches, and revisions schedule | Proof required |
| Incident handling | Recording 24/72, person submission proof, and escalation | A responsible person is required |
| TLS and encryption | Transport, key management, storage, and backups | Proof required |
| Administrative access and secrets | Minimum privileges, separate role in the life cycle, secret manager | Proof required |
| Resident data | Proof of primary DB, copies, objects, logs, and cache | Country and verification link required |
| Processors and transfers | Contract/order and decision register for transfer | Proof required |
