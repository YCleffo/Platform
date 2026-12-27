<?php

declare(strict_types=1);

namespace App\Core\Privacy\Infrastructure;

use App\Core\Privacy\Application\PagedRetentionCandidateContributor;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Application\RetentionResourceInventory;
use App\Core\Privacy\Domain\RetentionCandidate;
use App\Core\Privacy\Domain\RetentionCursor;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

/** For modules whose entire subject-owned resource is identified by the person ID. */
abstract readonly class SubjectRetention implements RetentionResourceInventory, PagedRetentionCandidateContributor
{
    public function __construct(
        protected ConnectionInterface $db,
        private ProcessingPurposeRegistry $purposes,
        private RetentionPolicyRegistry $policies,
    ) {}

    /** @return list<string> */
    abstract protected function subjects(int $limit, ?string $subject): array;

    public function resourceIds(string $subjectPersonId): array
    {
        return $this->subjects(1, $subjectPersonId);
    }

    public function code(): string
    {
        return $this->resourceType() . '.retention';
    }

    public function supportsPurpose(string $purposeCode): bool
    {
        $purpose = $this->purposes->get($purposeCode);
        return $purpose !== null && in_array($this->category(), $purpose->dataCategories, true)
            && $this->policies->get($purpose->retentionPolicyCode) !== null;
    }

    public function candidates(int $limit, ?string $subjectPersonId = null, ?RetentionCursor $after = null): iterable
    {
        if ($limit < 1) {
            return;
        }
        $purposes = array_filter($this->purposes->retentionCodes(), $this->supportsPurpose(...));
        if ($purposes === []) {
            return;
        }
        foreach ($this->subjects($limit, $subjectPersonId) as $subject) {
            foreach ($purposes as $purposeCode) {
                if ($after?->covers($subject, $purposeCode)) {
                    continue;
                }
                $purpose = $this->purposes->get($purposeCode);
                $policy = $purpose === null ? null : $this->policies->get($purpose->retentionPolicyCode);
                if ($policy === null) {
                    continue;
                }
                $params = [':subject' => $subject];
                $date = match ($policy->trigger) {
                    'withdrawal' => $this->db->createCommand(
                        'SELECT max(withdrawn_at)::text FROM core.privacy_consents
                         WHERE subject_person_id = CAST(:subject AS uuid) AND purpose_code = :purpose AND NOT legacy_record',
                        [...$params, ':purpose' => $purposeCode],
                    )->queryScalar(),
                    'person_archived' => $this->db->createCommand(
                        'SELECT archived_at::text FROM core.persons WHERE id = CAST(:subject AS uuid)',
                        $params,
                    )->queryScalar(),
                    'account_archived' => $this->db->createCommand(
                        'SELECT CASE WHEN bool_and(archived_at IS NOT NULL) THEN max(archived_at)::text END
                         FROM core.accounts WHERE person_id = CAST(:subject AS uuid)',
                        $params,
                    )->queryScalar(),
                    default => null,
                };
                yield new RetentionCandidate(
                    $subject,
                    $this->resourceType(),
                    $subject,
                    $purposeCode,
                    $policy->code,
                    $policy->trigger,
                    is_string($date) ? new DateTimeImmutable($date) : null,
                    $this->code(),
                );
                if (--$limit === 0) {
                    return;
                }
            }
        }
    }
}
