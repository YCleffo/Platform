<?php

declare(strict_types=1);

namespace App\Realtime\Infrastructure;

use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Application\SubjectAccounts;
use App\Core\Privacy\Infrastructure\SubjectRetention;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class RealtimeRetention extends SubjectRetention
{
    // Durable non-chat envelopes only. Presence/typing in Redis are ephemeral.
    private const KEYS = 'realtime.retention_keys(e.actor_person_id, e.actor_account_id, e.channel,
        e.aggregate_type, e.aggregate_id, e.payload, e.target_person_ids)';

    public function __construct(
        ConnectionInterface $db,
        ProcessingPurposeRegistry $purposes,
        RetentionPolicyRegistry $policies,
        private SubjectAccounts $accounts,
    ) {
        parent::__construct($db, $purposes, $policies);
    }

    public function category(): string
    {
        return 'realtime';
    }

    public function resourceType(): string
    {
        return 'realtime.account';
    }

    public function installed(): bool
    {
        return (bool) $this->db->createCommand("SELECT to_regclass('realtime.outbox_events') IS NOT NULL")->queryScalar();
    }

    /** @return array{':person':string,':accounts':string} */
    public function bindings(string $person): array
    {
        return [':person' => $person, ':accounts' => '{' . implode(',', $this->accounts->ids($person)) . '}'];
    }

    public static function events(): string
    {
        return " FROM realtime.outbox_events e WHERE e.event_type NOT LIKE 'chat.%'
            AND " . self::KEYS . " && (ARRAY['p:' || CAST(:person AS text)]
                || ARRAY(SELECT 'a:' || id FROM unnest(CAST(:accounts AS text[])) AS accounts(id)))";
    }

    public const CONNECTIONS = ' FROM realtime.connections
        WHERE person_id = CAST(:person AS uuid) OR account_id = ANY(CAST(:accounts AS uuid[]))';

    protected function subjects(int $limit, ?string $subject): array
    {
        if (!$this->installed()) {
            return [];
        }
        if ($subject !== null) {
            $found = $this->db->createCommand(
                'SELECT 1' . self::CONNECTIONS . ' UNION ALL SELECT 1' . self::events() . ' LIMIT 1',
                $this->bindings($subject),
            )->queryScalar();
            return $found ? [$subject] : [];
        }
        $keys = self::KEYS;
        $rows = $this->db->createCommand(<<<SQL
            WITH ids AS (
                SELECT CASE left(ref, 2) WHEN 'p:' THEN 'person' ELSE 'account' END AS kind,
                    substring(ref FROM 3) AS id
                FROM realtime.outbox_events e
                CROSS JOIN LATERAL unnest({$keys}) AS refs(ref)
                WHERE e.event_type NOT LIKE 'chat.%' AND pg_input_is_valid(substring(ref FROM 3), 'uuid')
                UNION SELECT 'person', person_id::text FROM realtime.connections
                UNION SELECT 'account', account_id::text FROM realtime.connections
            )
            (SELECT kind, id FROM ids WHERE kind = 'person' ORDER BY id LIMIT :size)
            UNION ALL
            (SELECT kind, id FROM ids WHERE kind = 'account' ORDER BY id LIMIT :size)
            SQL, [':size' => $limit])->queryAll();
        $people = [];
        $actors = [];
        foreach ($rows as $row) {
            if ($row['kind'] === 'account') {
                $actors[] = (string) $row['id'];
            } else {
                $people[] = (string) $row['id'];
            }
        }
        return array_slice(array_values(array_unique([...$people, ...$this->accounts->subjects($actors)])), 0, $limit);
    }
}
