<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Audit\Application\AuditService;
use App\Core\Audit\Application\WriteAuditEventCommand;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Privacy\Domain\MachineCode;
use App\Core\Time\Application\ClockInterface;
use DateTimeImmutable;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ProcessingBlockService implements ProcessingBlockPolicy
{
    private const ACTIVE_BLOCKS = <<<'SQL'
        WITH purposes AS (SELECT jsonb_array_elements_text(CAST(:purposes AS jsonb)) AS code),
        active_blocks AS (
            SELECT b.subject_person_id, b.resource_id
            FROM core.privacy_processing_blocks b
            WHERE b.released_at IS NULL AND b.started_at <= CAST(:now AS timestamptz)
              AND (b.expires_at IS NULL OR b.expires_at > CAST(:now AS timestamptz))
              AND (b.scope_type = 'subject'
                OR (b.scope_type = 'purpose' AND b.purpose_code IN (SELECT code FROM purposes))
                OR (b.scope_type = 'resource' AND b.resource_type = :resource_type
                    AND (b.purpose_code IS NULL OR b.purpose_code IN (SELECT code FROM purposes))))
        )
        SQL;

    public function __construct(
        private ConnectionInterface $db,
        private ClockInterface $clock,
        private ProcessingPurposeRegistry $purposes,
        private AuditService $audit,
    ) {}

    public function createBlock(
        AuthenticatedIdentity $actor,
        string $subjectPersonId,
        string $scopeType,
        ?string $purposeCode,
        ?string $resourceType,
        ?string $resourceId,
        string $reasonCode,
        ?string $sourceRequestId = null,
        ?DateTimeImmutable $expiresAt = null,
    ): string {
        MachineCode::assert($reasonCode);
        if ($purposeCode !== null) {
            MachineCode::assert($purposeCode);
            if ($this->purposes->get($purposeCode) === null) {
                throw new DomainException('Unknown processing purpose.');
            }
        }
        if ($resourceType !== null) {
            MachineCode::assert($resourceType);
        }
        if (!match ($scopeType) {
            'subject' => $purposeCode === null && $resourceType === null && $resourceId === null,
            'purpose' => $purposeCode !== null && $resourceType === null && $resourceId === null,
            'resource' => $resourceType !== null && $resourceId !== null,
            default => false,
        }) {
            throw new DomainException('Invalid processing block scope.');
        }
        return $this->db->transaction(function () use ($actor, $subjectPersonId, $scopeType, $purposeCode, $resourceType, $resourceId, $reasonCode, $sourceRequestId, $expiresAt): string {
            $now = $this->clock->now();
            if ($expiresAt !== null && $expiresAt <= $now) {
                throw new DomainException('Block expiration must follow creation.');
            }
            $subject = $this->db->createCommand(
                'SELECT id FROM core.persons WHERE id = CAST(:id AS uuid) FOR SHARE',
                [':id' => $subjectPersonId],
            )->queryScalar();
            if ($subject === false || $subject === null) {
                throw new DomainException('Subject not found.');
            }
            if ($sourceRequestId !== null) {
                $request = $this->db->createCommand(<<<'SQL'
                    SELECT id FROM core.data_subject_requests
                    WHERE id = CAST(:id AS uuid) AND subject_person_id = CAST(:subject AS uuid)
                    FOR SHARE
                    SQL, [':id' => $sourceRequestId, ':subject' => $subjectPersonId])->queryScalar();
                if ($request === false || $request === null) {
                    throw new DomainException('Source request does not belong to subject.');
                }
            }
            $this->db->createCommand(
                'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
                [':key' => implode(':', [$subjectPersonId, $scopeType, $purposeCode ?? '', $resourceType ?? '',
                    $resourceId ?? '', $sourceRequestId ?? '', $reasonCode])],
            )->queryScalar();
            $existing = $this->db->createCommand(<<<'SQL'
                SELECT id::text FROM core.privacy_processing_blocks
                WHERE subject_person_id = CAST(:subject AS uuid) AND scope_type = :scope
                  AND purpose_code IS NOT DISTINCT FROM :purpose
                  AND resource_type IS NOT DISTINCT FROM :resource_type
                  AND resource_id IS NOT DISTINCT FROM CAST(:resource_id AS uuid)
                  AND source_request_id IS NOT DISTINCT FROM CAST(:request AS uuid)
                  AND reason_code = :reason
                  AND released_at IS NULL AND (expires_at IS NULL OR expires_at > CAST(:now AS timestamptz))
                LIMIT 1 FOR UPDATE
                SQL, [':subject' => $subjectPersonId, ':scope' => $scopeType, ':purpose' => $purposeCode,
                ':resource_type' => $resourceType, ':resource_id' => $resourceId, ':request' => $sourceRequestId,
                ':reason' => $reasonCode, ':now' => $now->format(DATE_ATOM)])->queryScalar();
            if (is_string($existing)) {
                return $existing;
            }
            $id = $this->db->createCommand(<<<'SQL'
                INSERT INTO core.privacy_processing_blocks
                    (subject_person_id, scope_type, purpose_code, resource_type, resource_id,
                     reason_code, source_request_id, started_at, expires_at, created_by_account_id)
                VALUES (CAST(:subject AS uuid), :scope, :purpose, :resource_type, CAST(:resource_id AS uuid),
                        :reason, CAST(:request AS uuid), CAST(:now AS timestamptz),
                        CAST(:expires AS timestamptz), CAST(:actor AS uuid)) RETURNING id::text
                SQL, [':subject' => $subjectPersonId, ':scope' => $scopeType, ':purpose' => $purposeCode,
                ':resource_type' => $resourceType, ':resource_id' => $resourceId, ':reason' => $reasonCode,
                ':request' => $sourceRequestId, ':now' => $now->format(DATE_ATOM),
                ':expires' => $expiresAt?->format(DATE_ATOM), ':actor' => $actor->accountId])->queryScalar();
            if (!is_string($id)) {
                throw new DomainException('Block could not be saved.');
            }
            $this->record(
                $actor,
                'privacy.processing_block.created',
                $id,
                array_filter(['scopeType' => $scopeType, 'purposeCode' => $purposeCode, 'reasonCode' => $reasonCode]),
            );
            return $id;
        });
    }

    public function releaseBlock(AuthenticatedIdentity $actor, string $id, string $reasonCode): bool
    {
        MachineCode::assert($reasonCode);
        return $this->db->transaction(function () use ($actor, $id, $reasonCode): bool {
            $row = $this->db->createCommand(
                'SELECT released_at, scope_type, purpose_code FROM core.privacy_processing_blocks WHERE id = CAST(:id AS uuid) FOR UPDATE',
                [':id' => $id],
            )->queryOne();
            if (!is_array($row)) {
                throw new DomainException('Block not found.');
            }
            if ($row['released_at'] !== null) {
                return false;
            }
            $this->db->createCommand(<<<'SQL'
                UPDATE core.privacy_processing_blocks
                SET released_at = CAST(:now AS timestamptz), released_by_account_id = CAST(:actor AS uuid),
                    release_reason_code = :reason WHERE id = CAST(:id AS uuid)
                SQL, [':now' => $this->clock->now()->format(DATE_ATOM), ':actor' => $actor->accountId,
                ':reason' => $reasonCode, ':id' => $id])->execute();
            $this->record(
                $actor,
                'privacy.processing_block.released',
                $id,
                array_filter(['scopeType' => (string) $row['scope_type'], 'purposeCode' => $row['purpose_code'], 'reasonCode' => $reasonCode]),
            );
            return true;
        });
    }

    /** @return list<array<array-key, mixed>> */
    public function listActiveForSubject(string $subjectPersonId): array
    {
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT id::text, scope_type, purpose_code, resource_type, resource_id::text,
                   reason_code, source_request_id::text, started_at, expires_at
            FROM core.privacy_processing_blocks
            WHERE subject_person_id = CAST(:subject AS uuid) AND released_at IS NULL
              AND (expires_at IS NULL OR expires_at > CAST(:now AS timestamptz))
            ORDER BY started_at, id
            SQL, [':subject' => $subjectPersonId, ':now' => $this->clock->now()->format(DATE_ATOM)])->queryAll();
        return $rows;
    }

    public function isBlocked(string $subjectPersonId, ?string $purposeCode = null, ?string $resourceType = null, ?string $resourceId = null): bool
    {
        return $this->blockedResources(
            [['subject' => $subjectPersonId, 'resource' => $resourceId]],
            $resourceType,
            $purposeCode === null ? [] : [$purposeCode],
        ) !== [];
    }

    public function blockedResources(array $requests, ?string $resourceType, array $purposeCodes): array
    {
        return array_column($this->blockedPairs($requests, $resourceType, $purposeCodes), 'resource');
    }

    public function blockedPairs(array $requests, ?string $resourceType, array $purposeCodes): array
    {
        if ($requests === []) {
            return [];
        }
        /** @var list<array{subject:string,resource:?string}> $blocked */
        $blocked = $this->db->createCommand(self::ACTIVE_BLOCKS . <<<'SQL'

            SELECT requested.subject::text, requested.resource
            FROM jsonb_to_recordset(CAST(:requests AS jsonb)) AS requested(subject uuid, resource text)
            WHERE EXISTS (
                SELECT 1 FROM active_blocks b
                WHERE b.subject_person_id = requested.subject
                  AND (b.resource_id IS NULL OR b.resource_id = CAST(requested.resource AS uuid))
            )
            SQL, [
            ':requests' => json_encode($requests, JSON_THROW_ON_ERROR),
            ':purposes' => json_encode($purposeCodes, JSON_THROW_ON_ERROR),
            ':resource_type' => $resourceType,
            ':now' => $this->clock->now()->format(DATE_ATOM),
        ])->queryAll();
        return $blocked;
    }

    public function excludedResources(array $subjects, string $resourceType, array $purposeCodes): ?array
    {
        if ($subjects === []) {
            return [];
        }
        /** @var list<string|null> $resources */
        $resources = $this->db->createCommand(self::ACTIVE_BLOCKS . <<<'SQL'

            SELECT DISTINCT resource_id::text FROM active_blocks
            WHERE subject_person_id IN (SELECT jsonb_array_elements_text(CAST(:subjects AS jsonb))::uuid)
            SQL, [
            ':subjects' => json_encode($subjects, JSON_THROW_ON_ERROR),
            ':purposes' => json_encode($purposeCodes, JSON_THROW_ON_ERROR),
            ':resource_type' => $resourceType,
            ':now' => $this->clock->now()->format(DATE_ATOM),
        ])->queryColumn();
        $ids = [];
        foreach ($resources as $id) {
            if ($id === null) {
                return null;
            }
            $ids[] = $id;
        }
        return $ids;
    }

    /** @param array<string, mixed> $metadata */
    private function record(AuthenticatedIdentity $actor, string $action, string $id, array $metadata): void
    {
        $this->audit->record(new WriteAuditEventCommand(
            'account',
            $actor->accountId,
            $action,
            resourceType: 'core.privacy_processing_block',
            resourceId: $id,
            metadata: $metadata,
        ));
    }
}
