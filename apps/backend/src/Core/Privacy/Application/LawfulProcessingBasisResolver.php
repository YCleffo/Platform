<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Privacy\Domain\RetentionCandidate;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class LawfulProcessingBasisResolver
{
    public function __construct(
        private ProcessingPurposeRegistry $purposes,
        private LawfulProcessingBasisContributorRegistry $contributors,
        private ConnectionInterface $db,
        private ?\App\Core\Consent\Application\ConsentDefinitionRegistry $definitions = null,
    ) {}

    public function resolve(RetentionCandidate $candidate): string
    {
        $purpose = $this->purposes->get($candidate->purposeCode);
        if ($purpose === null) {
            return 'unknown';
        }
        if (!$purpose->requiresConsent) {
            return $this->contributors->resolve($candidate);
        }
        try {
            $active = $this->db->createCommand(<<<'SQL'
                SELECT source, consent_code, document_version, encode(document_sha256, 'hex') AS digest
                FROM core.privacy_consents
                WHERE subject_person_id = CAST(:subject AS uuid) AND purpose_code = :purpose
                  AND legacy_record = false AND withdrawn_at IS NULL
                SQL, [':subject' => $candidate->subjectPersonId,
                ':purpose' => $candidate->purposeCode])->queryAll();
        } catch (\Throwable) {
            return 'unknown';
        }
        if ($active !== []) {
            foreach ($active as $row) {
                $source = (string) $row['source'];
                if (!\App\Core\Consent\Application\ConsentService::hasReviewEvidence($source)) {
                    continue;
                }
                if (in_array($source, ['reviewed_self', 'reviewed_representative'], true)) {
                    $definition = $this->definitions?->get((string) $row['consent_code']);
                    if ($definition === null || $definition->documentText === null || $definition->purposeCode !== $candidate->purposeCode
                        || $definition->currentDocumentVersion !== $row['document_version']
                        || $definition->currentDocumentSha256Hex !== $row['digest']) {
                        continue;
                    }
                }
                return 'active';
            }
            return 'unknown';
        }
        return $this->contributors->hasSupporting($candidate)
            ? $this->contributors->resolve($candidate) : 'inactive';
    }
}
