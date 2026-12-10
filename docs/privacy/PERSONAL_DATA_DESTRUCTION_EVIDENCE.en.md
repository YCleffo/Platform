# Evidence of personal data destruction

[Русский](PERSONAL_DATA_DESTRUCTION_EVIDENCE.md) · English

In each successfully completed element, there is one immutable string `privacy_destruction_evidence`. It records the case ID/element ID, resource type, HMAC-SHA256 reference for the type and resource ID, policy/call/result codes, execution time, executor account, and audit log event ID. It does not contain names, contact values, birth dates, old values, JSON snapshots, or deleted entities. The HMAC key and evidence storage policy are deployment configurations; their absence blocks execution. `evidence_retain_until` is independent of the resource destruction policy and is not an automatic deletion task.

`DestructionEvidenceExporter` creates structured technical data for organizational action or log verification. It does not issue a signature and does not declare a legally signed document. Export consumers must apply limited access and record their own approval and signature process. Audit and outbound queue cleanup proceeds according to their own category policies.

The DB blocks ordinary UPDATE and DELETE proof of destruction. The controlled path for cleaning personal data checks the storage policy, saved storage date, and applicable destruction prohibitions before removal. It is separated from the deletion of the resource itself and starts in a verification mode without deletion.
