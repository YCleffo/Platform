<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeEvent;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Chat message application service: history, sending, editing, deletion, reactions,
 * read/delivery cursors, pinning, drafts and search.
 */
final readonly class ChatMessageService
{
    public function __construct(
        private ConnectionInterface $db,
        private ChatAccess $access,
        private RealtimeService $realtime,
        private NotificationsService $notifications,
        private ChatAfterCommit $afterCommit,
        private ChatMessageComposer $composer,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function sendMessage(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        $result = $this->persistMessage($identity, $organizationId, $roomId, $input);
        $this->afterCommit->push($result['events']);
        return $result['message'];
    }

    /**
     * Persists one message and returns it with the Realtime events to push after commit.
     *
     * @internal Used by sendMessage and by ChatRoomService when creating a room with an initial message.
     *
     * @param array<string, mixed> $input
     * @return array{message: array<string, mixed>, events: list<RealtimeEvent>}
     */
    public function persistMessage(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        $composed = $this->composer->compose($identity, $organizationId, $roomId, $input);
        $personId = $composed['personId'];
        $orgId = $composed['orgId'];
        $rid = $composed['rid'];
        $kind = $composed['kind'];
        $body = $composed['body'];
        $clientKey = $composed['clientKey'];
        $mediaAssetId = $composed['mediaAssetId'];
        $forwardedMedia = $composed['forwardedMedia'];
        $replyToId = $composed['replyToId'];
        $forwardedMsgId = $composed['forwardedMsgId'];
        $forwardedRoomId = $composed['forwardedRoomId'];
        $metadata = $composed['metadata'];

        $formatted = null;
        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (
            &$formatted,
            &$publishedEvents,
            $identity,
            $orgId,
            $rid,
            $personId,
            $body,
            $clientKey,
            $kind,
            $mediaAssetId,
            $forwardedMedia,
            $replyToId,
            $forwardedMsgId,
            $forwardedRoomId,
            $metadata,
        ): void {
            $this->access->lockRoom($orgId, $rid);
            $this->access->assertCanWrite($identity, $orgId, $rid);
            if ($clientKey !== null) {
                $existing = $this->db->createCommand(
                    'SELECT id::text FROM chat.messages
                     WHERE room_id = CAST(:room AS uuid) AND sender_person_id = CAST(:person AS uuid) AND client_key = :ck',
                    [':room' => $rid, ':person' => $personId, ':ck' => $clientKey],
                )->queryScalar();
                if (is_string($existing)) {
                    $formatted = $this->access->fetchSingleMessage($orgId, $rid, $identity, $existing);
                    return;
                }
            }

            if ($mediaAssetId !== null) {
                $allowed = $forwardedMedia
                    ? ($this->access->media?->attachments($identity, $orgId, [$mediaAssetId])[$mediaAssetId] ?? null) !== null
                    : $this->access->media?->canAttach($identity, $orgId, $mediaAssetId);
                if (!$allowed) {
                    throw new HttpError(403, 'media_asset_unavailable');
                }
            }

            $inserted = $this->db->createCommand(
                'INSERT INTO chat.messages (
                    room_id, organization_id, sender_person_id, sender_account_id, kind, body,
                    media_asset_id, reply_to_id, forwarded_from_message_id, forwarded_from_room_id,
                    metadata, client_key, created_at
                ) VALUES (
                    CAST(:room AS uuid), CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), :kind, :body,
                    CAST(:media AS uuid), CAST(:reply AS uuid), CAST(:fwdMsg AS uuid), CAST(:fwdRoom AS uuid),
                    CAST(:meta AS jsonb), :ck, clock_timestamp()
                ) RETURNING id::text, seq, created_at::text AS "createdAt"',
                [
                    ':room' => $rid,
                    ':org' => $orgId,
                    ':person' => $personId,
                    ':account' => $identity->accountId,
                    ':kind' => $kind,
                    ':body' => $body,
                    ':media' => $mediaAssetId,
                    ':reply' => $replyToId,
                    ':fwdMsg' => $forwardedMsgId,
                    ':fwdRoom' => $forwardedRoomId,
                    ':meta' => $metadata === [] ? '{}' : json_encode($metadata, JSON_THROW_ON_ERROR),
                    ':ck' => $clientKey,
                ],
            )->queryOne();

            if (!is_array($inserted)) {
                throw new \RuntimeException('Failed to insert chat message.');
            }
            $insertedId = (string) $inserted['id'];

            if ($mediaAssetId === null && $replyToId === null) {
                $senderNameRaw = $this->db->createCommand(
                    "SELECT public_name
                     FROM core.persons WHERE id = CAST(:person AS uuid)",
                    [':person' => $personId],
                )->queryScalar();
                $senderName = is_string($senderNameRaw) ? $senderNameRaw : '';
                $formatted = [
                    'id' => $insertedId,
                    'roomId' => $rid,
                    'clientKey' => $clientKey,
                    'seq' => (int) ($inserted['seq'] ?? 0),
                    'senderPersonId' => $personId,
                    'senderName' => $senderName,
                    'body' => $body,
                    'kind' => $kind,
                    'mediaAssetId' => null,
                    'replyToId' => null,
                    'forwardedFromMessageId' => $forwardedMsgId,
                    'forwardedFromRoomId' => $forwardedRoomId,
                    'editedAt' => null,
                    'deletedAt' => null,
                    'deletedForAll' => false,
                    'pinnedAt' => null,
                    'createdAt' => (string) ($inserted['createdAt'] ?? ''),
                    'isReadByPeer' => false,
                    'reactions' => [],
                    'media' => null,
                    'replyTo' => null,
                    'metadata' => $metadata,
                ];
            } else {
                $formatted = $this->access->fetchSingleMessage($orgId, $rid, $identity, $insertedId);
            }

            $this->db->createCommand(
                'UPDATE chat.members SET draft_text = NULL, draft_reply_to_id = NULL, draft_updated_at = NULL
                 WHERE room_id = CAST(:room AS uuid) AND person_id = CAST(:person AS uuid)
                   AND (draft_text IS NOT NULL OR draft_reply_to_id IS NOT NULL)',
                [':room' => $rid, ':person' => $personId],
            )->execute();

            $roomMeta = $this->db->createCommand(
                'SELECT title AS "roomTitle" FROM chat.rooms
                 WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
                [':room' => $rid, ':org' => $orgId],
            )->queryScalar();
            $roomTitle = is_string($roomMeta) && $roomMeta !== '' ? $roomMeta : 'New message';

            $peerRows = $this->db->createCommand(
                'SELECT person_id::text, muted_until > clock_timestamp() AS muted
                 FROM chat.active_members
                 WHERE room_id = CAST(:room AS uuid)
                   AND organization_id = CAST(:org AS uuid) AND person_id <> CAST(:person AS uuid)',
                [':room' => $rid, ':org' => $orgId, ':person' => $personId],
            )->queryAll();

            $participants = $this->access->visibility->participants($orgId, $rid);
            $peerIds = [];
            $notified = [];
            foreach ($peerRows as $peer) {
                $id = (string) $peer['person_id'];
                if (!isset($participants[$id])) {
                    continue;
                }
                $peerIds[] = $id;
                if (!(bool) $peer['muted']) {
                    $notified[] = $id;
                }
            }

            $eventSpecs = [
                [
                    'organizationId' => $orgId,
                    'channel' => 'room:' . $rid,
                    'eventType' => 'chat.message.created',
                    'payload' => ['roomId' => $rid, 'message' => $formatted],
                    'actorAccountId' => $identity->accountId,
                    'actorPersonId' => $personId,
                    'targetPersonIds' => null,
                    'aggregateType' => 'chat_message',
                    'aggregateId' => $insertedId,
                ],
            ];
            foreach ($peerIds as $peerId) {
                $eventSpecs[] = [
                    'organizationId' => $orgId,
                    'channel' => 'user:' . $peerId,
                    'eventType' => 'chat.room.updated',
                    'payload' => [
                        'roomId' => $rid,

                    ],
                    'actorAccountId' => $identity->accountId,
                    'actorPersonId' => $personId,
                    'targetPersonIds' => [$peerId],
                    'aggregateType' => 'chat_room',
                    'aggregateId' => $rid,
                ];
            }
            $publishedEvents = $this->realtime->publishBatch($eventSpecs);

            if ($notified !== []) {
                $previewText = $body !== null ? mb_substr($body, 0, 140) : '[' . $kind . ']';
                $notifEvents = $this->notifications->notifyRoomMessage($orgId, $notified, $rid, $insertedId, $personId, $roomTitle, $previewText);
                foreach ($notifEvents as $ne) {
                    $publishedEvents[] = $ne;
                }
            }

            // Update room summary last to minimize exclusive row lock hold time on chat.rooms
            $this->db->createCommand(
                'UPDATE chat.rooms SET last_activity_at = now(), last_message_id = CAST(:mid AS uuid), updated_at = now()
                 WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
                [':mid' => $insertedId, ':room' => $rid, ':org' => $orgId],
            )->execute();
        });

        return ['message' => $formatted ?? [], 'events' => $publishedEvents];
    }

    /** @return array<string, mixed> */
    public function editMessage(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $messageId,
        string $newBody,
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $mid = RealtimeService::assertUuid($messageId, 'messageId');
        $trimmed = trim($newBody);
        if ($trimmed === '' || mb_strlen($trimmed) > 10000) {
            throw new HttpError(422, 'invalid_message_body');
        }

        $updated = null;
        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (&$updated, &$publishedEvents, $identity, $orgId, $rid, $mid, $personId, $trimmed): void {
            $this->access->lockRoom($orgId, $rid);
            $this->access->assertCanWrite($identity, $orgId, $rid);
            $existing = $this->db->createCommand(
                'SELECT sender_person_id::text AS "senderPersonId", body, deleted_at
                 FROM chat.visible_messages message
                 WHERE message.id = CAST(:id AS uuid) AND room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
                 FOR UPDATE',
                [':id' => $mid, ':room' => $rid, ':org' => $orgId],
            )->queryOne();

            if (!is_array($existing) || $existing['deleted_at'] !== null) {
                throw new HttpError(404, 'message_not_found');
            }
            if ((string) $existing['senderPersonId'] !== $personId) {
                throw new HttpError(403, 'cannot_edit_foreign_message');
            }

            $this->db->createCommand(
                'INSERT INTO chat.message_edits (message_id, editor_person_id, previous_body, new_body)
                 VALUES (CAST(:mid AS uuid), CAST(:person AS uuid), :prev, :next)',
                [':mid' => $mid, ':person' => $personId, ':prev' => $existing['body'], ':next' => $trimmed],
            )->execute();

            $this->db->createCommand(
                'UPDATE chat.messages SET body = :body, edited_at = now(), updated_at = now()
                 WHERE id = CAST(:mid AS uuid)',
                [':body' => $trimmed, ':mid' => $mid],
            )->execute();

            $updated = $this->access->fetchSingleMessage($orgId, $rid, $identity, $mid);
            $publishedEvents[] = $this->realtime->publish(
                organizationId: $orgId,
                channel: 'room:' . $rid,
                eventType: 'chat.message.updated',
                payload: ['roomId' => $rid, 'message' => $updated],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                aggregateType: 'chat_message',
                aggregateId: $mid,
            );
        });

        $this->afterCommit->push($publishedEvents);
        return $updated ?? [];
    }

    /** @return array{deleted: true, mode: string} */
    public function deleteMessage(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $messageId,
        string $mode = 'for_me',
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $mid = RealtimeService::assertUuid($messageId, 'messageId');
        $deleteMode = $mode === 'for_all' ? 'for_all' : 'for_me';

        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (&$publishedEvents, $identity, $orgId, $rid, $mid, $personId, $deleteMode): void {
            $this->access->lockRoom($orgId, $rid);
            $member = $this->access->assertRoomMember($identity, $orgId, $rid);
            $msg = $this->db->createCommand(
                'SELECT sender_person_id::text AS "senderPersonId" FROM chat.visible_messages message
                 WHERE message.id = CAST(:id AS uuid) AND room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
                [':id' => $mid, ':room' => $rid, ':org' => $orgId],
            )->queryOne();
            if (!is_array($msg)) {
                throw new HttpError(404, 'message_not_found');
            }

            if ($deleteMode === 'for_all') {
                $isModerator = in_array($member['role'], ['owner', 'admin', 'moderator'], true);
                if ((string) $msg['senderPersonId'] !== $personId && !$isModerator) {
                    throw new HttpError(403, 'cannot_delete_for_all');
                }
                $this->db->createCommand(
                    'UPDATE chat.messages SET deleted_at = now(), deleted_for_all = true, body = NULL, updated_at = now()
                     WHERE id = CAST(:mid AS uuid)',
                    [':mid' => $mid],
                )->execute();
                $this->db->createCommand(
                    'DELETE FROM chat.message_edits WHERE message_id = CAST(:mid AS uuid)',
                    [':mid' => $mid],
                )->execute();
                $this->notifications->clearMessagePreview($orgId, $rid, $mid);
                $this->realtime->redactChatMessage($orgId, $rid, $mid);
                $publishedEvents[] = $this->realtime->publish(
                    organizationId: $orgId,
                    channel: 'room:' . $rid,
                    eventType: 'chat.message.deleted',
                    payload: ['roomId' => $rid, 'messageId' => $mid, 'mode' => 'for_all'],
                    actorAccountId: $identity->accountId,
                    actorPersonId: $personId,
                    aggregateType: 'chat_message',
                    aggregateId: $mid,
                );
            } else {
                $this->db->createCommand(
                    'INSERT INTO chat.message_deletions (message_id, person_id) VALUES (CAST(:mid AS uuid), CAST(:person AS uuid))
                     ON CONFLICT (message_id, person_id) DO NOTHING',
                    [':mid' => $mid, ':person' => $personId],
                )->execute();
                $publishedEvents[] = $this->realtime->publish(
                    organizationId: $orgId,
                    channel: 'user:' . $personId,
                    eventType: 'chat.message.deleted',
                    payload: ['roomId' => $rid, 'messageId' => $mid, 'mode' => 'for_me'],
                    actorAccountId: $identity->accountId,
                    actorPersonId: $personId,
                    targetPersonIds: [$personId],
                    aggregateType: 'chat_message',
                    aggregateId: $mid,
                );
            }
        });

        $this->afterCommit->push($publishedEvents);
        return ['deleted' => true, 'mode' => $deleteMode];
    }

    /** @return array{reacted: bool, reactions: list<array{emoji: string, count: int, reacted: bool}>} */
    public function toggleReaction(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $messageId,
        string $emoji,
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $mid = RealtimeService::assertUuid($messageId, 'messageId');
        $cleanEmoji = trim($emoji);
        if ($cleanEmoji === '' || mb_strlen($cleanEmoji) > 16) {
            throw new HttpError(422, 'invalid_emoji');
        }

        $result = ['reacted' => false, 'reactions' => []];
        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (&$result, &$publishedEvents, $identity, $orgId, $rid, $mid, $personId, $cleanEmoji): void {
            $this->access->lockRoom($orgId, $rid);
            $this->access->assertCanWrite($identity, $orgId, $rid);
            $existsMsg = $this->db->createCommand(
                'SELECT 1 FROM chat.visible_messages m
                 WHERE m.id = CAST(:id AS uuid) AND m.room_id = CAST(:room AS uuid) AND m.organization_id = CAST(:org AS uuid)
                   AND m.deleted_at IS NULL AND NOT EXISTS (
                       SELECT 1 FROM chat.message_deletions d WHERE d.message_id = m.id AND d.person_id = CAST(:person AS uuid)
                   )',
                [':id' => $mid, ':room' => $rid, ':org' => $orgId, ':person' => $personId],
            )->queryScalar();
            if ($existsMsg === false) {
                throw new HttpError(404, 'message_not_found');
            }

            $existing = $this->db->createCommand(
                'SELECT id::text FROM chat.reactions WHERE message_id = CAST(:mid AS uuid) AND person_id = CAST(:person AS uuid) AND emoji = :emoji',
                [':mid' => $mid, ':person' => $personId, ':emoji' => $cleanEmoji],
            )->queryScalar();

            if (is_string($existing)) {
                $this->db->createCommand('DELETE FROM chat.reactions WHERE id = CAST(:id AS uuid)', [':id' => $existing])->execute();
                $reacted = false;
            } else {
                $this->db->createCommand(
                    'INSERT INTO chat.reactions (message_id, organization_id, person_id, emoji)
                     VALUES (CAST(:mid AS uuid), CAST(:org AS uuid), CAST(:person AS uuid), :emoji)',
                    [':mid' => $mid, ':org' => $orgId, ':person' => $personId, ':emoji' => $cleanEmoji],
                )->execute();
                $reacted = true;
            }

            $rows = $this->db->createCommand(
                'SELECT emoji, count(*)::int AS count, bool_or(person_id = CAST(:person AS uuid)) AS reacted
                 FROM chat.reactions WHERE message_id = CAST(:mid AS uuid) GROUP BY emoji ORDER BY count DESC, emoji',
                [':mid' => $mid, ':person' => $personId],
            )->queryAll();

            $reactions = array_map(static fn(array $r): array => [
                'emoji' => (string) $r['emoji'],
                'count' => (int) $r['count'],
                'reacted' => (bool) $r['reacted'],
            ], $rows);

            $result = ['reacted' => $reacted, 'reactions' => $reactions];
            $publishedEvents[] = $this->realtime->publish(
                organizationId: $orgId,
                channel: 'room:' . $rid,
                eventType: 'chat.reaction.updated',
                payload: ['roomId' => $rid, 'messageId' => $mid, 'reactions' => $reactions, 'actorPersonId' => $personId],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                aggregateType: 'chat_message',
                aggregateId: $mid,
            );
        });

        $this->afterCommit->push($publishedEvents);
        return $result;
    }

    /** @return array{read: true, lastReadMessageId: ?string} */
    public function markRead(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        ?string $lastSeenMessageId = null,
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $this->access->assertRoomMember($identity, $orgId, $rid);

        $msgId = $lastSeenMessageId !== null && $lastSeenMessageId !== ''
            ? RealtimeService::assertUuid($lastSeenMessageId, 'lastSeenMessageId') : null;

        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (&$publishedEvents, $identity, $orgId, $rid, $personId, &$msgId): void {
            $params = [':room' => $rid, ':org' => $orgId, ':person' => $personId];
            $targetFilter = '';
            if ($msgId !== null) {
                $targetFilter = 'AND m.id = CAST(:message AS uuid)';
                $params[':message'] = $msgId;
            }
            $target = $this->db->createCommand(
                "SELECT m.id::text, m.created_at::text AS \"createdAt\" FROM chat.visible_messages m
                 WHERE m.room_id = CAST(:room AS uuid) AND m.organization_id = CAST(:org AS uuid)
                   AND m.deleted_at IS NULL {$targetFilter}
                   AND NOT EXISTS (
                       SELECT 1 FROM chat.message_deletions d
                       WHERE d.message_id = m.id AND d.person_id = CAST(:person AS uuid)
                   )
                 ORDER BY m.created_at DESC, m.id DESC LIMIT 1",
                $params,
            )->queryOne();
            if (!is_array($target)) {
                if ($msgId !== null) {
                    throw new HttpError(404, 'message_not_found');
                }
                return;
            }
            $msgId = (string) $target['id'];
            $at = (string) $target['createdAt'];
            $advanced = $this->db->createCommand(
                "UPDATE chat.members SET last_read_message_id = CAST(:mid AS uuid), last_read_at = CAST(:at AS timestamptz)
                 WHERE room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
                   AND person_id = CAST(:person AS uuid) AND left_at IS NULL
                   AND (last_read_at IS NULL OR
                       (last_read_at, COALESCE(last_read_message_id, 'ffffffff-ffff-ffff-ffff-ffffffffffff'::uuid))
                       < (CAST(:at AS timestamptz), CAST(:mid AS uuid)))",
                [':room' => $rid, ':org' => $orgId, ':person' => $personId, ':mid' => $msgId, ':at' => $at],
            )->execute();
            if ($advanced === 0) {
                return;
            }

            $invalidation = $this->notifications->markRoomRead($orgId, $personId, $rid, $msgId, $at, $identity->accountId);
            if ($invalidation !== null) {
                $publishedEvents[] = $invalidation;
            }

            $publishedEvents[] = $this->realtime->publish(
                organizationId: $orgId,
                channel: 'room:' . $rid,
                eventType: 'chat.read',
                payload: ['roomId' => $rid, 'personId' => $personId, 'lastReadMessageId' => $msgId, 'lastReadAt' => $at],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                aggregateType: 'chat_room',
                aggregateId: $rid,
            );
        });

        $this->afterCommit->push($publishedEvents);
        return ['read' => true, 'lastReadMessageId' => $msgId];
    }

    /** Records the newest message received by this client using a monotonic per-member cursor. */
    public function acknowledgeDelivery(AuthenticatedIdentity $identity, string $organizationId, string $roomId, string $messageId): array
    {
        $person = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $org = RealtimeService::assertUuid($organizationId, 'organizationId');
        $room = RealtimeService::assertUuid($roomId, 'roomId');
        $message = RealtimeService::assertUuid($messageId, 'messageId');
        $this->access->assertRoomMember($identity, $org, $room);
        $changed = $this->db->createCommand(
            'UPDATE chat.members member
             SET last_delivered_at = m.created_at, last_delivered_message_id = m.id
             FROM chat.visible_messages m
             WHERE m.id = CAST(:message AS uuid) AND m.room_id = CAST(:room AS uuid)
               AND m.organization_id = CAST(:org AS uuid) AND m.deleted_at IS NULL
               AND member.room_id = m.room_id AND member.organization_id = m.organization_id
               AND member.person_id = CAST(:person AS uuid) AND member.left_at IS NULL
               AND NOT EXISTS (
                   SELECT 1 FROM chat.message_deletions d WHERE d.message_id = m.id AND d.person_id = member.person_id
               )
               AND (member.last_delivered_at IS NULL OR
                   (member.last_delivered_at, member.last_delivered_message_id) < (m.created_at, m.id))
             RETURNING m.created_at::text',
            [':message' => $message, ':org' => $org, ':room' => $room, ':person' => $person],
        )->queryScalar();
        if (is_string($changed)) {
            $this->realtime->publish(
                organizationId: $org,
                channel: 'room:' . $room,
                eventType: 'chat.delivered',
                payload: ['roomId' => $room, 'personId' => $person, 'lastDeliveredMessageId' => $message, 'lastDeliveredAt' => $changed],
                actorAccountId: $identity->accountId,
                actorPersonId: $person,
                aggregateType: 'chat_room',
                aggregateId: $room,
            );
        }
        return ['acknowledged' => true];
    }

    /** @return array{roomId: string, pinnedMessageId: ?string, previousPinnedMessageId: ?string} */
    public function pinMessage(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        ?string $messageId,
        ?array $expected = null,
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');

        $mid = $messageId !== null && $messageId !== '' ? RealtimeService::assertUuid($messageId, 'messageId') : null;
        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $previous = $this->db->transaction(function () use (&$publishedEvents, $identity, $orgId, $rid, $personId, $mid, $expected): ?string {
            $room = $this->db->createCommand(
                'SELECT pinned_message_id::text AS pinned FROM chat.rooms
                 WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid) FOR UPDATE',
                [':room' => $rid, ':org' => $orgId],
            )->queryOne();
            $this->access->assertRoomMember($identity, $orgId, $rid);
            if (!is_array($room)) {
                throw new HttpError(404, 'room_not_found');
            }
            $previous = is_string($room['pinned']) ? $room['pinned'] : null;
            if ($expected !== null && $previous !== ($expected['pinnedMessageId'] ?? null)) {
                throw new HttpError(409, 'operation_conflict');
            }
            if ($mid !== null) {
                $exists = $this->db->createCommand(
                    'SELECT 1 FROM chat.visible_messages m WHERE m.id = CAST(:id AS uuid) AND m.room_id = CAST(:room AS uuid)
                       AND m.organization_id = CAST(:org AS uuid) AND m.deleted_at IS NULL
                       AND NOT EXISTS (SELECT 1 FROM chat.message_deletions d
                           WHERE d.message_id = m.id AND d.person_id = CAST(:person AS uuid))',
                    [':id' => $mid, ':room' => $rid, ':org' => $orgId, ':person' => $personId],
                )->queryScalar();
                if ($exists === false) {
                    throw new HttpError(404, 'message_not_found');
                }
            }
            if ($mid === $previous) {
                return $previous;
            }
            if ($previous !== null) {
                $this->db->createCommand(
                    'UPDATE chat.messages SET pinned_at = NULL, pinned_by_person_id = NULL
                     WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid) AND room_id = CAST(:room AS uuid)',
                    [':id' => $previous, ':org' => $orgId, ':room' => $rid],
                )->execute();
            }
            $this->db->createCommand(
                'UPDATE chat.rooms SET pinned_message_id = CAST(:mid AS uuid), updated_at = now()
                 WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
                [':mid' => $mid, ':room' => $rid, ':org' => $orgId],
            )->execute();

            if ($mid !== null) {
                $this->db->createCommand(
                    'UPDATE chat.messages SET pinned_at = now(), pinned_by_person_id = CAST(:person AS uuid)
                     WHERE id = CAST(:mid AS uuid)',
                    [':person' => $personId, ':mid' => $mid],
                )->execute();
            }

            $publishedEvents[] = $this->realtime->publish(
                organizationId: $orgId,
                channel: 'room:' . $rid,
                eventType: 'chat.room.pinned',
                payload: ['roomId' => $rid, 'pinnedMessageId' => $mid],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                aggregateType: 'chat_room',
                aggregateId: $rid,
            );
            return $previous;
        });

        $this->afterCommit->push($publishedEvents);
        return ['roomId' => $rid, 'pinnedMessageId' => $mid, 'previousPinnedMessageId' => $previous];
    }

    /** @param array<string, mixed> $input */
    public function saveDraft(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $this->access->assertRoomMember($identity, $orgId, $rid);

        $text = isset($input['draftText']) && is_string($input['draftText']) ? mb_substr($input['draftText'], 0, 10000) : null;
        if ($text === '') {
            $text = null;
        }
        $replyToId = isset($input['replyToId']) && is_string($input['replyToId']) && $input['replyToId'] !== ''
            ? RealtimeService::assertUuid($input['replyToId'], 'replyToId') : null;

        $this->db->createCommand(
            'UPDATE chat.members SET draft_text = :text, draft_reply_to_id = CAST(:reply AS uuid), draft_updated_at = now()
             WHERE room_id = CAST(:room AS uuid) AND person_id = CAST(:person AS uuid)',
            [':text' => $text, ':reply' => $replyToId, ':room' => $rid, ':person' => $personId],
        )->execute();

        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'chat.draft.updated',
            payload: ['roomId' => $rid, 'draftText' => $text, 'replyToId' => $replyToId],
            actorAccountId: $identity->accountId,
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'chat_room',
            aggregateId: $rid,
        );

        return ['saved' => true, 'draftText' => $text, 'replyToId' => $replyToId];
    }
}
