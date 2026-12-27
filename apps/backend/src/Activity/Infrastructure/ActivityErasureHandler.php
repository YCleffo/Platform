<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure;

use App\Core\Privacy\Infrastructure\SubjectErasureHandler;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ActivityErasureHandler extends SubjectErasureHandler
{
    public function __construct(ConnectionInterface $db, ActivityRetention $inventory)
    {
        parent::__construct($db, $inventory);
    }

    protected function erase(string $subject): void
    {
        // Imported account IDs can belong to the operator. Attempt events cascade by attempt ID.
        $this->db->createCommand(
            'DELETE FROM activity.attempts WHERE participant_person_id = CAST(:subject AS uuid)',
            [':subject' => $subject],
        )->execute();
    }
}
