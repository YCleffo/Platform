<?php

declare(strict_types=1);

namespace App\Realtime\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Shared\Application\HttpError;
use Predis\ClientInterface;
use Throwable;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Transactional Outbox + Redis Pub/Sub + Presence + Typing + Signed WS Ticket service.
 *
 * Delivery guarantee: at-least-once with durable PostgreSQL outbox, lease-based locking (`locked_until`),
 * exponential retry backoff (`next_retry_at`), dead-lettering (`dead_lettered_at`),
 * and client/server `eventId`/`seq` deduplication.
 * Out-of-order transaction commits are preserved because `relayPending()` scans `dispatched_at IS NULL`
 * ordered by `seq ASC` rather than advancing past a monotonic watermark.
 */
final readonly class RealtimeService
{
    public const REDIS_CHANNEL = 'platform:realtime:events';
    private const int PRESENCE_BATCH = 500;
    public const MESSAGE_EVENTS = ['chat.message.created', 'chat.message.updated'];
    public const ROOM_SCOPED_EVENTS = [
        'chat.room.created', 'chat.room.updated', 'chat.draft.updated', 'chat.message.deleted', 'chat.call.updated',
    ];

    /**
     * Live delivery and replay must resolve the same private resources.
     * @param array<string,mixed> $payload
     * @return array{type:string,id:string}|null
     */
    public static function privateResource(string $eventType, array $payload): ?array
    {
        $resource = match (true) {
            $eventType === 'activity.assigned' => ['activity.assignment', 'assignmentId'],
            str_starts_with($eventType, 'activity.attempt.') => ['activity.attempt', 'attemptId'],
            $eventType === 'storage.file.changed' => ['storage.file', 'fileId'],
            $eventType === 'classroom.session.updated' => ['classroom.session', 'sessionId'],
            $eventType === 'classroom.device.updated' => ['device', 'deviceId'],
            default => null,
        };
        if ($resource === null) {
            return null;
        }
        $id = $payload[$resource[1]] ?? null;
        return ['type' => $resource[0], 'id' => is_string($id) ? $id : ''];
    }


    public function __construct(
        private ConnectionInterface $db,
        private ClientInterface $redis,
        private RealtimeChannelAuthorizerInterface $authorizer,
        private string $ticketSecret = '',
    ) {}

    public static function assertUuid(string $value, string $field = 'id'): string
    {
        if (!\App\Api\Shared\Uuid::isAny($value)) {
            throw new HttpError(422, 'invalid_uuid', "Invalid {$field}");
        }
        return strtolower($value);
    }

    /**
     * Enqueues a durable realtime event in PostgreSQL outbox and publishes via Redis immediately when outside TX.
     *
     * @param array<string, mixed> $payload
     * @param list<string>|null $targetPersonIds
     */
    public function publish(
        string $organizationId,
        string $channel,
        string $eventType,
        array $payload,
        ?string $actorAccountId = null,
        ?string $actorPersonId = null,
        ?array $targetPersonIds = null,
        string $aggregateType = '',
        string $aggregateId = '',
    ): RealtimeEvent {
        $inTransaction = $this->db instanceof PdoConnectionInterface
            && $this->db->getActivePdo()->inTransaction();

        $row = $this->db->createCommand(
            <<<'SQL'
            INSERT INTO realtime.outbox_events (
                organization_id, channel, event_type, aggregate_type, aggregate_id,
                actor_account_id, actor_person_id, payload, target_person_ids
            ) VALUES (
                CAST(:org AS uuid), :channel, :eventType, :aggType, :aggId,
                CAST(:actorAccount AS uuid), CAST(:actorPerson AS uuid), CAST(:payload AS jsonb), CAST(:targets AS jsonb)
            )
            RETURNING
                seq, event_id::text AS "eventId", organization_id::text AS "organizationId",
                channel, event_type AS "eventType", aggregate_type AS "aggregateType", aggregate_id AS "aggregateId",
                actor_account_id::text AS "actorAccountId", actor_person_id::text AS "actorPersonId",
                payload::text AS "payloadJson", target_person_ids::text AS "targetsJson",
                created_at::text AS "createdAt"
            SQL,
            [
                ':org' => $organizationId,
                ':channel' => $channel,
                ':eventType' => $eventType,
                ':aggType' => $aggregateType,
                ':aggId' => $aggregateId,
                ':actorAccount' => $actorAccountId,
                ':actorPerson' => $actorPersonId,
                ':payload' => self::outboxPayload($eventType, $payload),
                ':targets' => $targetPersonIds === null ? null : json_encode($targetPersonIds, JSON_THROW_ON_ERROR),
            ],
        )->queryOne();

        if (!is_array($row)) {
            throw new \RuntimeException('Failed to insert realtime outbox event.');
        }

        $event = self::hydrateRow($row);
        if (!$inTransaction) {
            $this->tryPushEvents([$event]);
        }

        return $event;
    }

    /**
     * Batch-enqueues durable realtime events in PostgreSQL outbox in a single statement.
     *
     * @param list<array{
     *     organizationId: string,
     *     channel: string,
     *     eventType: string,
     *     payload: array<string, mixed>,
     *     actorAccountId?: ?string,
     *     actorPersonId?: ?string,
     *     targetPersonIds?: ?list<string>,
     *     aggregateType?: string,
     *     aggregateId?: string,
     * }> $specs
     * @return list<RealtimeEvent>
     */
    public function publishBatch(array $specs): array
    {
        if ($specs === []) {
            return [];
        }
        if (count($specs) === 1) {
            $s = $specs[0];
            return [$this->publish(
                organizationId: $s['organizationId'],
                channel: $s['channel'],
                eventType: $s['eventType'],
                payload: $s['payload'],
                actorAccountId: $s['actorAccountId'] ?? null,
                actorPersonId: $s['actorPersonId'] ?? null,
                targetPersonIds: $s['targetPersonIds'] ?? null,
                aggregateType: $s['aggregateType'] ?? '',
                aggregateId: $s['aggregateId'] ?? '',
            )];
        }

        $inTransaction = $this->db instanceof PdoConnectionInterface
            && $this->db->getActivePdo()->inTransaction();

        // A large organization can exceed PostgreSQL's bind parameter limit (nine per event).
        if (count($specs) > 500) {
            $events = $this->db->transaction(function () use ($specs): array {
                $events = [];
                foreach (array_chunk($specs, 500) as $batch) {
                    array_push($events, ...$this->publishBatch($batch));
                }
                return $events;
            });
            if (!$inTransaction) {
                $this->tryPushEvents($events);
            }
            return $events;
        }

        $valuesSql = [];
        $params = [];
        foreach ($specs as $i => $s) {
            $valuesSql[] = sprintf(
                '(CAST(:org%d AS uuid), :chan%d, :type%d, :aggType%d, :aggId%d, CAST(:acc%d AS uuid), CAST(:per%d AS uuid), CAST(:pay%d AS jsonb), CAST(:tgt%d AS jsonb))',
                $i,
                $i,
                $i,
                $i,
                $i,
                $i,
                $i,
                $i,
                $i,
            );
            $params[':org' . $i] = $s['organizationId'];
            $params[':chan' . $i] = $s['channel'];
            $params[':type' . $i] = $s['eventType'];
            $params[':aggType' . $i] = $s['aggregateType'] ?? '';
            $params[':aggId' . $i] = $s['aggregateId'] ?? '';
            $params[':acc' . $i] = $s['actorAccountId'] ?? null;
            $params[':per' . $i] = $s['actorPersonId'] ?? null;
            $params[':pay' . $i] = self::outboxPayload($s['eventType'], $s['payload']);
            $targets = $s['targetPersonIds'] ?? null;
            $params[':tgt' . $i] = $targets === null ? null : json_encode($targets, JSON_THROW_ON_ERROR);
        }

        $sql = 'INSERT INTO realtime.outbox_events (
                organization_id, channel, event_type, aggregate_type, aggregate_id,
                actor_account_id, actor_person_id, payload, target_person_ids
            ) VALUES ' . implode(', ', $valuesSql) . '
            RETURNING
                seq, event_id::text AS "eventId", organization_id::text AS "organizationId",
                channel, event_type AS "eventType", aggregate_type AS "aggregateType", aggregate_id AS "aggregateId",
                actor_account_id::text AS "actorAccountId", actor_person_id::text AS "actorPersonId",
                payload::text AS "payloadJson", target_person_ids::text AS "targetsJson",
                created_at::text AS "createdAt"';

        $rows = $this->db->createCommand($sql, $params)->queryAll();
        $events = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $events[] = self::hydrateRow($r);
        }

        if (!$inTransaction) {
            $this->tryPushEvents($events);
        }

        return $events;
    }

    /**
     * Pushes a specific list of already-committed outbox events directly to Redis Pub/Sub
     * without scanning or locking `realtime.outbox_events`, marking `dispatched_at` ONLY after publish succeeds.
     *
     * @param list<RealtimeEvent> $events
     */
    public function tryPushEvents(array $events): int
    {
        if ($events === []) {
            return 0;
        }
        usort($events, static fn(RealtimeEvent $a, RealtimeEvent $b): int => $a->seq <=> $b->seq);

        $succeededSeqs = [];
        $failed = [];

        if (count($events) > 1 && $this->redis instanceof \Predis\Client) {
            $encodedBySeq = [];
            foreach ($events as $event) {
                $encodedBySeq[$event->seq] = json_encode($event->toArray(), JSON_THROW_ON_ERROR);
            }
            try {
                $pipe = $this->redis->pipeline();
                if ($pipe instanceof \Predis\Pipeline\Pipeline) {
                    foreach ($encodedBySeq as $json) {
                        $pipe->publish(self::REDIS_CHANNEL, $json);
                    }
                    $pipe->execute();
                } else {
                    foreach ($encodedBySeq as $json) {
                        $this->redis->publish(self::REDIS_CHANNEL, $json);
                    }
                }
                $succeededSeqs = array_keys($encodedBySeq);
            } catch (Throwable $e) {
                $err = mb_substr($e->getMessage(), 0, 500);
                foreach (array_keys($encodedBySeq) as $seq) {
                    $failed[] = ['seq' => $seq, 'error' => $err];
                }
            }
        } else {
            foreach ($events as $event) {
                try {
                    $this->redis->publish(self::REDIS_CHANNEL, json_encode($event->toArray(), JSON_THROW_ON_ERROR));
                    $succeededSeqs[] = $event->seq;
                } catch (Throwable $e) {
                    $failed[] = ['seq' => $event->seq, 'error' => mb_substr($e->getMessage(), 0, 500)];
                }
            }
        }

        if ($succeededSeqs !== []) {
            $pgArray = '{' . implode(',', array_map('intval', $succeededSeqs)) . '}';
            $this->db->createCommand(
                'UPDATE realtime.outbox_events
                 SET dispatched_at = COALESCE(dispatched_at, clock_timestamp()),
                     locked_until = NULL,
                     attempts = attempts + 1,
                     last_error = NULL
                 WHERE seq = ANY(CAST(:seqs AS bigint[]))',
                [':seqs' => $pgArray],
            )->execute();
        }

        foreach ($failed as $fail) {
            $this->db->createCommand(
                "UPDATE realtime.outbox_events
                 SET locked_until = NULL,
                     attempts = attempts + 1,
                     next_retry_at = now() + (LEAST(300, POWER(2, LEAST(attempts + 1, 8))) * interval '1 second'),
                     dead_lettered_at = CASE WHEN attempts + 1 >= max_attempts THEN now() ELSE NULL END,
                     last_error = :err
                 WHERE seq = :seq",
                [':err' => $fail['error'], ':seq' => $fail['seq']],
            )->execute();
        }

        return count($succeededSeqs);
    }

    /** An API caller can nudge the relay only after any enclosing application transaction commits. */
    public function relayCommittedPending(int $limit = 100): int
    {
        return $this->db->getTransaction() === null ? $this->relayPending($limit) : 0;
    }

    /**
     * Claims un-dispatched durable events using lease locking (`locked_until`), publishes to Redis,
     * and sets `dispatched_at` ONLY after Redis publish succeeds. Failed events receive exponential backoff
     * and are dead-lettered when `attempts >= max_attempts`.
     */
    public function relayPending(int $limit = 100): int
    {
        /** @var list<array{event: RealtimeEvent, attempts: int}> $claimed */
        $claimed = [];
        $this->db->transaction(function () use ($limit, &$claimed): void {
            $rows = $this->db->createCommand(
                <<<'SQL'
                WITH claimed AS (
                    SELECT seq
                    FROM realtime.outbox_events
                    WHERE dispatched_at IS NULL
                      AND dead_lettered_at IS NULL
                      AND (locked_until IS NULL OR locked_until < now())
                      AND (next_retry_at IS NULL OR next_retry_at <= now())
                    ORDER BY seq ASC
                    LIMIT :limit
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE realtime.outbox_events o
                SET locked_until = now() + interval '15 seconds',
                    attempts = o.attempts + 1
                FROM claimed c
                WHERE o.seq = c.seq
                RETURNING
                    o.seq, o.event_id::text AS "eventId", o.organization_id::text AS "organizationId",
                    o.channel, o.event_type AS "eventType", o.aggregate_type AS "aggregateType", o.aggregate_id AS "aggregateId",
                    o.actor_account_id::text AS "actorAccountId", o.actor_person_id::text AS "actorPersonId",
                    o.payload::text AS "payloadJson", o.target_person_ids::text AS "targetsJson",
                    o.created_at::text AS "createdAt", o.attempts
                SQL,
                [':limit' => max(1, min(500, $limit))],
            )->queryAll();

            /** @var array<string, mixed> $r */
            foreach ($rows as $r) {
                $claimed[] = [
                    'event' => self::hydrateRow($r),
                    'attempts' => (int) ($r['attempts'] ?? 1),
                ];
            }
        });

        if ($claimed === []) {
            return 0;
        }

        usort(
            $claimed,
            /**
             * @param array{event: RealtimeEvent, attempts: int} $a
             * @param array{event: RealtimeEvent, attempts: int} $b
             */
            static fn(array $a, array $b): int => $a['event']->seq <=> $b['event']->seq,
        );

        $succeededSeqs = [];
        $failed = [];
        foreach ($claimed as $entry) {
            $event = $entry['event'];
            try {
                $this->redis->publish(self::REDIS_CHANNEL, json_encode($event->toArray(), JSON_THROW_ON_ERROR));
                $succeededSeqs[] = $event->seq;
            } catch (Throwable $e) {
                $failed[] = [
                    'seq' => $event->seq,
                    'attempts' => $entry['attempts'],
                    'error' => mb_substr($e->getMessage(), 0, 500),
                ];
            }
        }

        if ($succeededSeqs !== []) {
            $pgArray = '{' . implode(',', array_map('intval', $succeededSeqs)) . '}';
            $this->db->createCommand(
                'UPDATE realtime.outbox_events
                 SET dispatched_at = clock_timestamp(),
                     locked_until = NULL,
                     last_error = NULL
                 WHERE seq = ANY(CAST(:seqs AS bigint[]))',
                [':seqs' => $pgArray],
            )->execute();
        }

        foreach ($failed as $fail) {
            $backoffSeconds = min(300, 1 << min(max(1, $fail['attempts']), 8));
            $this->db->createCommand(
                "UPDATE realtime.outbox_events
                 SET locked_until = NULL,
                     next_retry_at = now() + (:backoff * interval '1 second'),
                     dead_lettered_at = CASE WHEN attempts >= max_attempts THEN now() ELSE NULL END,
                     last_error = :err
                 WHERE seq = :seq",
                [
                    ':backoff' => $backoffSeconds,
                    ':err' => $fail['error'],
                    ':seq' => $fail['seq'],
                ],
            )->execute();
        }

        return count($succeededSeqs);
    }

    /**
     * sinceSeq is the previous page boundary. resumeSeq stays fixed throughout a reconnect.
     * An event committed after the cursor became visible could not have reached Redis before
     * the cursor transaction began. Include all pending or later dispatches, regardless of seq.
     *
     * @return list<array<string, mixed>>
     */
    public function sinceSeq(
        string $accountId,
        string $personId,
        string $organizationId,
        string $channel,
        int $sinceSeq,
        int $limit = 200,
        ?int $resumeSeq = null,
    ): array {
        if (!$this->authorizer->canSubscribe($accountId, $personId, $organizationId, $channel)) {
            throw new HttpError(403, 'channel_forbidden');
        }

        $visible = <<<'SQL'
            organization_id = CAST(:org AS uuid)
              AND channel = :channel
              AND (target_person_ids IS NULL OR target_person_ids @> CAST(:personJson AS jsonb))
              AND (event_type NOT LIKE 'workspace.%' OR :workspaceAllowed = 1)
              AND (event_type NOT IN ('activity.modules.changed', 'activity.mafia.lobbies.changed') OR :activityAllowed = 1)
              AND (event_type NOT LIKE 'chat.%' OR :chatAllowed = 1)
              AND ((event_type NOT LIKE 'notification.%' AND event_type NOT LIKE 'notifications.%')
                   OR (:notificationsAllowed = 1
                      AND (:chatAllowed = 1 OR (payload->>'category' IS DISTINCT FROM 'message' AND payload->>'action' IS DISTINCT FROM 'room_read'))
                      AND (payload->>'targetAccountId' IS NULL OR payload->>'targetAccountId' = :viewerAccount)))
              AND (channel NOT LIKE 'user:%' OR event_type NOT IN (SELECT jsonb_array_elements_text(CAST(:roomEvents AS jsonb)))
                   OR payload->>'roomId' = ANY(CAST(:visibleRooms AS text[])))
            SQL;
        // The late part is found through its dispatch time, never by reading the history below the cursor.
        // The cursor row may be gone after erasure: its closest predecessor with a day of margin stands in for it.
        $sql = <<<SQL
            WITH late AS MATERIALIZED (
                SELECT * FROM realtime.outbox_events own_event
                WHERE {$visible}
                  AND seq > :sinceSeq AND seq <= :resumeSeq
                  AND (dispatched_at IS NULL OR dispatched_at >= COALESCE((
                      SELECT CASE WHEN marker.seq = :resumeSeq THEN marker.created_at
                                  ELSE marker.created_at - interval '1 day' END
                      FROM realtime.outbox_events marker
                      WHERE marker.organization_id = CAST(:org AS uuid) AND marker.seq <= :resumeSeq
                      ORDER BY marker.seq DESC LIMIT 1
                  ), '-infinity'::timestamptz))
            ), tail AS (
                SELECT * FROM realtime.outbox_events own_event
                WHERE {$visible}
                  AND seq > GREATEST(CAST(:sinceSeq AS bigint), CAST(:resumeSeq AS bigint))
                ORDER BY seq LIMIT :limit
            )
            SELECT
                seq, event_id::text AS "eventId", organization_id::text AS "organizationId",
                channel, event_type AS "eventType", aggregate_type AS "aggregateType", aggregate_id AS "aggregateId",
                actor_account_id::text AS "actorAccountId", actor_person_id::text AS "actorPersonId",
                payload::text AS "payloadJson", target_person_ids::text AS "targetsJson",
                created_at::text AS "createdAt"
            FROM (SELECT * FROM late UNION ALL SELECT * FROM tail) events
            ORDER BY seq ASC
            LIMIT :limit
            SQL;
        $limit = max(1, min(500, $limit));
        $private = str_starts_with($channel, 'user:');
        $room = str_starts_with($channel, 'room:') ? substr($channel, 5) : null;
        $chat = $room !== null || ($private && $this->authorizer->canReceiveChatEvents($accountId, $organizationId));
        $params = [
            ':org' => $organizationId,
            ':channel' => $channel,
            ':sinceSeq' => max(0, $sinceSeq),
            ':resumeSeq' => max(0, $resumeSeq ?? 0),
            ':personJson' => json_encode([$personId], JSON_THROW_ON_ERROR),
            ':viewerAccount' => $accountId,
            ':workspaceAllowed' => (int) $this->authorizer->canReceiveWorkspaceEvents($accountId, $organizationId),
            ':activityAllowed' => (int) (str_starts_with($channel, 'org:')
                && $this->authorizer->canReceiveActivityOrganizationEvents($accountId, $organizationId)),
            ':chatAllowed' => (int) $chat,
            ':roomEvents' => json_encode(self::ROOM_SCOPED_EVENTS, JSON_THROW_ON_ERROR),
            ':notificationsAllowed' => (int) ($private && $this->authorizer->canReceiveNotificationEvents($accountId, $organizationId)),
            ':visibleRooms' => $private && $chat ? $this->authorizer->visibleRoomList($accountId, $personId, $organizationId) : '{}',
            ':limit' => $limit,
        ];

        $out = [];
        do {
            // Authorize the events actually read, then fill skipped positions with subsequent visible events.
            $events = [];
            $resources = [];
            $messages = [];
            /** @var array<string, mixed> $row */
            foreach ($this->db->createCommand($sql, $params)->queryAll() as $row) {
                $event = self::hydrateRow($row);
                $params[':sinceSeq'] = $event->seq;
                $resource = self::privateResource($event->eventType, $event->payload);
                $message = in_array($event->eventType, self::MESSAGE_EVENTS, true);
                $events[] = [$event, $resource, $message];
                if ($private && $resource !== null) {
                    $resources[$resource['type']][] = $resource['id'];
                }
                if ($message && $room !== null) {
                    $messages[] = $event->aggregateId;
                }
            }
            $visible = [];
            foreach ($resources as $type => $ids) {
                $visible[$type] = array_fill_keys(
                    $this->authorizer->visibleResourceIds($accountId, $personId, $organizationId, $type, $ids),
                    true,
                );
            }
            $visibleMessages = $room === null || $messages === [] ? [] : array_fill_keys(
                $this->authorizer->visibleMessageIds($organizationId, $personId, $room, $messages),
                true,
            );
            foreach ($events as [$event, $resource, $message]) {
                if ($resource !== null && !isset($visible[$resource['type']][$resource['id']])) {
                    continue;
                }
                if ($message && (!isset($visibleMessages[$event->aggregateId]) || ($event->payload['roomId'] ?? null) !== $room)) {
                    continue;
                }
                $out[] = self::clientEvent($event->toArray());
                if (count($out) >= $limit) {
                    return $out;
                }
            }
            if (count($events) < $params[':limit']) {
                return $out;
            }
            $params[':limit'] = max(64, $limit);
        } while (true);
    }

    /** Remove private chat deliveries and the erased actor from shared envelopes. */
    public function eraseChatAuthor(string $person): void
    {
        $this->db->createCommand(
            "DELETE FROM realtime.outbox_events WHERE event_type LIKE 'chat.%'
             AND (channel = :channel OR target_person_ids = jsonb_build_array(CAST(:person AS text)))",
            [':channel' => 'user:' . $person, ':person' => $person],
        )->execute();
        $this->db->createCommand(
            "UPDATE realtime.outbox_events SET
                actor_account_id = CASE WHEN actor_person_id = CAST(:person AS uuid) THEN NULL ELSE actor_account_id END,
                actor_person_id = NULLIF(actor_person_id, CAST(:person AS uuid)),
                target_person_ids = target_person_ids - CAST(:person AS text),
                payload = CASE WHEN payload->>'personId' = CAST(:person AS text) THEN payload - 'personId' ELSE payload END
             WHERE event_type LIKE 'chat.%'
               AND (actor_person_id = CAST(:person AS uuid) OR jsonb_exists(target_person_ids, CAST(:person AS text))
                    OR payload->>'personId' = CAST(:person AS text))",
            [':person' => $person],
        )->execute();
    }

    /**
     * @param list<array{id:string,room:string}> $messages
     * @return array<string,int>
     */
    public function chatMessageCopyCounts(string $organizationId, array $messages): array
    {
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT m.id, count(*) AS copies
            FROM jsonb_to_recordset(CAST(:messages AS jsonb)) AS m(id text, room text)
            JOIN realtime.outbox_events e ON e.organization_id = :org AND e.channel = 'room:' || m.room
              AND e.event_type IN ('chat.message.created', 'chat.message.updated')
              AND e.payload->'message' IS NOT NULL
              AND (e.aggregate_id = m.id OR e.payload #>> '{message,replyTo,id}' = m.id)
            GROUP BY m.id
            SQL, [':org' => $organizationId, ':messages' => json_encode($messages, JSON_THROW_ON_ERROR)])->queryAll();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['id']] = (int) $row['copies'];
        }
        return $counts;
    }

    /** Keep sequence positions while removing the message and copies quoted by replies. */
    public function redactChatMessage(string $organizationId, string $roomId, string $messageId): void
    {
        $this->db->createCommand(
            "UPDATE realtime.outbox_events
             SET payload = CASE WHEN aggregate_id = :message THEN payload - 'message'
                                ELSE payload #- '{message,replyTo}' END
             WHERE organization_id = CAST(:org AS uuid) AND channel = :channel
               AND event_type IN ('chat.message.created', 'chat.message.updated')
               AND (aggregate_id = :message OR payload #>> '{message,replyTo,id}' = :message)",
            [':org' => $organizationId, ':channel' => 'room:' . $roomId, ':message' => $messageId],
        )->execute();
    }

    /** @param array<string,mixed> $payload */
    private static function outboxPayload(string $type, array $payload): string
    {
        if (str_starts_with($type, 'workspace.')) {
            $payload = self::workspacePayload($type, $payload);
        }
        return $payload === [] ? '{}' : json_encode($payload, JSON_THROW_ON_ERROR);
    }

    /**
     * The operation log owns the original input and undo data. The event only
     * updates the progress indicator. Apply this boundary to older events too.
     *
     * @param array<array-key,mixed> $payload
     * @return array<string,mixed>
     */
    private static function workspacePayload(string $type, array $payload): array
    {
        if ($type === 'workspace.operation.updated') {
            $nested = $payload['operation'] ?? null;
            $operation = is_array($nested) ? $nested : $payload;
            $fields = [
                'id', 'organizationId', 'actionKey', 'actionCode', 'entityType', 'entityId', 'mode', 'status',
                'undoDeadline', 'executeAt', 'revision', 'createdAt', 'updatedAt', 'finalizedAt',
                'canUndo', 'canCancel', 'canRetry', 'errorCode', 'progress', 'scheduledFor', 'completedAt',
            ];
            $result = ['errorMessage' => null];
            foreach ($fields as $field) {
                if (array_key_exists($field, $operation) && ($operation[$field] === null || is_scalar($operation[$field]))) {
                    $result[$field] = $operation[$field];
                }
            }
            return $result;
        }
        $result = [];
        if ($type === 'workspace.trash.updated') {
            $trashId = $payload['trashId'] ?? $payload['trashItem']['id'] ?? null;
            if (is_string($trashId)) {
                $result['trashId'] = $trashId;
            }
            if (is_string($payload['action'] ?? null)) {
                $result['action'] = $payload['action'];
            }
            if (is_int($payload['purgedCount'] ?? null)) {
                $result['purgedCount'] = $payload['purgedCount'];
            }
        }
        return $result;
    }

    /**
     * Remove private fields before sending a live event or replaying an older one.
     *
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public static function clientEvent(array $event): array
    {
        $type = $event['eventType'] ?? null;
        $payload = $event['payload'] ?? null;
        if (is_string($type)) {
            if ($type === 'game.updated' || $type === 'activity.modules.changed') {
                $event['targetPersonIds'] = null;
                $event['actorAccountId'] = null;
                $event['actorPersonId'] = null;
            }
            if (str_starts_with($type, 'workspace.')) {
                $event['payload'] = self::workspacePayload($type, is_array($payload) ? $payload : []);
                $event['actorAccountId'] = null;
                $event['actorPersonId'] = null;
            }
            if ((str_starts_with($type, 'notification.') || str_starts_with($type, 'notifications.')) && is_array($payload)) {
                unset($payload['targetAccountId']);
                $event['payload'] = $payload;
                $event['actorAccountId'] = null;
            }
            if (str_starts_with($type, 'chat.')) {
                $event['actorAccountId'] = null;
                if (in_array($type, ['chat.room.created', 'chat.room.updated'], true) && is_array($event['payload'] ?? null)) {
                    $event['payload'] = ['roomId' => $event['payload']['roomId'] ?? null];
                }
            }
        }
        return $event;
    }

    public function latestSeq(string $organizationId): int
    {
        $val = $this->db->createCommand(
            'SELECT COALESCE(MAX(seq), 0) FROM realtime.outbox_events WHERE organization_id = CAST(:org AS uuid)',
            [':org' => $organizationId],
        )->queryScalar();
        return is_numeric($val) ? (int) $val : 0;
    }

    public function assertOrganizationAccess(AuthenticatedIdentity $identity, string $organizationId): string
    {
        $orgId = self::assertUuid($organizationId, 'organizationId');
        if ($identity->personId === null || $identity->personId === ''
            || !$this->authorizer->canSubscribe($identity->accountId, $identity->personId, $orgId, 'org:' . $orgId)) {
            throw new HttpError(403, 'organization_access_denied');
        }
        return $orgId;
    }

    /** @return array{ticket: string, wsPath: string, expiresAt: string, latestSeq: int, heartbeatMs: int, accountId: string, sessionId: string} */
    public function issueWsTicket(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $personId = $identity->personId;
        if ($personId === null || $personId === '' || $identity->sessionId === '') {
            throw new HttpError(403, 'access_denied');
        }
        $orgId = $this->assertOrganizationAccess($identity, $organizationId);

        $ttl = 120;
        $exp = time() + $ttl;
        $payload = json_encode([
            'accountId' => $identity->accountId,
            'personId' => $personId,
            'sessionId' => $identity->sessionId,
            'org' => $orgId,
            'iat' => time(),
            'exp' => $exp,
            'jti' => bin2hex(random_bytes(8)),
        ], JSON_THROW_ON_ERROR);

        $signingKey = $this->signingKey();
        if ($signingKey === null) {
            throw new HttpError(503, 'realtime_configuration_missing');
        }
        $encoded = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $encoded, $signingKey);
        $ticket = $encoded . '.' . $sig;

        return [
            'ticket' => $ticket,
            'wsPath' => '/ws',
            'expiresAt' => gmdate(DATE_ATOM, $exp),
            'latestSeq' => $this->latestSeq($orgId),
            'heartbeatMs' => 20000,
            'accountId' => $identity->accountId,
            'sessionId' => $identity->sessionId,
        ];
    }

    /** @return array{accountId: string, personId: string, sessionId: string, org: string, exp: int}|null */
    public function verifyWsTicket(string $ticket): ?array
    {
        $parts = explode('.', $ticket, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$encoded, $sig] = $parts;
        $signingKey = $this->signingKey();
        if ($signingKey === null) {
            return null;
        }
        $expectedSig = hash_hmac('sha256', $encoded, $signingKey);
        if (!hash_equals($expectedSig, $sig)) {
            return null;
        }
        $raw = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        if (($data['exp'] ?? 0) <= time()) {
            return null;
        }
        $accountId = (string) ($data['accountId'] ?? '');
        $personId = (string) ($data['personId'] ?? '');
        $sessionId = (string) ($data['sessionId'] ?? '');
        $orgId = (string) ($data['org'] ?? '');
        $jti = (string) ($data['jti'] ?? '');
        if ($accountId === '' || $personId === '' || $sessionId === '' || $orgId === ''
            || preg_match('/\A[a-f0-9]{16}\z/D', $jti) !== 1) {
            return null;
        }

        if (!$this->authorizer->canConnect($accountId, $personId, $sessionId, $orgId)) {
            return null;
        }

        $consumed = $this->redis->set(
            'platform:realtime:ticket:' . $jti,
            '1',
            'EX',
            300,
            'NX',
        );
        if ($consumed === null || (string) $consumed !== 'OK') {
            return null;
        }

        return [
            'accountId' => $accountId,
            'personId' => $personId,
            'sessionId' => $sessionId,
            'org' => $orgId,
            'exp' => (int) $data['exp'],
        ];
    }

    /** Stores the state for the person and tells others about it only when the person shares it. */
    public function setPresence(string $organizationId, string $personId, bool $online, ?string $clientInstanceId = null): void
    {
        $orgId = self::assertUuid($organizationId, 'organizationId');
        $pid = self::assertUuid($personId, 'personId');
        $now = gmdate(DATE_ATOM);

        try {
            $shared = $this->sharesPresence($pid);
            $previous = $this->storedPresences($orgId, [$pid])[$pid];
            if ($online || $shared) {
                $this->redis->setex(self::presenceKey($orgId, $pid), $online ? 60 : 86400 * 7, json_encode([
                    'status' => $online ? 'online' : 'offline',
                    'lastSeenAt' => $now,
                    'clientInstanceId' => $clientInstanceId,
                    'shared' => $shared,
                ], JSON_THROW_ON_ERROR));
            } else {
                $this->redis->del([self::presenceKey($orgId, $pid)]);
            }
            if ($shared) {
                $this->publishPresence($orgId, $pid, $online ? 'online' : 'offline', $now);
                if (!$this->sharesPresence($pid)) {
                    // The person hid the status while this pulse was being published.
                    $this->refreshPresenceVisibility($orgId, $pid);
                }
                return;
            }
            if ($previous !== null && $previous['shared']) {
                $this->publishPresence($orgId, $pid, 'hidden', null);
            }
            $this->publishPresence($orgId, $pid, $online ? 'online' : 'offline', $now, [$pid]);
        } catch (Throwable) {
            // Presence failure must not crash API endpoints.
        }
    }

    /** Applies a changed privacy setting to the state others have already received. */
    public function refreshPresenceVisibility(string $organizationId, string $personId): void
    {
        $orgId = self::assertUuid($organizationId, 'organizationId');
        $pid = self::assertUuid($personId, 'personId');
        $key = self::presenceKey($orgId, $pid);

        try {
            $shared = $this->sharesPresence($pid);
            $state = $this->storedPresences($orgId, [$pid])[$pid];
            $online = $state !== null && $state['status'] === 'online';
            if ($online) {
                $this->redis->setex($key, 60, json_encode(['shared' => $shared] + $state, JSON_THROW_ON_ERROR));
            } elseif (!$shared) {
                $this->redis->del([$key]);
            }
            if (!$shared) {
                $this->publishPresence($orgId, $pid, 'hidden', null);
            }
            if ($online) {
                $this->publishPresence($orgId, $pid, 'online', $state['lastSeenAt'], $shared ? null : [$pid]);
            }
        } catch (Throwable) {
            // The next presence pulse repeats the check.
        }
    }

    /**
     * @param list<string> $personIds
     * @param string|null $viewerPersonId The viewer always sees their own state.
     * @return list<array{personId: string, status: string, lastSeenAt: ?string}>
     */
    public function getPresences(string $organizationId, array $personIds, ?string $viewerPersonId = null): array
    {
        $orgId = self::assertUuid($organizationId, 'organizationId');
        $people = array_values(array_unique(array_map(
            strtolower(...),
            array_filter(array_map(trim(...), $personIds), \App\Api\Shared\Uuid::isAny(...)),
        )));

        $result = [];
        foreach (array_chunk($people, self::PRESENCE_BATCH) as $batch) {
            $viewer = $viewerPersonId === null ? [] : array_intersect($batch, [strtolower($viewerPersonId)]);
            $visible = array_fill_keys([...$viewer, ...$this->authorizer->visiblePresence(array_values(array_diff($batch, $viewer)))], true);
            try {
                $states = $this->storedPresences($orgId, array_values(array_filter($batch, static fn(string $id): bool => isset($visible[$id]))));
            } catch (Throwable) {
                $states = [];
            }
            foreach ($batch as $pid) {
                $result[] = [
                    'personId' => $pid,
                    'status' => isset($visible[$pid]) ? ($states[$pid]['status'] ?? 'offline') : 'hidden',
                    'lastSeenAt' => $states[$pid]['lastSeenAt'] ?? null,
                ];
            }
        }
        return $result;
    }

    private function sharesPresence(string $personId): bool
    {
        return $this->authorizer->visiblePresence([$personId]) === [$personId];
    }

    private static function presenceKey(string $organizationId, string $personId): string
    {
        return sprintf('presence:org:%s:person:%s', $organizationId, $personId);
    }

    /**
     * @param list<string> $personIds
     * @return array<string,array{status:'online'|'offline',lastSeenAt:?string,clientInstanceId:?string,shared:bool}|null>
     */
    private function storedPresences(string $organizationId, array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }
        /** @var list<mixed> $values */
        $values = array_values($this->redis->mget(array_map(
            static fn(string $id): string => self::presenceKey($organizationId, $id),
            $personIds,
        )));
        $states = [];
        foreach ($personIds as $index => $personId) {
            $raw = $values[$index] ?? null;
            $state = is_string($raw) ? json_decode($raw, true) : null;
            $lastSeenAt = is_array($state) ? $state['lastSeenAt'] ?? null : null;
            $client = is_array($state) ? $state['clientInstanceId'] ?? null : null;
            $states[$personId] = is_array($state) ? [
                'status' => ($state['status'] ?? null) === 'online' ? 'online' : 'offline',
                'lastSeenAt' => is_string($lastSeenAt) ? $lastSeenAt : null,
                'clientInstanceId' => is_string($client) ? $client : null,
                // States stored by the previous release have already been shown to the organization.
                'shared' => ($state['shared'] ?? true) !== false,
            ] : null;
        }
        return $states;
    }

    /**
     * @param 'online'|'offline'|'hidden' $status
     * @param list<string>|null $targetPersonIds
     */
    private function publishPresence(
        string $organizationId,
        string $personId,
        string $status,
        ?string $lastSeenAt,
        ?array $targetPersonIds = null,
    ): void {
        $event = new RealtimeEvent(
            seq: 0,
            eventId: 'ephemeral-presence-' . bin2hex(random_bytes(6)),
            organizationId: $organizationId,
            channel: 'org:' . $organizationId,
            eventType: 'presence.changed',
            aggregateType: 'presence',
            aggregateId: $personId,
            actorAccountId: null,
            actorPersonId: $personId,
            payload: ['personId' => $personId, 'status' => $status, 'lastSeenAt' => $lastSeenAt],
            targetPersonIds: $targetPersonIds,
            createdAt: gmdate(DATE_ATOM),
            ephemeral: true,
        );
        $this->redis->publish(self::REDIS_CHANNEL, json_encode($event->toArray(), JSON_THROW_ON_ERROR));
    }

    public function setTyping(
        string $accountId,
        string $personId,
        string $organizationId,
        string $roomId,
        bool $typing,
    ): void {
        $orgId = self::assertUuid($organizationId, 'organizationId');
        $rid = self::assertUuid($roomId, 'roomId');
        $channel = 'room:' . $rid;

        if (!$this->authorizer->canSubscribe($accountId, $personId, $orgId, $channel)) {
            throw new HttpError(403, 'room_access_denied');
        }

        $personName = $this->db->createCommand(
            "SELECT public_name
             FROM core.persons WHERE id = CAST(:id AS uuid)",
            [':id' => $personId],
        )->queryScalar();
        $displayName = is_string($personName) ? $personName : '';

        $now = gmdate(DATE_ATOM);
        $key = sprintf('typing:room:%s:person:%s', $rid, $personId);
        try {
            if ($typing) {
                $this->redis->setex($key, 6, $displayName);
            } else {
                $this->redis->del([$key]);
            }

            $event = new RealtimeEvent(
                seq: 0,
                eventId: 'ephemeral-typing-' . bin2hex(random_bytes(6)),
                organizationId: $orgId,
                channel: $channel,
                eventType: 'chat.typing',
                aggregateType: 'chat_room',
                aggregateId: $rid,
                actorAccountId: $accountId,
                actorPersonId: $personId,
                payload: [
                    'roomId' => $rid,
                    'personId' => $personId,
                    'displayName' => $displayName,
                    'typing' => $typing,
                    'expiresAt' => gmdate(DATE_ATOM, time() + 6),
                ],
                targetPersonIds: null,
                createdAt: $now,
                ephemeral: true,
            );
            $this->redis->publish(self::REDIS_CHANNEL, json_encode($event->toArray(), JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            // Ephemeral typing failure must not break REST calls.
        }
    }

    private function signingKey(): ?string
    {
        if ($this->ticketSecret !== '') {
            return $this->ticketSecret;
        }
        foreach (['AUTH_TOTP_ENCRYPTION_KEY', 'REALTIME_TICKET_SECRET'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $row */
    private static function hydrateRow(array $row): RealtimeEvent
    {
        $payloadDecoded = json_decode((string) ($row['payloadJson'] ?? '{}'), true);
        /** @var array<string, mixed> $payload */
        $payload = is_array($payloadDecoded) ? $payloadDecoded : [];

        $targetsDecoded = isset($row['targetsJson']) && is_string($row['targetsJson'])
            ? json_decode($row['targetsJson'], true)
            : null;
        /** @var list<string>|null $targets */
        $targets = is_array($targetsDecoded)
            ? array_values(array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $targetsDecoded))
            : null;

        return new RealtimeEvent(
            seq: (int) ($row['seq'] ?? 0),
            eventId: (string) ($row['eventId'] ?? ''),
            organizationId: (string) ($row['organizationId'] ?? ''),
            channel: (string) ($row['channel'] ?? ''),
            eventType: (string) ($row['eventType'] ?? ''),
            aggregateType: (string) ($row['aggregateType'] ?? ''),
            aggregateId: (string) ($row['aggregateId'] ?? ''),
            actorAccountId: isset($row['actorAccountId']) ? (string) $row['actorAccountId'] : null,
            actorPersonId: isset($row['actorPersonId']) ? (string) $row['actorPersonId'] : null,
            payload: $payload,
            targetPersonIds: $targets,
            createdAt: (string) ($row['createdAt'] ?? ''),
        );
    }
}
