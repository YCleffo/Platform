<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Chat\Infrastructure\ChatRetention;
use App\Core\Audit\Application\AuditService;
use App\Core\Audit\Application\WriteAuditEventCommand;
use App\Core\Privacy\Application\LegalHoldService;
use App\Core\Privacy\Application\ProcessingBlockPolicy;
use App\Core\Privacy\Application\RetentionEvaluator;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Inspect historical for-all deletions without reading bodies into application memory. */
final readonly class DeletedMessageCleanup
{
    public function __construct(
        private ConnectionInterface $db,
        private ChatMessagePrivacy $privacy,
        private ChatRetention $inventory,
        private RetentionEvaluator $retention,
        private LegalHoldService $holds,
        private ProcessingBlockPolicy $blocks,
        private AuditService $audit,
    ) {}

    /** @return array{affected:int,edits:int,events:int,previews:int,blocked:int,cleaned:int} */
    public function run(string $org, int $limit, bool $execute = false): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Invalid message cleanup limit.');
        }
        $counts = ['affected' => 0, 'edits' => 0, 'events' => 0, 'previews' => 0, 'blocked' => 0, 'cleaned' => 0];
        $after = null;
        do {
            $rows = $this->db->createCommand(<<<'SQL'
                SELECT m.id::text, m.room_id::text AS room, m.body IS NOT NULL AS has_body,
                       (SELECT count(*) FROM chat.message_edits WHERE message_id = m.id) AS edits
                FROM chat.messages m WHERE m.organization_id = :org AND m.deleted_for_all AND m.deleted_at IS NOT NULL
                  AND (CAST(:after AS uuid) IS NULL OR m.id > CAST(:after AS uuid))
                ORDER BY m.id LIMIT 200
                SQL, [':org' => $org, ':after' => $after])->queryAll();
            if ($rows === []) {
                break;
            }
            $batch = [];
            foreach ($rows as $row) {
                $batch[] = ['id' => (string) $row['id'], 'room' => (string) $row['room']];
            }
            $copies = $this->privacy->copyCounts($org, $batch);
            foreach ($rows as $row) {
                $id = $after = (string) $row['id'];
                $edits = (int) $row['edits'];
                $events = $copies['events'][$id] ?? 0;
                $previews = $copies['previews'][$id] ?? 0;
                if (!$row['has_body'] && $edits + $events + $previews === 0) {
                    continue;
                }
                ++$counts['affected'];
                $counts['edits'] += $edits;
                $counts['events'] += $events;
                $counts['previews'] += $previews;
                if ($execute && $counts['cleaned'] < $limit) {
                    ++$counts[$this->clean($org, (string) $row['room'], $id) ? 'cleaned' : 'blocked'];
                }
            }
        } while (count($rows) === 200);
        return $counts;
    }

    private function clean(string $org, string $room, string $id): bool
    {
        return $this->db->transaction(function () use ($org, $room, $id): bool {
            $row = $this->db->createCommand(<<<'SQL'
                SELECT m.sender_person_id::text AS subject, m.body IS NOT NULL OR EXISTS(
                    SELECT 1 FROM chat.message_edits e WHERE e.message_id = m.id
                ) AS has_text FROM chat.messages m
                WHERE m.id = :id AND m.organization_id = :org AND m.room_id = :room
                  AND m.deleted_for_all AND m.deleted_at IS NOT NULL
                  AND NOT EXISTS(SELECT 1 FROM chat.message_edits e WHERE e.message_id = m.id
                                 AND e.editor_person_id IS DISTINCT FROM m.sender_person_id)
                FOR UPDATE
                SQL, [':id' => $id, ':org' => $org, ':room' => $room])->queryOne();
            if (!is_array($row) || !is_string($row['subject']) || !$this->eligible($row['subject'], $room, $id)) {
                return false;
            }
            if (!$row['has_text']) {
                $copies = $this->privacy->copyCounts($org, [['id' => $id, 'room' => $room]]);
                if ($copies['events'] === [] && $copies['previews'] === []) {
                    return false;
                }
            }
            $this->db->createCommand(
                'UPDATE chat.messages SET body = NULL WHERE id = :id AND body IS NOT NULL',
                [':id' => $id],
            )->execute();
            $this->privacy->clearDeletedText($org, $room, $id);
            $this->audit->record(new WriteAuditEventCommand(
                actorType: 'system',
                actorAccountId: null,
                action: 'chat.deleted_text.cleaned',
                resourceType: 'chat.message',
                resourceId: $id,
            ));
            return true;
        });
    }

    private function eligible(string $subject, string $room, string $id): bool
    {
        $decisions = [];
        foreach ($this->inventory->candidates(1001, $subject) as $candidate) {
            if (count($decisions) >= 1000) {
                return false;
            }
            $decisions[] = $this->retention->evaluate($candidate);
            foreach (['chat.account' => $subject, 'chat.room' => $room, 'chat.message' => $id,
                'chat_room' => $room, 'chat_message' => $id] as $type => $resource) {
                if ($this->holds->findForResource($subject, $type, $resource, $candidate->purposeCode) !== null
                    || $this->blocks->isBlocked($subject, $candidate->purposeCode, $type, $resource)) {
                    return false;
                }
            }
        }
        return $this->retention->aggregate($decisions) === 'eligible_delete';
    }
}
