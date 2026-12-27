<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure;

use App\Core\Privacy\Application\PagedRetentionCandidateContributor;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionResourceInventory as Contributor;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Domain\RetentionCandidate;
use App\Core\Privacy\Domain\RetentionCursor;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Uses deployment-defined Core purposes and retention durations, never invents them. */
final readonly class RetentionCandidateContributor implements Contributor, PagedRetentionCandidateContributor
{
    public function __construct(private ConnectionInterface $db, private ProcessingPurposeRegistry $purposes, private RetentionPolicyRegistry $policies) {}
    public function code(): string
    {
        return 'storage.space_retention';
    }
    public function category(): string
    {
        return 'storage';
    }

    public function resourceType(): string
    {
        return 'storage.space';
    }

    public function resourceIds(string $subjectPersonId): array
    {
        $rows = $this->db->createCommand(
            'SELECT id::text FROM storage.spaces WHERE subject_person_id = CAST(:subject AS uuid) ORDER BY spaces.id LIMIT 1001',
            [':subject' => $subjectPersonId],
        )->queryAll();
        return array_map(static fn(array $row): string => (string) $row['id'], $rows);
    }

    public function supportsPurpose(string $purposeCode): bool
    {
        $purpose = $this->purposes->get($purposeCode);
        return $purpose !== null && in_array('storage', $purpose->dataCategories, true)
            && $this->policies->get($purpose->retentionPolicyCode) !== null;
    }
    public function candidates(int $limit, ?string $subjectPersonId = null, ?RetentionCursor $after = null): iterable
    {
        if ($limit < 1) {
            return;
        }
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT id::text, subject_person_id::text AS subject FROM storage.spaces
            WHERE subject_person_id IS NOT NULL
                AND (CAST(:subject AS uuid) IS NULL OR subject_person_id = CAST(:subject AS uuid))
                AND (CAST(:after AS uuid) IS NULL OR id >= CAST(:after AS uuid))
            ORDER BY spaces.id LIMIT :limit
            SQL, [':subject' => $subjectPersonId, ':after' => $after?->resourceId,
            ':limit' => min(1001, $limit) + (int) ($after !== null)])->queryAll();
        $count = 0;
        $purposes = $this->purposes->retentionCodes();
        foreach ($rows as $row) {
            foreach ($purposes as $purposeCode) {
                if ($after?->covers((string) $row['id'], $purposeCode)) {
                    continue;
                }
                if (!$this->supportsPurpose($purposeCode)) {
                    continue;
                }
                $purpose = $this->purposes->get($purposeCode);
                $policy = $purpose === null ? null : $this->policies->get($purpose->retentionPolicyCode);
                if ($policy === null) {
                    continue;
                }
                $params = [':subject' => $row['subject']];
                $value = match ($policy->trigger) {
                    'withdrawal' => $this->db->createCommand(
                        'SELECT max(withdrawn_at)::text FROM core.privacy_consents
                        WHERE subject_person_id=CAST(:subject AS uuid) AND purpose_code=:purpose AND legacy_record=false',
                        [...$params, ':purpose' => $purposeCode],
                    )->queryScalar(),
                    'account_archived' => $this->db->createCommand('SELECT greatest((SELECT archived_at FROM core.persons WHERE id=CAST(:subject AS uuid)),
                        (SELECT max(archived_at) FROM core.accounts WHERE person_id=CAST(:subject AS uuid)))::text', $params)->queryScalar(),
                    'relationship_end' => $this->db->createCommand('SELECT max(left_at)::text FROM core.organization_memberships WHERE person_id=CAST(:subject AS uuid)', $params)->queryScalar(),
                    default => null,
                };
                yield new RetentionCandidate(
                    (string) $row['subject'],
                    'storage.space',
                    (string) $row['id'],
                    $purposeCode,
                    $policy->code,
                    $policy->trigger,
                    is_string($value) && $value !== '' ? new DateTimeImmutable($value) : null,
                    $this->code(),
                );
                if (++$count >= $limit) {
                    return;
                }
            }
        }
    }
}
