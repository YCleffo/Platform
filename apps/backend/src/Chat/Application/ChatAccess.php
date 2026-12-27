<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Account\Application\GetAccount;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\Organization;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Shared Chat guard and read helpers.
 *
 * This is the single place where chat tenancy (active organization membership), chat
 * permissions, room membership, context binding and active organization member checks
 * are enforced. Every Chat application service calls these methods exactly once per
 * operation so access rules cannot diverge between services.
 */
final readonly class ChatAccess
{
    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        private GetAccount $accounts,
        public ChatRoomVisibility $visibility,
    ) {}

    public function assertPermission(AuthenticatedIdentity $identity, string $permission): string
    {
        if (!$this->visibility->enabled()) {
            throw new HttpError(404, 'module_unavailable');
        }
        $personId = $identity->personId;
        if ($personId === null || $personId === '' || $this->accounts->activePersonId($identity->accountId) !== $personId
            || !$this->permissions->hasPermission($identity->accountId, $permission)) {
            throw new HttpError(403, 'access_denied');
        }
        return $personId;
    }

    public function assertAccess(AuthenticatedIdentity $identity, string $organizationId, string $permission): string
    {
        $personId = $this->assertPermission($identity, $permission);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        if (!$this->organizations->activeMember($personId, $orgId)) {
            throw new HttpError(403, 'organization_access_denied');
        }
        return $personId;
    }

    /** @return list<Organization> */
    public function organizationMemberships(string $personId): array
    {
        return $this->organizations->listFor($personId);
    }

    /** Serialize room mutations with membership changes. The caller owns the transaction. */
    public function lockRoom(string $organizationId, string $roomId): string
    {
        $type = $this->db->createCommand(
            'SELECT room_type FROM chat.rooms WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid) FOR UPDATE',
            [':room' => $roomId, ':org' => $organizationId],
        )->queryScalar();
        if (!is_string($type)) {
            throw new HttpError(404, 'room_not_found');
        }
        return $type;
    }

    /** @return array{role: string, canWrite: bool} */
    public function assertRoomMember(AuthenticatedIdentity $identity, string $organizationId, string $roomId): array
    {
        if ($identity->personId === null || !$this->visibility->allows($identity->accountId, $identity->personId, $organizationId, $roomId)) {
            throw new HttpError(404, 'room_not_found');
        }
        return $this->memberState($organizationId, $roomId, $identity->personId);
    }

    public function assertCanWrite(AuthenticatedIdentity $identity, string $organizationId, string $roomId): void
    {
        if (!$this->assertRoomMember($identity, $organizationId, $roomId)['canWrite']) {
            throw new HttpError(403, 'room_read_only');
        }
    }

    /** @return array{role: string, canWrite: bool} */
    public function memberState(string $organizationId, string $roomId, string $personId): array
    {
        $row = $this->db->createCommand(
            'SELECT role, can_write AS "canWrite" FROM chat.active_members
             WHERE room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
               AND person_id = CAST(:person AS uuid) AND left_at IS NULL',
            [':room' => $roomId, ':org' => $organizationId, ':person' => $personId],
        )->queryOne();
        if (!is_array($row)) {
            throw new HttpError(404, 'room_not_found');
        }
        return ['role' => (string) $row['role'], 'canWrite' => (bool) $row['canWrite']];
    }

    /** @return array<string, mixed> */
    public function roomContext(string $org, string $room): array
    {
        $context = $this->db->createCommand(
            'SELECT context_type AS "contextType", context_id::text AS "contextId" FROM chat.rooms
             WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
            [':room' => $room, ':org' => $org],
        )->queryOne();
        return is_array($context) ? $context : [];
    }

    public function assertContext(array $room, array $context): void
    {
        if ((isset($context['contextType']) || isset($context['contextId']))
            && (($room['contextType'] ?? null) !== ($context['contextType'] ?? null)
                || ($room['contextId'] ?? null) !== ($context['contextId'] ?? null))) {
            throw new HttpError(404, 'room_not_found');
        }
    }

    /** @return array<string, mixed> */
    public function fetchSingleMessage(string $orgId, string $roomId, string $personId, string $messageId): array
    {
        $row = $this->db->createCommand(
            'SELECT
                m.id::text, m.room_id::text AS "roomId", m.seq, m.client_key AS "clientKey",
                m.sender_person_id::text AS "senderPersonId",
                COALESCE(sp.public_name, \'\') AS "senderName",
                CASE WHEN m.deleted_at IS NOT NULL THEN NULL ELSE m.body END AS body,
                m.kind, m.media_asset_id::text AS "mediaAssetId",
                m.reply_to_id::text AS "replyToId",
                m.forwarded_from_message_id::text AS "forwardedFromMessageId",
                m.forwarded_from_room_id::text AS "forwardedFromRoomId",
                m.metadata::text AS "metadataJson",
                m.edited_at::text AS "editedAt", m.deleted_at::text AS "deletedAt",
                m.deleted_for_all AS "deletedForAll", m.pinned_at::text AS "pinnedAt",
                m.created_at::text AS "createdAt",
                ma.kind AS "mediaKind", ma.original_name AS "mediaName",
                COALESCE(ma.verified_mime, ma.original_mime) AS "mediaMime",
                ma.size_bytes AS "mediaSize", ma.duration_seconds AS "mediaDuration", ma.status AS "mediaStatus", ma.media_state AS "mediaState",
                rm.body AS "replyBody", rm.sender_person_id::text AS "replySenderPersonId",
                false AS "isReadByPeer"
             FROM chat.visible_messages m
             LEFT JOIN core.persons sp ON sp.id = m.sender_person_id
             LEFT JOIN media.assets ma ON ma.id = m.media_asset_id
             LEFT JOIN chat.visible_messages rm ON rm.id = m.reply_to_id
                AND rm.room_id = m.room_id AND rm.organization_id = m.organization_id AND rm.deleted_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM chat.message_deletions d WHERE d.message_id = rm.id AND d.person_id = CAST(:person AS uuid))
             WHERE m.id = CAST(:id AS uuid) AND m.room_id = CAST(:room AS uuid) AND m.organization_id = CAST(:org AS uuid)',
            [':id' => $messageId, ':room' => $roomId, ':org' => $orgId, ':person' => $personId],
        )->queryOne();

        if (!is_array($row)) {
            throw new HttpError(404, 'message_not_found');
        }
        return $this->formatMessageRow($row, []);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array{emoji: string, count: int, reacted: bool}> $reactions
     * @return array<string, mixed>
     */
    public function formatMessageRow(array $row, array $reactions): array
    {
        $row['reactions'] = $reactions;
        if (($row['deletedAt'] ?? null) !== null) {
            $row['body'] = null;
            $row['mediaAssetId'] = null;
            $row['metadataJson'] = '{}';
            $row['replyToId'] = null;
        }
        $mediaAssetId = $row['mediaAssetId'] ?? null;
        if ($mediaAssetId !== null && ($row['deletedAt'] ?? null) === null) {
            $row['media'] = [
                'id' => $mediaAssetId,
                'kind' => $row['mediaKind'] ?? ($row['kind'] ?? ''),
                'name' => $row['mediaName'] ?? '',
                'mime' => $row['mediaMime'] ?? '',
                'size' => (int) ($row['mediaSize'] ?? 0),
                'duration' => isset($row['mediaDuration']) && $row['mediaDuration'] !== null ? (float) $row['mediaDuration'] : null,
                'status' => $row['mediaStatus'] ?? 'READY',
                'mediaState' => $row['mediaState'] ?? 'NONE',
            ];
        } else {
            $row['media'] = null;
        }
        $replyToId = $row['replyToId'] ?? null;
        if ($replyToId !== null && ($row['replySenderPersonId'] ?? null) !== null) {
            $row['replyTo'] = [
                'id' => $replyToId,
                'body' => $row['replyBody'] ?? null,
                'senderPersonId' => $row['replySenderPersonId'] ?? null,
            ];
        } else {
            $row['replyTo'] = null;
        }
        $meta = json_decode((string) ($row['metadataJson'] ?? '{}'), true);
        $row['metadata'] = is_array($meta) ? $meta : [];
        unset(
            $row['metadataJson'],
            $row['mediaKind'],
            $row['mediaName'],
            $row['mediaMime'],
            $row['mediaSize'],
            $row['mediaDuration'],
            $row['mediaStatus'],
            $row['replyBody'],
            $row['replySenderPersonId'],
        );
        return $row;
    }
}
