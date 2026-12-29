# External compensation for a plan change

[Русский](EXTERNAL_COMPENSATION.md) · English

Use this procedure to record a full refund already made outside YooKassa for a paid upgrade in `paid_unapplied` with automatic compensation in `recovery_required`. The procedure records evidence of the transfer. The case stays blocked until two independent operators confirm it.

## Requirements for operators

Authorize two different active Control Plane users as Platform financial operators in `commercial.financial_operators`. Verify and record the basis of each grant separately. Owning or administering a customer account grants no financial operator rights. Grant or revoke access through a controlled database change. There is no self-assignment route. For revocation set `revoked_at` and retain the row and authorization record for audit.

Both operators need MFA and a session with recent primary authentication and MFA. Each independently checks the restricted document and the completed transfer in the bank or provider system. The document must identify the exact transfer, amount, currency, recipient and completion status. Keep the document in access-controlled storage under your retention policy. Record its immutable `urn:` reference and the SHA-256 digest of the original bytes. Commercial compares the two attestations against the local financial state. It cannot independently verify the bank transfer.

## Procedure

If a system refund or an approved customer request was closed for this payment, the server checks the complete refund history at the original merchant before both proposal and approval. If the provider returns an error (`502` or `503`), check the current proposal status and retry the check once connectivity is restored. If a known cancellation is missing, an entry is unknown or a late payout is detected, keep the debt open and check the refund queue. Do not send funds again. Reconciliation preserves historical customer payouts in the payment history. A partial refund requires separate review of the balance and blocks full external compensation.

1. Review `control:plan-changes:recovery-cases` and the invoice, payment and refund history. Verify that the transfer has completed and the provider has no pending or successful refund. This procedure excludes partial refunds.
2. The first operator sends `POST /api/control/finance/plan-change-compensations/{changeId}` with `externalTransactionReference` (1–200 bytes after trimming, no control characters), `documentReference` (`urn:` followed by 1–496 bytes without whitespace) and `documentSha256` (64 lowercase hexadecimal digits). An identical retry returns the existing proposal.
3. The second operator uses `GET` on the same path, retrieves the document from protected storage, independently verifies the transfer and sends `POST /api/control/finance/plan-change-compensations/attestations/{attestationId}/approve` with the same three fields. Mismatches, self-review, revocation of either operator's permissions, a pending provider refund or a payment change block approval. If evidence is insufficient, the second operator uses `/reject` with the same fields and `rejectionReason`. Rejection remains available if the proposer loses access or the provider is unavailable. An active operator can submit a corrected proposal.
4. After approval, verify that there is one approved attestation with two distinct operator IDs, the payment amount and currency are unchanged, `plan_change=refunded`, the previous access remains in effect and the provider has no pending or successful refund. Commercial stores references and the document digest. Retain the document in protected storage and preserve the operator authorizations and audit trail.

An external attestation records a separate transfer. It creates no refund at YooKassa. If the provider later reports a conflicting result, stop automatic resolution and investigate a possible double refund. Before production use, verify access controls, evidence storage, retention periods and alert delivery.
