# External compensation for tariff change

[Русский](EXTERNAL_COMPENSATION.md) · English

This procedure applies only to a full refund performed outside YooKassa after the paid tariff increase became `paid_unapplied`, when the automatic compensation became `recovery_required`. The money transfer itself is not carried out here. The case remains blocked until two independent confirmations are completed.

## Requirements for operators

Designate two different active Control Plane users as financial operators of the Platform through `commercial.financial_operators`, based on separately verified authority grounds. Membership of the owner or administrator of a client account does not grant this right. Membership issuance and cancellation are carried out by controlled database modification; there are no intentional routes for self-assignment. For cancellation, fill in `revoked_at`; save the line and authority basis for audit purposes.

Each operator must enable MFA and have a session with recent primary authentication and MFA. Both independently verify the document with restricted access and the actual transfer in the bank or provider system. The document must confirm the exact transfer identifier, amount, currency of the executed payment, recipient and completion of the operation. Save it with access control and expiration date; save the unalterable link `urn:` and SHA-256 exact bytes. The application verifies the match between the two confirmations and the local financial status; it cannot independently verify a bank transfer.

## Procedure

1. Check `control:plan-changes:recovery-cases` and the account history, payment and refunds. Ensure that the transfer is completed, and that the provider has no pending or successful refund. For partial refunds, this procedure does not apply.
2. The first operator sends `POST /api/control/finance/plan-change-compensations/{changeId}` with `externalTransactionReference`, `documentReference`, `documentSha256`. The identical repeat sends the same offer.
3. The second operator reads `GET` along the same path, receives a document from a protected storage, independently verifies the translation, and sends `POST /api/control/finance/plan-change-compensations/attestations/{id}/approve` with the same three fields. Mismatches, self-verification, inactive permissions, pending provider return or payment change block approval. With insufficient evidence, the second operator uses `/reject` with the same fields and `rejectionReason`. The first can submit a corrected proposal.
4. After approval, verify one approved confirmation, two different performer IDs, unchanged payment amount and currency, `plan_change=refunded`, preservation of previous access, and absence of expected or successful provider refund. The document, authority basis, and audit events are stored together.

External confirmation is a separate financial record. It does not create a fictitious refund from YooKassa, nor confirms that YooKassa returned the money. If later the provider's status contradicts the external translation, stop automatic approval and investigate possible double compensation. Production use requires verified storage of documents, rights, deadlines, and notification delivery; the deployed production environment has not yet undergone such acceptance.
