<?php

declare(strict_types=1);

namespace App\Realtime\Infrastructure;

use App\Core\Privacy\Application\ErasureResourceGuard;
use App\Core\Privacy\Infrastructure\SubjectErasureHandler;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class RealtimeErasureHandler extends SubjectErasureHandler
{
    public function __construct(
        ConnectionInterface $db,
        private RealtimeRetention $inventory,
        private ErasureResourceGuard $guard,
    ) {
        parent::__construct($db, $inventory);
    }

    protected function erase(string $subject): void
    {
        $params = $this->inventory->bindings($subject);
        $this->guard->assertReleased('realtime', $subject, $this->resourceType(), [$subject]);
        /** @var list<array{id:string,status:string}> $connections */
        $connections = $this->db->createCommand(
            'SELECT id::text, status' . RealtimeRetention::CONNECTIONS . ' ORDER BY id FOR UPDATE',
            $params,
        )->queryAll();
        foreach ($connections as $connection) {
            if ($connection['status'] !== 'disconnected') {
                throw new DomainException('Active realtime connections require review.');
            }
        }
        $ids = array_column($connections, 'id');
        $this->guard->assertReleased('realtime', $subject, 'realtime.connection', $ids);
        $after = 0;
        do {
            // Keep the batch limit out of the lookup. Otherwise PostgreSQL walks a large outbox by seq
            // and computes the keys of every event instead of using the retention index. The materialized
            // rows are read in their own order, so a batch still locks no more than it handles.
            /** @var list<array{seq:int,event_id:string}> $rows */
            $rows = $this->db->createCommand(
                'WITH matched AS MATERIALIZED (SELECT seq, event_id::text' . RealtimeRetention::events()
                . ' AND seq > :after ORDER BY seq FOR UPDATE) SELECT seq, event_id FROM matched LIMIT 500',
                [...$params, ':after' => $after],
            )->queryAll();
            if ($rows === []) {
                break;
            }
            $events = array_column($rows, 'event_id');
            $this->guard->assertReleased('realtime', $subject, 'realtime.event', $events);
            $batch = [...$params, ':events' => '{' . implode(',', $events) . '}'];
            // Removing a sole recipient or a targetAccountId filter could turn a private delivery into a broadcast.
            $this->db->createCommand(<<<'SQL'
                DELETE FROM realtime.outbox_events WHERE event_id = ANY(CAST(:events AS uuid[]))
                  AND (lower(channel) = 'user:' || CAST(:person AS text)
                    OR lower(payload->>'targetAccountId') = ANY(CAST(:accounts AS text[]))
                    OR (aggregate_type = 'presence' AND lower(aggregate_id) = CAST(:person AS text))
                    OR (target_person_ids IS NOT NULL AND jsonb_array_length(target_person_ids) > 0 AND NOT EXISTS (
                        SELECT 1 FROM jsonb_array_elements_text(target_person_ids) p WHERE lower(p) <> CAST(:person AS text))))
                SQL, $batch)->execute();
            $this->db->createCommand(<<<'SQL'
                UPDATE realtime.outbox_events SET
                    actor_person_id = NULLIF(actor_person_id, CAST(:person AS uuid)),
                    actor_account_id = CASE WHEN actor_account_id = ANY(CAST(:accounts AS uuid[]))
                        OR actor_person_id = CAST(:person AS uuid) THEN NULL ELSE actor_account_id END,
                    aggregate_id = CASE WHEN lower(aggregate_id) = CAST(:person AS text)
                        OR lower(aggregate_id) = ANY(CAST(:accounts AS text[])) THEN '' ELSE aggregate_id END,
                    target_person_ids = CASE WHEN target_person_ids IS NULL THEN NULL ELSE (
                        SELECT coalesce(jsonb_agg(p ORDER BY n), '[]'::jsonb)
                        FROM jsonb_array_elements_text(target_person_ids) WITH ORDINALITY AS recipients(p,n)
                        WHERE lower(p) <> CAST(:person AS text)) END,
                    payload = payload - ARRAY(
                        SELECT k FROM jsonb_each_text(payload) AS fields(k,v)
                        WHERE (k IN ('personId','senderPersonId') AND lower(v) = CAST(:person AS text))
                           OR (k = 'accountId' AND lower(v) = ANY(CAST(:accounts AS text[]))))
                WHERE event_id = ANY(CAST(:events AS uuid[]))
                SQL, $batch)->execute();
            $after = $rows[array_key_last($rows)]['seq'];
        } while (count($rows) === 500);
        $this->db->createCommand(
            'DELETE FROM realtime.connections WHERE id = ANY(CAST(:ids AS uuid[]))',
            [':ids' => '{' . implode(',', $ids) . '}'],
        )->execute();
    }
}
