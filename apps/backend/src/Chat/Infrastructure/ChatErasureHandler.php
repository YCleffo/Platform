<?php

declare(strict_types=1);

namespace App\Chat\Infrastructure;

use App\Chat\Application\ChatMessagePrivacy;
use App\Chat\Application\ChatRoomVisibility;
use App\Core\Privacy\Application\ErasurePreflight;
use App\Core\Privacy\Application\IdentityErasureGuard;
use App\Core\Privacy\Infrastructure\SubjectErasureHandler;
use App\Notifications\Application\NotificationDeliveryService;
use App\Realtime\Application\RealtimeService;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ChatErasureHandler extends SubjectErasureHandler implements IdentityErasureGuard, ErasurePreflight
{
    public function __construct(
        ConnectionInterface $db,
        ChatRetention $inventory,
        private ChatRoomVisibility $visibility,
        private ChatMessagePrivacy $messages,
        private NotificationDeliveryService $notifications,
        private RealtimeService $realtime,
    ) {
        parent::__construct($db, $inventory);
    }

    public function assertCanEraseIdentity(string $subject, ?string $organization = null): void
    {
        $params = [':subject' => $subject, ':org' => $organization];
        // Room membership and call transitions use this same lock.
        $this->db->createCommand(
            'SELECT r.id FROM chat.rooms r JOIN chat.members m ON m.room_id = r.id
             WHERE m.person_id = :subject AND (CAST(:org AS uuid) IS NULL OR r.organization_id = CAST(:org AS uuid))
             ORDER BY r.id FOR UPDATE OF r, m',
            $params,
        )->queryAll();
        if ($this->requiresOwnershipTransfer($subject, $organization)) {
            throw new DomainException('Chat room ownership must be resolved before erasure.');
        }
    }

    public function erasureBlockers(string $subjectPersonId): array
    {
        return $this->requiresOwnershipTransfer($subjectPersonId, null) ? ['chat.room.sole_owner'] : [];
    }

    private function requiresOwnershipTransfer(string $subject, ?string $organization): bool
    {
        $owned = $this->db->createCommand(
            "SELECT r.id, r.organization_id FROM chat.rooms r JOIN chat.members m ON m.room_id = r.id
             WHERE m.person_id = :subject AND m.role = 'owner' AND m.left_at IS NULL
               AND (CAST(:org AS uuid) IS NULL OR r.organization_id = CAST(:org AS uuid))
               AND r.archived_at IS NULL AND r.room_type <> 'direct'",
            [':subject' => $subject, ':org' => $organization],
        )->queryAll();
        foreach ($owned as $room) {
            if (!$this->visibility->hasOtherOwner((string) $room['organization_id'], (string) $room['id'], $subject)) {
                return true;
            }
        }
        return false;
    }

    protected function erase(string $subject): void
    {
        $this->assertCanEraseIdentity($subject);
        $params = [':subject' => $subject];
        if ($this->db->createCommand(
            "SELECT 1 FROM chat.calls c JOIN chat.call_members m ON m.call_id = c.id
             WHERE c.state <> 'ended' AND m.person_id = :subject LIMIT 1",
            $params,
        )->queryScalar()) {
            throw new DomainException('Chat call still active.');
        }

        $this->messages->eraseAuthor($subject);
        $this->db->createCommand(
            'UPDATE chat.rooms SET created_by_person_id = NULL, created_by_account_id = NULL, client_key = NULL
             WHERE created_by_person_id = :subject',
            $params,
        )->execute();
        /** @var list<string> $calls */
        $calls = $this->db->createCommand(
            "UPDATE chat.calls SET initiator_id = NULL, client_key = NULL
             WHERE initiator_id = :subject AND state = 'ended' RETURNING id::text",
            $params,
        )->queryColumn();
        $this->notifications->eraseChatAuthor($subject, $calls);
        $this->realtime->eraseChatAuthor($subject);
        foreach (['reactions', 'delivery_receipts', 'message_deletions', 'members'] as $table) {
            $this->db->createCommand("DELETE FROM chat.{$table} WHERE person_id = :subject", $params)->execute();
        }
    }
}
