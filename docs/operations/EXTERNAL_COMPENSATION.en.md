# External compensation for tariff change

[Русский](EXTERNAL_COMPENSATION.md) · English

This procedure applies only to a full refund performed outside YooKassa after the paid tariff increase became `paid_unapplied`, when the automatic compensation became `recovery_required`. The money transfer itself is not carried out here. The case remains blocked until two independent confirmations are completed.

## Requirements for operators

Designate two different active Control Plane users as financial operators of the Platform through `commercial.financial_operators`, based on separately verified authority grounds. Membership of the owner or administrator of a client account does not grant this right. Membership issuance and cancellation are carried out by controlled database modification; there are no intentional routes for self-assignment. For cancellation, fill in `revoked_at`; save the line and authority basis for audit purposes.

Each operator must enable MFA and have a session with recent primary authentication and MFA. Both independently verify the document with restricted access and the actual transfer in the bank or provider system. The document must confirm the exact transfer identifier, amount, currency of the executed payment, recipient and completion of the operation. Save it with access control and expiration date; save the unalterable link `urn:` and SHA-256 exact bytes. The application verifies the match between the two confirmations and the local financial status; it cannot independently verify a bank transfer.

## Procedure

If a system refund or an approved customer request was closed for this payment, the server checks the complete refund history at the original merchant before both proposal and approval. If the provider returns an error (`502` or `503`), check the current proposal status and retry the check once connectivity is restored. If a known cancellation is missing, an entry is unknown or a late payout is detected, keep the debt open and check the refund queue. Do not send funds again. Reconciliation preserves historical customer payouts in the payment history. A partial refund requires separate review of the balance and blocks full external compensation.

1. Check `control:plan-changes:recovery-cases` and the account history, payment and refunds. Ensure that the transfer is completed, and that the provider has no pending or successful refund. For partial refunds, this procedure does not apply.
2. The first operator sends `POST /api/control/finance/plan-change-compensations/{changeId}` with `externalTransactionReference`, `documentReference`, `documentSha256`. An identical replay returns the same proposal.
3. The second operator uses `GET` on the same path, retrieves the document from protected storage, independently verifies the transfer and sends `POST /api/control/finance/plan-change-compensations/attestations/{attestationId}/approve` with the same three fields. Mismatches, self-review, revocation of either operator's permissions, a pending provider refund or a payment change block approval. If evidence is insufficient, the second operator uses `/reject` with the same fields and `rejectionReason`. Rejection remains available if the proposer loses access or the provider is unavailable. An active operator can submit a corrected proposal.
4. After approval, verify one approved confirmation, two different performer IDs, unchanged payment amount and currency, `plan_change=refunded`, preservation of previous access, and absence of expected or successful provider refund. The document, authority basis, and audit events are stored together.

The external attestation records a separate transfer. It creates no refund at YooKassa and makes no claim that YooKassa returned the funds. If provider records later contradict the external transfer, stop automatic processing and investigate possible double compensation. Production use requires verification of document storage, access rights, retention periods and notification delivery. The deployed production environment still awaits those checks.
