<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ChatMessagePrivacy
{
    public function __construct(
        private ConnectionInterface $db,
        private NotificationsService $notifications,
        private RealtimeService $realtime,
    ) {}

    /**
     * @param list<array{id:string,room:string}> $messages
     * @return array{events:array<string,int>,previews:array<string,int>}
     */
    public function copyCounts(string $organizationId, array $messages): array
    {
        return [
            'events' => $this->realtime->chatMessageCopyCounts($organizationId, $messages),
            'previews' => $this->notifications->messagePreviewCounts($organizationId, $messages),
        ];
    }

    /** The caller has authorized deletion for everyone and locked the message. */
    public function clearDeletedText(string $org, string $room, string $id): void
    {
        $this->db->createCommand(
            'DELETE FROM chat.message_edits WHERE message_id = CAST(:mid AS uuid)',
            [':mid' => $id],
        )->execute();
        $this->notifications->clearMessagePreview($org, $room, $id);
        $this->realtime->redactChatMessage($org, $room, $id);
    }

    public function eraseAuthor(string $subject): void
    {
        $params = [':subject' => $subject];
        // A forward may carry a new comment. Remove only an exact copy linked to a source version.
        $rows = $this->db->createCommand(<<<'SQL'
            WITH RECURSIVE originals(id, body) AS (
                SELECT id, body FROM chat.messages WHERE sender_person_id = :subject
                UNION SELECT message_id, previous_body FROM chat.message_edits WHERE editor_person_id = :subject
                UNION SELECT message_id, new_body FROM chat.message_edits WHERE editor_person_id = :subject
            ), copies(id, body) AS (
                SELECT id, body FROM originals
                UNION
                SELECT f.id, f.body FROM chat.messages f JOIN copies c
                  ON f.forwarded_from_message_id = c.id AND f.body = c.body
            )
            UPDATE chat.messages m
            SET body = NULL,
                deleted_at = CASE WHEN sender_person_id = :subject OR media_asset_id IS NULL
                                  THEN coalesce(deleted_at, now()) ELSE deleted_at END,
                deleted_for_all = deleted_for_all OR sender_person_id = :subject OR media_asset_id IS NULL,
                sender_account_id = CASE WHEN sender_person_id = :subject THEN NULL ELSE sender_account_id END,
                client_key = CASE WHEN sender_person_id = :subject THEN NULL ELSE client_key END,
                metadata = CASE WHEN sender_person_id = :subject THEN '{}'::jsonb ELSE metadata END,
                media_asset_id = CASE WHEN sender_person_id = :subject THEN NULL ELSE media_asset_id END,
                reply_to_id = CASE WHEN sender_person_id = :subject THEN NULL ELSE reply_to_id END,
                forwarded_from_message_id = NULL, forwarded_from_room_id = NULL,
                sender_person_id = CASE WHEN sender_person_id = :subject THEN NULL ELSE sender_person_id END,
                updated_at = now()
            WHERE m.id IN (SELECT id FROM copies)
            RETURNING id, organization_id, room_id, deleted_for_all, sender_person_id IS NULL AS anonymous
            SQL, $params)->queryAll();
        $this->db->createCommand('DELETE FROM chat.message_edits WHERE editor_person_id = :subject', $params)->execute();
        $this->db->createCommand('UPDATE chat.messages SET pinned_by_person_id = NULL WHERE pinned_by_person_id = :subject', $params)->execute();
        $this->invalidate($rows, false);
    }

    public function detachAsset(string $organizationId, string $assetId): void
    {
        $rows = $this->db->createCommand(<<<'SQL'
            UPDATE chat.messages
            SET media_asset_id = NULL,
                metadata = metadata - ARRAY['media', 'mediaAssetId', 'fileName', 'filename', 'mime', 'attachment'],
                kind = CASE WHEN body IS NOT NULL THEN 'text' ELSE kind END,
                deleted_at = CASE WHEN body IS NULL THEN coalesce(deleted_at, now()) ELSE deleted_at END,
                deleted_for_all = deleted_for_all OR body IS NULL, updated_at = now()
            WHERE organization_id = :org AND media_asset_id = :asset
            RETURNING id, organization_id, room_id, deleted_for_all, false AS anonymous
            SQL, [':org' => $organizationId, ':asset' => $assetId])->queryAll();
        $this->invalidate($rows, true);
    }

    /** @param array<array-key, array<array-key, mixed>> $rows */
    private function invalidate(array $rows, bool $attachment): void
    {
        foreach ($rows as $row) {
            $org = (string) $row['organization_id'];
            $room = (string) $row['room_id'];
            $id = (string) $row['id'];
            $this->notifications->clearMessagePreview($org, $room, $id);
            $this->realtime->redactChatMessage($org, $room, $id);
            if ($row['deleted_for_all']) {
                $this->db->createCommand(
                    'UPDATE chat.rooms SET pinned_message_id = NULL WHERE id = :room AND pinned_message_id = :message',
                    [':room' => $room, ':message' => $id],
                )->execute();
            }
            $this->realtime->publish(
                organizationId: $org,
                channel: 'room:' . $room,
                eventType: $row['deleted_for_all'] ? 'chat.message.deleted' : 'chat.message.updated',
                payload: ['roomId' => $room, 'messageId' => $id, 'mode' => 'for_all',
                    'authorErased' => (bool) $row['anonymous'], 'bodyErased' => !$attachment,
                    'attachmentErased' => $attachment],
                aggregateType: 'chat_message',
                aggregateId: $id,
            );
        }
    }
}
