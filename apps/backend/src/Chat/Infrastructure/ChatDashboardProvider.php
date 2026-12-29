<?php

declare(strict_types=1);

namespace App\Chat\Infrastructure;

use App\Chat\Application\ChatRoomVisibility;
use App\Workspace\Application\DashboardContext;
use App\Workspace\Application\DashboardProviderInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ChatDashboardProvider implements DashboardProviderInterface
{
    public function __construct(private ConnectionInterface $db, private ChatRoomVisibility $visibility) {}

    public function code(): string
    {
        return 'chat';
    }

    public function moduleCode(): ?string
    {
        return 'chat';
    }

    public function isAvailable(DashboardContext $context): bool
    {
        return $context->isModuleEnabled('chat') && $context->hasPermission('chat.use');
    }

    public function provide(DashboardContext $context): array
    {
        $rooms = $this->db->createCommand(
            <<<'SQL'
            WITH rooms AS (
             SELECT r.id::text, r.title, r.room_type AS "roomType", r.last_activity_at::text AS "lastActivityAt",
                    (
                        SELECT count(*)::int
                        FROM chat.visible_messages msg
                        WHERE msg.room_id = r.id
                          AND msg.organization_id = r.organization_id
                          AND msg.deleted_at IS NULL
                          AND msg.deleted_for_all = false
                          AND msg.sender_person_id <> CAST(:person AS uuid)
                          AND (cm.last_read_at IS NULL OR (msg.created_at, msg.id) >
                               (cm.last_read_at, COALESCE(cm.last_read_message_id, 'ffffffff-ffff-ffff-ffff-ffffffffffff'::uuid)))
                          AND NOT EXISTS (
                              SELECT 1 FROM chat.message_deletions md
                              WHERE md.message_id = msg.id AND md.person_id = CAST(:person AS uuid)
                          )
                    ) AS "unreadCount"
             FROM chat.rooms r
             JOIN chat.active_members cm
               ON cm.room_id = r.id
              AND cm.organization_id = r.organization_id
              AND cm.person_id = CAST(:person AS uuid)
              AND cm.left_at IS NULL
              AND cm.archived_at IS NULL
             WHERE r.organization_id = CAST(:org AS uuid) AND r.id = ANY(CAST(:visibleRooms AS uuid[]))
               AND r.archived_at IS NULL
            )
            SELECT *, count(*) OVER () AS total, sum("unreadCount") OVER () AS unread
            FROM rooms
            ORDER BY "lastActivityAt"::timestamptz DESC, id DESC
            LIMIT 5
            SQL,
            [':org' => $context->organizationId, ':person' => $context->personId,
                ':visibleRooms' => $this->visibility->roomList($context->accountId, $context->personId, [$context->organizationId])],
        )->queryAll();

        $totalUnread = (int) ($rooms[0]['unread'] ?? 0);
        $totalRooms = (int) ($rooms[0]['total'] ?? 0);
        $recentActivity = [];
        /** @var array<string, mixed> $room */
        foreach ($rooms as $key => $room) {
            unset($rooms[$key]['total'], $rooms[$key]['unread']);
            $recentActivity[] = [
                'type' => 'chat.room',
                'id' => (string) $room['id'],
                'title' => (string) $room['title'] !== '' ? (string) $room['title']
                    : $context->label('chat.room.' . (string) $room['roomType']),
                'module' => 'chat',
                'occurredAt' => (string) $room['lastActivityAt'],
                'route' => '/chat/' . (string) $room['id'],
            ];
        }

        return [
            'summary' => [
                'unreadChatMessages' => $totalUnread,
                'chatRooms' => $totalRooms,
            ],
            'widgets' => [[
                'id' => 'chat.unread',
                'module' => 'chat',
                'title' => $context->label('workspace.dashboard.conversations'),
                'data' => [
                    'unreadCount' => $totalUnread,
                    'rooms' => $rooms,
                ],
            ]],
            'quickActions' => [[
                'key' => 'chat.open',
                'label' => $context->label('workspace.dashboard.messages'),
                'route' => '/chat',
                'module' => 'chat',
            ]],
            'recentActivity' => $recentActivity,
        ];
    }
}
