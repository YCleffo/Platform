<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Validates and normalizes a send-message request.
 *
 * Resolves forwarded, media and reply references so {@see ChatMessageService::persistMessage()}
 * can keep its transaction focused on locking, idempotency, insertion and event publication.
 * This is the only place a message payload is normalized, so validation stays consistent.
 */
final readonly class ChatMessageComposer
{
    public function __construct(
        private ConnectionInterface $db,
        private ChatAccess $access,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     personId: string,
     *     orgId: string,
     *     rid: string,
     *     kind: string,
     *     body: ?string,
     *     clientKey: ?string,
     *     mediaAssetId: ?string,
     *     replyToId: ?string,
     *     forwardedMsgId: ?string,
     *     forwardedRoomId: ?string,
     *     metadata: array<array-key, mixed>
     * }
     */
    public function compose(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $member = $this->access->assertRoomMember($identity, $orgId, $rid);

        if (!$member['canWrite']) {
            throw new HttpError(403, 'room_read_only');
        }

        $rawKind = $input['kind'] ?? null;
        $kind = is_string($rawKind) && trim($rawKind) !== '' ? trim($rawKind) : 'text';
        $allowedKinds = ['text', 'voice', 'video_note', 'video', 'audio', 'image', 'file', 'activity_card', 'assessment_card', 'homework_card', 'poll', 'system'];
        if (!in_array($kind, $allowedKinds, true)) {
            throw new HttpError(422, 'invalid_message_kind');
        }

        $rawBody = $input['body'] ?? null;
        $body = is_string($rawBody) ? trim($rawBody) : null;
        if ($body === '') {
            $body = null;
        }
        $rawMediaId = $input['mediaAssetId'] ?? null;
        $mediaAssetId = is_string($rawMediaId) && $rawMediaId !== ''
            ? RealtimeService::assertUuid($rawMediaId, 'mediaAssetId') : null;
        $rawReplyId = $input['replyToId'] ?? null;
        $replyToId = is_string($rawReplyId) && $rawReplyId !== ''
            ? RealtimeService::assertUuid($rawReplyId, 'replyToId') : null;
        $rawFwdId = $input['forwardedFromMessageId'] ?? null;
        $forwardedMsgId = is_string($rawFwdId) && $rawFwdId !== ''
            ? RealtimeService::assertUuid($rawFwdId, 'forwardedFromMessageId') : null;
        $rawCk = $input['clientKey'] ?? null;
        $clientKey = is_string($rawCk) && trim($rawCk) !== ''
            ? mb_substr(trim($rawCk), 0, 128) : null;

        $rawMetadata = $input['metadata'] ?? null;
        /** @var array<string, mixed> $metadata */
        $metadata = is_array($rawMetadata) ? $rawMetadata : [];
        unset($metadata['playbackUrl'], $metadata['streamUrl'], $metadata['url'], $metadata['clientKey']);
        if ($metadata !== [] && (array_is_list($metadata) || strlen(json_encode($metadata, JSON_THROW_ON_ERROR)) > 16384)) {
            throw new HttpError(422, 'invalid_message_metadata');
        }

        $forwardedMediaId = null;
        if ($forwardedMsgId !== null) {
            $src = $this->db->createCommand(
                'SELECT m.id::text, m.room_id::text AS "roomId", m.body, m.kind, m.media_asset_id::text AS "mediaAssetId",
                        m.metadata::text AS "metadataJson"
                 FROM chat.visible_messages m
                 JOIN chat.active_members srcm ON srcm.room_id = m.room_id AND srcm.person_id = CAST(:person AS uuid) AND srcm.left_at IS NULL
                 WHERE m.id = CAST(:id AS uuid) AND m.organization_id = CAST(:org AS uuid) AND m.deleted_at IS NULL
                   AND NOT EXISTS (SELECT 1 FROM chat.message_deletions d WHERE d.message_id = m.id AND d.person_id = CAST(:person AS uuid))',
                [':id' => $forwardedMsgId, ':org' => $orgId, ':person' => $personId],
            )->queryOne();
            if (!is_array($src) || !$this->access->visibility->allows($identity->accountId, $personId, $orgId, (string) $src['roomId'])) {
                throw new HttpError(404, 'forwarded_message_not_found');
            }
            $rawSrcBody = $src['body'] ?? null;
            if ($body === null && is_string($rawSrcBody) && $rawSrcBody !== '') {
                $body = $rawSrcBody;
            }
            $rawForwardedMediaId = $src['mediaAssetId'] ?? null;
            $forwardedMediaId = is_string($rawForwardedMediaId) ? $rawForwardedMediaId : null;
            if ($mediaAssetId === null && $forwardedMediaId !== null) {
                $mediaAssetId = $forwardedMediaId;
                $kind = (string) ($src['kind'] ?? $kind);
            }
            $forwardedRoomId = (string) $src['roomId'];
        } else {
            $forwardedRoomId = null;
        }

        $cardKinds = ['activity_card', 'assessment_card', 'homework_card', 'poll', 'system'];
        if ($body === null && $mediaAssetId === null && !in_array($kind, $cardKinds, true)) {
            throw new HttpError(422, 'empty_message');
        }
        $bodyText = is_string($body) ? $body : null;
        if ($bodyText !== null && mb_strlen($bodyText) > 10000) {
            throw new HttpError(422, 'message_too_long');
        }
        $body = $bodyText;

        if ($mediaAssetId !== null && $mediaAssetId !== $forwardedMediaId) {
            $mediaValid = $this->db->createCommand(
                "SELECT 1 FROM media.assets
                 WHERE id = CAST(:mId AS uuid)
                   AND organization_id = CAST(:org AS uuid)
                   AND owner_person_id = CAST(:person AS uuid)
                   AND status = 'READY'",
                [':mId' => $mediaAssetId, ':org' => $orgId, ':person' => $personId],
            )->queryScalar();
            if ($mediaValid === false) {
                throw new HttpError(403, 'media_asset_unavailable');
            }
        }

        if ($replyToId !== null) {
            $replyExists = $this->db->createCommand(
                'SELECT 1 FROM chat.visible_messages m WHERE m.id = CAST(:id AS uuid) AND m.room_id = CAST(:room AS uuid)
                   AND m.deleted_at IS NULL AND NOT EXISTS (
                     SELECT 1 FROM chat.message_deletions d WHERE d.message_id = m.id AND d.person_id = CAST(:person AS uuid)
                   )',
                [':id' => $replyToId, ':room' => $rid, ':person' => $personId],
            )->queryScalar();
            if ($replyExists === false) {
                throw new HttpError(404, 'reply_target_not_found');
            }
        }

        return [
            'personId' => $personId,
            'orgId' => $orgId,
            'rid' => $rid,
            'kind' => $kind,
            'body' => $body,
            'clientKey' => $clientKey,
            'mediaAssetId' => $mediaAssetId,
            'replyToId' => $replyToId,
            'forwardedMsgId' => $forwardedMsgId,
            'forwardedRoomId' => $forwardedRoomId,
            'metadata' => $metadata,
        ];
    }
}
