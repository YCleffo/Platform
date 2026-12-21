<?php

declare(strict_types=1);

namespace App\Chat\Infrastructure;

use App\Chat\Application\ChatRoomVisibility;
use App\Media\Application\MediaAccessAuthorizer;
use App\Media\Application\MediaScope;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Authorizes media read/playback if referenced inside any non-deleted Universal Chat message
 * belonging to a room where the actor is an active member, or delegates to an optional domain fallback authorizer.
 */
final readonly class ChatMediaAccessAuthorizer implements MediaAccessAuthorizer
{
    public function __construct(
        private ConnectionInterface $db,
        private ChatRoomVisibility $visibility,
        private ?MediaAccessAuthorizer $fallback = null,
    ) {}

    /**
     * @param array<string,string> $assets Storage key by media asset ID in the requested organization.
     * @return array<string,true> Readable media asset IDs.
     */
    public function readableAssets(MediaScope $scope, array $assets): array
    {
        if ($assets === []) {
            return [];
        }
        $allowed = [];
        if ($scope->identity->personId === $scope->personId) {
            $ids = $this->db->createCommand(
                'SELECT DISTINCT m.media_asset_id::text
                 FROM chat.visible_messages m
                 JOIN chat.active_members mem
                   ON mem.room_id = m.room_id
                  AND mem.organization_id = m.organization_id
                 WHERE m.media_asset_id IN (
                       SELECT jsonb_object_keys(CAST(:assets AS jsonb))::uuid
                  )
                   AND m.organization_id = CAST(:org AS uuid) AND m.room_id = ANY(CAST(:visibleRooms AS uuid[]))
                   AND m.deleted_at IS NULL
                   AND mem.person_id = CAST(:person AS uuid)
                   AND mem.left_at IS NULL
                   AND NOT EXISTS (
                       SELECT 1 FROM chat.message_deletions d
                       WHERE d.message_id = m.id AND d.person_id = mem.person_id
                   )',
                [
                    ':assets' => json_encode($assets, JSON_THROW_ON_ERROR),
                    ':visibleRooms' => $this->visibility->roomList($scope->identity->accountId, $scope->personId, [$scope->organizationId]),
                    ':org' => $scope->organizationId,
                    ':person' => $scope->personId,
                ],
            )->queryColumn();
            foreach ($ids as $id) {
                $allowed[(string) $id] = true;
            }
        }
        $remaining = array_diff_key($assets, $allowed);
        if ($remaining !== [] && $this->fallback !== null) {
            $allowed += $this->fallback->readableAssets($scope, $remaining);
        }
        return $allowed;
    }
}
