<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Chat\Application\ChatRoomVisibility;
use App\Realtime\Application\RealtimeEvent;
use App\Realtime\Application\RealtimeService;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Persistent notification delivery, channel preference gating, and after-commit realtime publication.
 */
final readonly class NotificationDeliveryService
{
    public function __construct(
        private ConnectionInterface $db,
        private RealtimeService $realtime,
        private NotificationInboxService $inbox,
        private NotificationAccess $access,
        private ?NotificationEmailDelivery $email = null,
    ) {}

    /**
     * Emits a persistent notification + real-time push event. Safe inside or outside caller transactions.
     */
    public function notify(
        string $organizationId,
        string $personId,
        NotificationRequest $request,
        ?string $historyCreatedAt = null,
    ): ?array {
        if ($historyCreatedAt !== null && ($request->accountId === null || $request->parentStudentId === null || $request->eventKey === null
            || !in_array($request->kind, ['parent_family_invited', 'parent_family_confirmed'], true))) {
            throw new \InvalidArgumentException('Only completed family activation events can be recorded as history.');
        }
        if (!$this->access->availability->enabled()) {
            return null;
        }

        if (($request->category === 'message' && $request->roomId === null)
            || !$this->access->canDeliverFamilyResource($organizationId, $personId, $request->accountId, $request->parentStudentId, $request->kind, $request->resourceId)
            || $this->access->eligibleRecipients($organizationId, [$personId], $request->accountId, $request->roomId, $request->messageId) === []) {
            return null;
        }

        $prefs = $this->resolveChannelPreferences($organizationId, [$personId], $request->category, $request->accountId);
        $personPref = $prefs[$personId] ?? ['inApp' => true, 'realtime' => true, 'email' => false];
        if (!$personPref['inApp']) {
            return null;
        }

        return $this->db->transaction(function () use (
            $organizationId,
            $personId,
            $request,
            $personPref,
            $historyCreatedAt,
        ): ?array {
            $row = $this->db->createCommand(
                'INSERT INTO notifications.items (
                    organization_id, person_id, account_id, category, kind, title, body,
                    room_id, message_id, resource_type, resource_id, resource_path,
                    event_key, group_key, parent_student_id, priority, payload, created_at, read_at
                ) VALUES (
                    CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), :cat, :kind, :title, :body,
                    CAST(:room AS uuid), CAST(:msg AS uuid), :rtype, CAST(:rid AS uuid), :rpath,
                    :ek, :gkey, CAST(:student AS uuid), :prio, CAST(:payload AS jsonb),
                    COALESCE(CAST(:historyAt AS timestamptz), now()),
                    CASE WHEN CAST(:historyAt AS timestamptz) IS NOT NULL THEN now() END
                )
                ON CONFLICT (organization_id, person_id, event_key) WHERE event_key IS NOT NULL DO NOTHING
                RETURNING
                    id::text, category, kind, title, body,
                    room_id::text AS "roomId", message_id::text AS "messageId",
                    resource_type AS "resourceType", resource_id::text AS "resourceId",
                    resource_path AS "resourcePath", group_key AS "groupKey",
                    priority, created_at::text AS "createdAt"',
                self::insertParameters($organizationId, $request) + [
                    ':person' => $personId,
                    ':historyAt' => $historyCreatedAt,
                ],
            )->queryOne();

            if (!is_array($row)) {
                return null;
            }

            $row['payload'] = $request->payload;
            if ($historyCreatedAt !== null) {
                // The insert trigger enqueues Push even for read items. Close those jobs before commit.
                $this->db->createCommand(
                    "UPDATE notifications.push_deliveries SET closed_at = now(), outcome = 'skipped'
                     WHERE notification_id = CAST(:id AS uuid) AND closed_at IS NULL",
                    [':id' => $row['id']],
                )->execute();
                return $row;
            }
            if (($personPref['email'] ?? false) && $this->email !== null) {
                $this->email->queue((string) $row['id'], $organizationId, $personId, $request);
            }
            $this->realtime->publish(
                organizationId: $organizationId,
                channel: 'user:' . $personId,
                eventType: 'notification.created',
                payload: self::createdPayload($request, $personPref['realtime']),
                actorAccountId: $request->accountId,
                actorPersonId: null,
                targetPersonIds: [$personId],
                aggregateType: 'notification',
                aggregateId: (string) $row['id'],
            );

            return $row;
        });
    }

    /**
     * Batch-inserts notifications for multiple recipients and returns outbox event specs
     * so callers inside a transaction can publish them in one batch and push after commit.
     *
     * @param list<string> $personIds
     * @return list<RealtimeEvent>
     */
    public function notifyBatch(string $organizationId, array $personIds, NotificationRequest $request): array
    {
        if (!$this->access->availability->enabled()) {
            // A disabled feed must not acknowledge an event that never reached the inbox.
            if ($request->category === 'billing') {
                throw new \DomainException('Billing notification delivery is paused.');
            }
            return [];
        }
        if ($request->category === 'message' && $request->roomId === null) {
            return [];
        }
        $cleanPersonIds = array_values(array_unique(array_filter($personIds, static fn(string $p): bool => $p !== '')));
        if (isset(NotificationTypeRegistry::FAMILY_RESOURCES[$request->kind])) {
            $cleanPersonIds = array_values(array_filter(
                $cleanPersonIds,
                fn(string $person): bool => $this->access->canDeliverFamilyResource(
                    $organizationId,
                    $person,
                    $request->accountId,
                    $request->parentStudentId,
                    $request->kind,
                    $request->resourceId,
                ),
            ));
        }
        $cleanPersonIds = $this->access->eligibleRecipients($organizationId, $cleanPersonIds, $request->accountId, $request->roomId, $request->messageId);
        if ($cleanPersonIds === []) {
            return [];
        }

        $prefs = $this->resolveChannelPreferences($organizationId, $cleanPersonIds, $request->category, $request->accountId);
        $allowedInAppIds = array_values(array_filter(
            $cleanPersonIds,
            static fn(string $pid): bool => ($prefs[$pid]['inApp'] ?? true) === true,
        ));
        if ($allowedInAppIds === []) {
            return [];
        }

        $valuesSql = [];
        $params = self::insertParameters($organizationId, $request);
        foreach ($allowedInAppIds as $i => $pid) {
            $valuesSql[] = sprintf(
                '(CAST(:org AS uuid), CAST(:person%d AS uuid), CAST(:account AS uuid), :cat, :kind, :title, :body, CAST(:room AS uuid), CAST(:msg AS uuid), :rtype, CAST(:rid AS uuid), :rpath, :prio, CAST(:payload AS jsonb), :ek, CAST(:student AS uuid), :gkey)',
                $i,
            );
            $params[':person' . $i] = $pid;
        }

        $rows = $this->db->createCommand(
            'INSERT INTO notifications.items (
                organization_id, person_id, account_id, category, kind, title, body,
                room_id, message_id, resource_type, resource_id, resource_path,
                priority, payload, event_key, parent_student_id, group_key
             ) VALUES ' . implode(', ', $valuesSql) . '
             ON CONFLICT (organization_id, person_id, event_key) WHERE event_key IS NOT NULL DO NOTHING
             RETURNING id::text, person_id::text AS "personId"',
            $params,
        )->queryAll();

        $eventSpecs = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $pid = (string) ($r['personId'] ?? '');
            if ($pid === '') {
                continue;
            }
            if ($this->email !== null && ($prefs[$pid]['email'] ?? false)) {
                $this->email->queue((string) $r['id'], $organizationId, $pid, $request);
            }
            $eventSpecs[] = [
                'organizationId' => $organizationId,
                'channel' => 'user:' . $pid,
                'eventType' => 'notification.created',
                'payload' => self::createdPayload($request, $prefs[$pid]['realtime'] ?? true),
                'actorAccountId' => null,
                'actorPersonId' => null,
                'targetPersonIds' => [$pid],
                'aggregateType' => 'notification',
                'aggregateId' => (string) $r['id'],
            ];
        }

        return $this->realtime->publishBatch($eventSpecs);
    }

    /** @return array<non-empty-string, string|null> */
    private static function insertParameters(string $organizationId, NotificationRequest $request): array
    {
        return [
            ':org' => $organizationId,
            ':account' => $request->accountId,
            ':cat' => $request->category,
            ':kind' => $request->kind,
            ':title' => $request->title,
            ':body' => $request->body,
            ':room' => $request->roomId,
            ':msg' => $request->messageId,
            ':rtype' => $request->resourceType,
            ':rid' => $request->resourceId,
            ':rpath' => $request->resourcePath,
            ':ek' => $request->eventKey,
            ':gkey' => $request->groupKey,
            ':student' => $request->parentStudentId,
            ':prio' => $request->priority,
            ':payload' => $request->payload === [] ? '{}' : json_encode($request->payload, JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array<string, bool|string|null> */
    private static function createdPayload(NotificationRequest $request, bool $present): array
    {
        $payload = [
            'priority' => $request->priority,
            'category' => $request->category,
            'family' => $request->parentStudentId !== null,
            'present' => $present,
            'targetAccountId' => $request->accountId,
        ];
        if ($request->category === 'media' && $request->parentStudentId === null) {
            // Keep the inbox invalidation for every asset. Drive confirms the upload once per batch.
            if ($request->kind === 'media_processing_completed') {
                $payload['present'] = false;
            } elseif ($request->kind === 'media_processing_failed') {
                $payload['kind'] = $request->kind;
            }
        }
        return $payload;
    }

    /**
     * Resolves per-recipient inApp and realtime preferences for a notification category.
     * Security notifications are never suppressed.
     *
     * @param list<string> $personIds
     * @return array<string, array{inApp: bool, realtime: bool, email: bool}>
     */
    private function resolveChannelPreferences(string $organizationId, array $personIds, string $category, ?string $accountId): array
    {
        if ($category === 'security' || $personIds === []) {
            return [];
        }

        $rows = $this->db->createCommand(
            'SELECT DISTINCT ON (a.person_id)
                    a.person_id::text AS "personId",
                    COALESCE(p.in_app, true) AS "inApp",
                    COALESCE(p.realtime, true) AS "realtime",
                    COALESCE(p.email, false) AS "email"
             FROM core.accounts a
             LEFT JOIN notifications.preferences p
               ON p.account_id = a.id
              AND p.category = :cat
              AND p.organization_id IN (CAST(:org AS uuid), CAST(:zero AS uuid))
             WHERE a.person_id = ANY(CAST(:persons AS uuid[]))
               AND a.status = \'active\' AND (CAST(:account AS uuid) IS NULL OR a.id = CAST(:account AS uuid))
             ORDER BY a.person_id, (p.organization_id = CAST(:org AS uuid)) DESC NULLS LAST',
            [
                ':cat' => $category,
                ':org' => $organizationId,
                ':zero' => NotificationAccess::ZERO_ORG,
                ':persons' => '{' . implode(',', $personIds) . '}',
                ':account' => $accountId,
            ],
        )->queryAll();

        $out = [];
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            $pid = (string) ($row['personId'] ?? '');
            if ($pid !== '') {
                $out[$pid] = [
                    'inApp' => (bool) ($row['inApp'] ?? true),
                    'realtime' => (bool) ($row['realtime'] ?? true),
                    'email' => (bool) ($row['email'] ?? false),
                ];
            }
        }
        return $out;
    }

    /**
     * @param array<array-key, mixed> $personIds
     * @return list<RealtimeEvent>
     */
    public function notifyRoomMessage(
        string $organizationId,
        array $personIds,
        string $roomId,
        string $messageId,
        string $senderPersonId,
        string $title,
        string $preview,
    ): array {
        $recipients = [];
        foreach ($personIds as $personId) {
            if (is_string($personId)) {
                $recipients[] = $personId;
            }
        }
        return $this->notifyBatch(
            organizationId: $organizationId,
            personIds: $recipients,
            request: new NotificationRequest(
                category: 'message',
                kind: 'message',
                title: $title,
                body: $preview,
                roomId: $roomId,
                messageId: $messageId,
                resourceType: 'chat_room',
                resourceId: $roomId,
                resourcePath: '/chat/' . $roomId,
                payload: ['roomId' => $roomId, 'messageId' => $messageId, 'senderPersonId' => $senderPersonId],
                eventKey: 'chat:message:' . $messageId,
                groupKey: 'message:' . $roomId,
            ),
        );
    }

    /** @param list<string> $initiatedCalls */
    public function eraseChatAuthor(string $person, array $initiatedCalls): void
    {
        $this->db->createCommand(
            "UPDATE notifications.items SET body = '', payload = payload - 'senderPersonId'
             WHERE category = 'message' AND payload->>'senderPersonId' = :person",
            [':person' => $person],
        )->execute();
        if ($initiatedCalls !== []) {
            $this->db->createCommand(
                "UPDATE notifications.items SET body = '', title = ''
                 WHERE kind = 'chat_call_missed' AND payload->>'callId' = ANY(CAST(:calls AS text[]))",
                [':calls' => '{' . implode(',', $initiatedCalls) . '}'],
            )->execute();
        }
    }

    /**
     * @param list<array{id:string,room:string}> $messages
     * @return array<string,int>
     */
    public function messagePreviewCounts(string $organizationId, array $messages): array
    {
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT m.id::text, count(*) AS previews
            FROM jsonb_to_recordset(CAST(:messages AS jsonb)) AS m(id uuid, room uuid)
            JOIN notifications.items i ON i.organization_id = :org AND i.room_id = m.room AND i.message_id = m.id
              AND i.category = 'message' AND i.body <> ''
            GROUP BY m.id
            SQL, [':org' => $organizationId, ':messages' => json_encode($messages, JSON_THROW_ON_ERROR)])->queryAll();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['id']] = (int) $row['previews'];
        }
        return $counts;
    }

    public function clearMessagePreview(string $organizationId, string $roomId, string $messageId): void
    {
        $this->db->createCommand(
            "UPDATE notifications.items SET body = ''
             WHERE organization_id = CAST(:org AS uuid) AND room_id = CAST(:room AS uuid)
               AND message_id = CAST(:id AS uuid) AND category = 'message' AND body <> ''",
            [':org' => $organizationId, ':room' => $roomId, ':id' => $messageId],
        )->execute();
    }

    /** Marks notices only through the confirmed cursor and returns a private inbox invalidation. */
    public function markRoomRead(
        string $organizationId,
        string $personId,
        string $roomId,
        string $messageId,
        string $messageCreatedAt,
        string $accountId,
    ): ?RealtimeEvent {
        if (!$this->access->availability->enabled()
            || $this->access->eligibleRecipients($organizationId, [$personId], $accountId, $roomId, null) === []) {
            return null;
        }
        $changed = $this->db->createCommand(
            'UPDATE notifications.items n SET read_at = now()
             FROM (' . ChatRoomVisibility::MESSAGE_RECIPIENTS . ') m
             WHERE n.organization_id = CAST(:org AS uuid) AND n.person_id = CAST(:person AS uuid)
               AND (n.account_id IS NULL OR n.account_id = CAST(:account AS uuid))
               AND n.room_id = CAST(:room AS uuid) AND n.read_at IS NULL
               AND m.message_id = n.message_id AND m.room_id = n.room_id AND m.organization_id = n.organization_id
               AND m.person_id = n.person_id
               AND (m.created_at, m.message_id) <= (CAST(:at AS timestamptz), CAST(:message AS uuid))',
            [
                ':org' => $organizationId,
                ':person' => $personId,
                ':room' => $roomId,
                ':message' => $messageId,
                ':account' => $accountId,
                ':at' => $messageCreatedAt,
            ],
        )->execute();
        if ($changed === 0) {
            return null;
        }

        return $this->realtime->publish(
            organizationId: $organizationId,
            channel: 'user:' . $personId,
            eventType: 'notifications.updated',
            payload: ['action' => 'room_read', 'unreadCount' => $this->inbox->unreadCount($organizationId, $personId, $accountId), 'targetAccountId' => $accountId],
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'notification',
            aggregateId: $personId,
        );
    }
}
