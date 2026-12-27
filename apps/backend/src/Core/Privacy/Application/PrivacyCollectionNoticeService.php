<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Api\Shared\Uuid;
use App\Core\Account\Application\GetAccount;
use App\Core\Audit\Application\AuditService;
use App\Core\Audit\Application\WriteAuditEventCommand;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Privacy\Domain\EvidenceReference;
use App\Core\Privacy\Domain\MachineCode;
use App\Core\Time\Application\ClockInterface;
use DateTimeImmutable;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class PrivacyCollectionNoticeService
{
    /** Sources Core itself collects from; a module names its own in `privacyCollectionSources`. */
    public const array SOURCES = ['administrator', 'administrator_contact', 'administrator_update', 'administrator_invitation'];

    public function __construct(
        private ConnectionInterface $db,
        private ClockInterface $clock,
        private ProcessingPurposeRegistry $purposes,
        private DataCategoryRegistry $categories,
        private GetAccount $accounts,
        private ProcessingInformationRegistry $information,
        private AuditService $audit,
    ) {}

    public function collected(AuthenticatedIdentity $operator, string $subject, string $source): void
    {
        if ($operator->personId === $subject) {
            return;
        }
        $policies = $this->information->collectionNotices($this->purposes->codes(), $source);
        if ($policies === []) {
            throw new CollectionPolicyMissing($source);
        }
        $this->db->transaction(function () use ($operator, $subject, $source, $policies): void {
            // Serialize pending checks with all assisted writes for this person.
            $this->db->createCommand(
                'SELECT id FROM core.persons WHERE id=CAST(:subject AS uuid) FOR NO KEY UPDATE',
                [':subject' => $subject],
            )->queryScalar();
            foreach ($policies as $purpose => $policy) {
                if (isset($policy['version'], $policy['text']) && $this->pendingDocumentExists(
                    $operator->accountId,
                    $subject,
                    $source,
                    $purpose,
                    $policy['categories'],
                    $policy['version'],
                    $policy['text'],
                )) {
                    continue;
                }
                $this->record(
                    $operator,
                    $subject,
                    $purpose,
                    $policy['categories'],
                    $source,
                    $this->clock->now(),
                    !isset($policy['exemption']),
                    $policy['exemption'] ?? null,
                    $policy['version'] ?? null,
                    $policy['text'] ?? null,
                );
            }
        });
    }

    /** @param list<string> $categories */
    private function pendingDocumentExists(
        string $actor,
        string $subject,
        string $source,
        string $purpose,
        array $categories,
        string $version,
        string $text,
    ): bool {
        return $this->db->createCommand(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM core.privacy_collection_notices
                WHERE subject_person_id=CAST(:subject AS uuid) AND created_by_account_id=CAST(:actor AS uuid)
                  AND notice_required AND notice_issued_at IS NULL AND source_code=:source
                  AND purpose_code=:purpose AND legal_basis_code=:basis
                  AND category_codes @> CAST(:categories AS text[]) AND category_codes <@ CAST(:categories AS text[])
                  AND document_version=:version AND document_sha256=decode(:digest, 'hex')
            )
            SQL, [':subject' => $subject, ':actor' => $actor, ':source' => $source, ':purpose' => $purpose,
            ':basis' => $this->purposes->get($purpose)?->legalBasisCode,
            ':categories' => '{' . implode(',', $categories) . '}',
            ':version' => $version, ':digest' => hash('sha256', $text)])->queryScalar() === true;
    }

    /** @return list<array<string, string>> */
    public function pending(string $subject): array
    {
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT id::text, source_code AS source, purpose_code AS purpose, legal_basis_code AS basis,
                   collected_at::text AS "collectedAt", document_version AS version, document_text AS text,
                   encode(document_sha256, 'hex') AS sha256
            FROM core.privacy_collection_notices
            WHERE subject_person_id = CAST(:subject AS uuid) AND notice_required
              AND notice_issued_at IS NULL AND document_sha256 IS NOT NULL
            ORDER BY collected_at, id LIMIT 50
            SQL, [':subject' => $subject])->queryAll();
        /** @var list<array<string, string>> $rows */
        return $rows;
    }

    /** @return list<array<string, string>> */
    public function pendingOffline(string $subject): array
    {
        return $this->withoutAccount($subject, false) ? $this->pending($subject) : [];
    }

    private function withoutAccount(string $subject, bool $lock): bool
    {
        $sql = <<<'SQL'
            SELECT p.id FROM core.persons p
            WHERE p.id=CAST(:subject AS uuid) AND p.status='active'
              AND NOT EXISTS (SELECT 1 FROM core.accounts a WHERE a.person_id=p.id
                  AND a.account_type='human' AND a.archived_at IS NULL)
            SQL;
        return is_string($this->db->createCommand($sql . ($lock ? ' FOR UPDATE' : ''), [':subject' => $subject])->queryScalar());
    }

    /** Leave room for the operator UUID and the receipt prefix in the 500-byte reference. */
    public static function validDeliveryReference(string $reference): bool
    {
        return EvidenceReference::isValid($reference) && strlen($reference) <= 454
            && preg_match('/[\x00-\x1f]/', $reference) !== 1;
    }

    public function issueOffline(
        AuthenticatedIdentity $actor,
        string $subject,
        string $id,
        string $version,
        string $sha256,
        string $reference,
    ): bool {
        if (!Uuid::isValid($id) || !Uuid::isValid($subject) || preg_match('/\A[a-f0-9]{64}\z/', $sha256) !== 1
            || $actor->personId === null || $this->accounts->activePersonId($actor->accountId) !== $actor->personId
            || !self::validDeliveryReference($reference)) {
            return false;
        }
        return $this->db->transaction(function () use ($subject, $id, $version, $sha256, $reference, $actor): bool {
            if (!$this->withoutAccount($subject, true)) {
                return false;
            }
            $notice = $this->db->createCommand(<<<'SQL'
                SELECT notice_issued_at, notice_evidence_reference FROM core.privacy_collection_notices
                WHERE id=CAST(:id AS uuid) AND subject_person_id=CAST(:subject AS uuid)
                  AND notice_required AND document_version=:version AND document_sha256=decode(:digest,'hex')
                FOR UPDATE
                SQL, [':id' => $id, ':subject' => $subject, ':version' => $version, ':digest' => $sha256])->queryOne();
            if (!is_array($notice)) {
                return false;
            }
            $evidence = 'operator:' . $actor->accountId . ':' . $reference;
            if ($notice['notice_issued_at'] !== null) {
                return $notice['notice_evidence_reference'] === $evidence;
            }
            $this->issue($id, $evidence);
            $this->audit->record(new WriteAuditEventCommand(
                'account',
                $actor->accountId,
                'privacy.collection_notice.issued',
                resourceType: 'core.privacy_collection_notice',
                resourceId: $id,
            ));
            return true;
        });
    }

    public function acknowledge(AuthenticatedIdentity $actor, string $id, string $version, string $sha256): bool
    {
        if ($actor->personId === null || !Uuid::isValid($id) || preg_match('/\A[a-f0-9]{64}\z/', $sha256) !== 1
            || !Uuid::isAny($actor->accountId) || $this->accounts->activePersonId($actor->accountId) !== $actor->personId) {
            return false;
        }
        $evidence = 'account:' . $actor->accountId;
        return $this->db->createCommand(<<<'SQL'
            UPDATE core.privacy_collection_notices
            SET notice_issued_at = coalesce(notice_issued_at, CAST(:now AS timestamptz)),
                notice_evidence_reference = coalesce(notice_evidence_reference, :evidence)
            WHERE id = CAST(:id AS uuid) AND subject_person_id = CAST(:subject AS uuid)
              AND notice_required AND document_version = :version AND document_sha256 = decode(:digest, 'hex')
              AND (notice_issued_at IS NULL OR notice_evidence_reference = :receipt)
            SQL, [':id' => $id, ':subject' => $actor->personId, ':now' => $this->clock->now()->format(DATE_ATOM),
            ':evidence' => $evidence, ':receipt' => $evidence, ':version' => $version, ':digest' => $sha256])->execute() === 1;
    }

    /** @param list<string> $categoryCodes */
    public function record(
        AuthenticatedIdentity $operator,
        string $subjectPersonId,
        string $purposeCode,
        array $categoryCodes,
        string $sourceCode,
        DateTimeImmutable $collectedAt,
        bool $noticeRequired,
        ?string $exemptionCode,
        ?string $version = null,
        ?string $text = null,
    ): string {
        MachineCode::assert($purposeCode);
        MachineCode::assert($sourceCode);
        if ($exemptionCode !== null) {
            MachineCode::assert($exemptionCode);
        }
        $purpose = $this->purposes->get($purposeCode);
        if ($purpose === null || $categoryCodes === [] || count($categoryCodes) > 32
            || count($categoryCodes) !== count(array_unique($categoryCodes))
            || $collectedAt > $this->clock->now()
            || $noticeRequired === ($exemptionCode !== null)) {
            throw new DomainException('Invalid non-subject collection record.');
        }
        foreach ($categoryCodes as $code) {
            MachineCode::assert($code);
            if ($this->categories->get($code) === null || !in_array($code, $purpose->dataCategories, true)) {
                throw new DomainException('Data category is not approved for this purpose.');
            }
        }
        return (string) $this->db->createCommand(<<<'SQL'
            INSERT INTO core.privacy_collection_notices
                (subject_person_id, purpose_code, category_codes, source_code, collected_at,
                 notice_required, exemption_code, created_by_account_id, legal_basis_code,
                 document_version, document_sha256, document_text)
            VALUES (CAST(:subject AS uuid), :purpose, CAST(:categories AS text[]), :source,
                CAST(:collected AS timestamptz), :required, :exemption, CAST(:actor AS uuid), :basis,
                :version, decode(:digest, 'hex'), :text)
            RETURNING id::text
            SQL, [':subject' => $subjectPersonId, ':purpose' => $purposeCode,
            ':categories' => '{' . implode(',', $categoryCodes) . '}', ':source' => $sourceCode,
            ':collected' => $collectedAt->format(DATE_ATOM), ':required' => $noticeRequired,
            ':exemption' => $exemptionCode, ':actor' => $operator->accountId,
            ':basis' => $purpose->legalBasisCode, ':version' => $version, ':text' => $text,
            ':digest' => $text === null ? null : hash('sha256', $text)])->queryScalar();
    }

    public function issue(string $id, string $evidenceReference): void
    {
        if (trim($evidenceReference) === '' || strlen($evidenceReference) > 500) {
            throw new DomainException('Notice evidence reference is required.');
        }
        $changed = $this->db->createCommand(<<<'SQL'
            UPDATE core.privacy_collection_notices
            SET notice_issued_at = CAST(:now AS timestamptz), notice_evidence_reference = :evidence
            WHERE id = CAST(:id AS uuid) AND notice_required AND notice_issued_at IS NULL
            SQL, [':id' => $id, ':now' => $this->clock->now()->format(DATE_ATOM),
            ':evidence' => $evidenceReference])->execute();
        if ($changed !== 1) {
            throw new DomainException('Notice cannot be issued.');
        }
    }

    public function complete(string $id): bool
    {
        $row = $this->db->createCommand(<<<'SQL'
            SELECT notice_required, exemption_code, notice_issued_at, notice_evidence_reference
            FROM core.privacy_collection_notices WHERE id = CAST(:id AS uuid)
            SQL, [':id' => $id])->queryOne();
        if (!is_array($row)) {
            throw new DomainException('Collection notice not found.');
        }
        return in_array($row['notice_required'], [false, 'f', 0], true)
            ? $row['exemption_code'] !== null
            : $row['notice_issued_at'] !== null && $row['notice_evidence_reference'] !== null;
    }
}
