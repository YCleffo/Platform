<?php

declare(strict_types=1);

namespace ControlPlane\Refund\Application;

use ControlPlane\Shared\Application\IsolatedBatch;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;

final readonly class ReconcileRefunds
{
    private IsolatedBatch $batch;

    public function __construct(private Connection $connection, private SubmitRefund $submission, ?IsolatedBatch $batch = null)
    {
        $this->batch = $batch ?? new IsolatedBatch($connection);
    }

    /** @return array{selected: int, completed: int, pending: int, failed: int} */
    public function reconcile(int $limit, string $correlationId): array
    {
        if ($limit < 1 || $limit > 1000 || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid refund reconciliation request.');
        }
        $ids = $this->connection->fetchFirstColumn("SELECT id FROM commercial.refunds WHERE status = 'pending'
            AND (review_status IS NULL OR review_status='approved') AND last_error_code IS DISTINCT FROM 'refund_manual_review'
            ORDER BY GREATEST(COALESCE(last_attempted_at, created_at), updated_at), id LIMIT ?", [$limit], [ParameterType::INTEGER]);
        $result = ['selected' => count($ids), 'completed' => 0, 'pending' => 0, 'failed' => 0];
        $result['failed'] = $this->batch->run('refund.reconcile', $correlationId, $ids, function (string $id) use ($correlationId, &$result): void {
            ++$result[$this->submission->submit($id, $correlationId) ? 'completed' : 'pending'];
        });

        return $result;
    }
}
