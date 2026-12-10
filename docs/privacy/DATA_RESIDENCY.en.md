# Data residency evidence

[Русский](DATA_RESIDENCY.md) · English

Production plant Core readiness requires proof of the host country's main database, backup copies, object storage, log storage, and cache, with time checks and references. The check merely confirms the presence of mandatory configuration fields. Infrastructure owners are required to confirm physical locations, replication, backups for recovery after an accident, and router vendor references with deployment evidence. The absence of proof makes `privacy/compliance/check` unsuccessful.

The Control Plane has a separate database and payment integrations; the residency of the main database, copies, logs, as well as handler routes are verified independently. No application flag confirms physical location.
