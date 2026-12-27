<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Chat\Application\ChatMediaLookup;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Media\Application\MediaAccessAuthorizer;
use App\Media\Application\MediaScope;
use App\Media\Application\MediaService;
use App\Media\Domain\MediaStatus;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ChatMediaAdapter implements ChatMediaLookup
{
    /** @param \Closure(): MediaAccessAuthorizer $access */
    public function __construct(
        private ConnectionInterface $db,
        private MediaService $media,
        private \Closure $access,
    ) {}

    public function canAttach(AuthenticatedIdentity $identity, string $organization, string $asset): bool
    {
        return $this->media->ownedUploadStatus(new MediaScope($organization, $identity), $asset) === MediaStatus::Ready;
    }

    public function attachments(AuthenticatedIdentity $identity, string $organization, array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }
        /** @var list<array<string,mixed>> $assets */
        $assets = $this->db->createCommand(
            'SELECT id::text, kind, original_name AS name, COALESCE(verified_mime, original_mime) AS mime,
                    size_bytes, duration_seconds, status, media_state, storage_key::text AS "storageKey",
                    organization_id::text AS "organizationId", owner_person_id::text AS "ownerPersonId"
             FROM media.assets
             WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[]))
               AND deleted_at IS NULL AND status = :ready',
            [':org' => $organization, ':ids' => '{' . implode(',', $assetIds) . '}', ':ready' => MediaStatus::Ready->value],
        )->queryAll();
        $allowed = $this->media->readableIds(new MediaScope($organization, $identity), $assets, ($this->access)());
        $attachments = [];
        foreach ($assets as $row) {
            $id = (string) $row['id'];
            if (isset($allowed[$id])) {
                $attachments[$id] = [
                    'id' => $id, 'kind' => $row['kind'], 'name' => $row['name'], 'mime' => $row['mime'],
                    'size' => (int) $row['size_bytes'],
                    'duration' => $row['duration_seconds'] === null ? null : (float) $row['duration_seconds'],
                    'status' => $row['status'], 'mediaState' => $row['media_state'],
                ];
            }
        }
        return $attachments;
    }
}
