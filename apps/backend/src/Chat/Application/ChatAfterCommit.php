<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Realtime\Application\RealtimeEvent;
use App\Realtime\Application\RealtimeService;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Shared post-commit push boundary for Chat services.
 *
 * Realtime events are written to the outbox inside the operation transaction and only
 * pushed to subscribers after the transaction commits. When an outer transaction is
 * still active the relay worker delivers them later, preserving after-commit ordering.
 */
final readonly class ChatAfterCommit
{
    public function __construct(
        private ConnectionInterface $db,
        private RealtimeService $realtime,
    ) {}

    /** @param list<RealtimeEvent> $events */
    public function push(array $events): void
    {
        if ($this->db instanceof PdoConnectionInterface && $this->db->getActivePdo()->inTransaction()) {
            return;
        }
        $this->realtime->tryPushEvents($events);
    }
}
