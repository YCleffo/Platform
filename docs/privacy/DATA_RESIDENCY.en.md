# Data residency evidence

[Русский](DATA_RESIDENCY.md) · English

A production Core deployment must record the country, verification time and evidence reference for its primary database, backups, object storage, logs and cache. `privacy/compliance/check` checks the required configuration fields and fails when the evidence is missing. Infrastructure owners must separately verify physical locations, replication, disaster recovery copies and vendor routing against deployment records.

The Control Plane has a separate database and payment integrations. Verify its primary database, backups, logs and processor routes independently. Application flags alone cannot establish physical location.
