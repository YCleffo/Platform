<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Notifications\Application\NotificationMediaLookup;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class NotificationMediaAdapter implements NotificationMediaLookup
{
    public function __construct(private ConnectionInterface $db) {}

    public function ownedNames(string $organizationId, string $personId, string $accountId, array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }
        $rows = $this->db->createCommand(
            "SELECT id::text, original_name
             FROM media.assets
             WHERE organization_id = CAST(:org AS uuid)
               AND owner_person_id = CAST(:person AS uuid)
               AND owner_account_id = CAST(:account AS uuid)
               AND id = ANY(CAST(:ids AS uuid[]))
               AND deleted_at IS NULL AND status <> 'CANCELLED'",
            [
                ':org' => $organizationId,
                ':person' => $personId,
                ':account' => $accountId,
                ':ids' => '{' . implode(',', $assetIds) . '}',
            ],
        )->queryAll();

        $names = [];
        foreach ($rows as $row) {
            $names[(string) $row['id']] = (string) $row['original_name'];
        }
        return $names;
    }
}
