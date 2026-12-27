<?php

declare(strict_types=1);

namespace App\Core\Privacy\Infrastructure;

use App\Core\Privacy\Application\PersonalDataErasureHandler;
use App\Core\Privacy\Application\RetentionResourceInventory;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Subject-scoped resources are removed only inside an approved Core erasure item. */
abstract readonly class SubjectErasureHandler implements PersonalDataErasureHandler
{
    public function __construct(
        protected ConnectionInterface $db,
        private RetentionResourceInventory $inventory,
    ) {}

    abstract protected function erase(string $subject): void;

    final public function resourceType(): string
    {
        return $this->inventory->resourceType();
    }

    final public function code(): string
    {
        return $this->resourceType() . '.erasure';
    }

    final public function supportsAction(string $action): bool
    {
        return $action === 'delete';
    }

    final public function owns(string $subjectPersonId, string $resourceId): bool
    {
        return $subjectPersonId === $resourceId && $this->inventory->resourceIds($subjectPersonId) === [$subjectPersonId];
    }

    final public function reconcile(string $itemId): ?string
    {
        $receipt = $this->db->createCommand(
            'SELECT subject_deleted_at FROM core.privacy_erasure_items
             WHERE id = CAST(:item AS uuid) AND resource_type = :type AND subject_deleted_at IS NOT NULL',
            [':item' => $itemId, ':type' => $this->resourceType()],
        )->queryScalar();
        return is_string($receipt) ? 'deleted' : null;
    }

    final public function execute(string $subjectPersonId, string $resourceId, string $action, string $itemId): string
    {
        if (!$this->supportsAction($action) || $subjectPersonId !== $resourceId) {
            throw new DomainException('Invalid subject erasure action or resource.');
        }
        return $this->db->transaction(function () use ($itemId, $subjectPersonId): string {
            $item = $this->db->createCommand(<<<'SQL'
                SELECT i.subject_deleted_at, i.status, c.status AS case_status
                FROM core.privacy_erasure_items i JOIN core.privacy_erasure_cases c ON c.id = i.case_id
                WHERE i.id = CAST(:item AS uuid) AND i.resource_type = :type
                  AND c.subject_person_id = CAST(:subject AS uuid) AND i.resource_id = c.subject_person_id
                  AND (i.planned_action IS NULL OR i.planned_action = 'delete')
                FOR UPDATE OF i, c
                SQL, [':item' => $itemId, ':type' => $this->resourceType(), ':subject' => $subjectPersonId])->queryOne();
            if (!is_array($item)) {
                throw new DomainException('Subject erasure item unavailable.');
            }
            if ($item['subject_deleted_at'] !== null) {
                return 'deleted';
            }
            if ($item['status'] !== 'in_progress' || $item['case_status'] !== 'in_progress'
                || !$this->owns($subjectPersonId, $subjectPersonId)) {
                throw new DomainException('Subject erasure not in progress or ownership changed.');
            }
            $this->erase($subjectPersonId);
            if ($this->inventory->resourceIds($subjectPersonId) !== []) {
                throw new DomainException('Subject-owned resources remain.');
            }
            $this->db->createCommand(
                "UPDATE core.privacy_erasure_items SET planned_action = 'delete', subject_deleted_at = clock_timestamp()
                 WHERE id = CAST(:item AS uuid)",
                [':item' => $itemId],
            )->execute();
            return 'deleted';
        });
    }
}
