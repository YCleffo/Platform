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
    private const REFERENCES = <<<'SQL'
        SELECT 'person' AS kind, e.actor_person_id::text AS id
        UNION ALL SELECT 'person', substring(e.channel FROM 6) WHERE e.channel LIKE 'user:%'
        UNION ALL SELECT 'person', jsonb_array_elements_text(e.target_person_ids)
        UNION ALL SELECT 'account', e.actor_account_id::text
        UNION ALL SELECT 'person', e.aggregate_id WHERE e.aggregate_type = 'presence'
        UNION ALL SELECT 'person', e.payload->>'personId'
        UNION ALL SELECT 'person', e.payload->>'senderPersonId'
        UNION ALL SELECT 'account', e.payload->>'accountId'
        UNION ALL SELECT 'account', e.payload->>'targetAccountId'
        SQL;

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
            AND EXISTS (SELECT 1 FROM (" . self::REFERENCES . ") r
                WHERE (r.kind = 'person' AND lower(r.id) = CAST(:person AS text))
                   OR (r.kind = 'account' AND lower(r.id) = ANY(CAST(:accounts AS text[]))))";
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
        $references = self::REFERENCES;
        $rows = $this->db->createCommand(<<<SQL
            WITH ids AS (
                SELECT DISTINCT r.kind, lower(r.id) AS id FROM realtime.outbox_events e
                CROSS JOIN LATERAL ({$references}) r
                WHERE e.event_type NOT LIKE 'chat.%' AND pg_input_is_valid(r.id, 'uuid')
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
