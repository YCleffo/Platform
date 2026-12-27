<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure;

use App\PlatformRuntime\InstallationAccess;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class StorageCapacity
{
    public function __construct(
        private ConnectionInterface $db,
        private InstallationAccess $installation,
    ) {}

    public function assertVersion(string $fileId, int $bytes): void
    {
        $current = $this->db->createCommand(
            'SELECT v.size_bytes FROM storage.files f JOIN storage.versions v ON v.id=f.current_version_id
             WHERE f.id=CAST(:id AS uuid) AND f.deleted_at IS NULL',
            [':id' => $fileId],
        )->queryScalar();

        $this->assertGrowth($bytes - (int) $current);
    }

    public function assertGrowth(int $bytes): void
    {
        $this->installation->assertGrowth('storage_bytes', $bytes, fn(): int => (int) $this->db->createCommand(
            "SELECT (SELECT coalesce(sum(v.size_bytes),0) FROM storage.files f
                     JOIN storage.versions v ON v.id=f.current_version_id WHERE f.deleted_at IS NULL)
                  + (SELECT coalesce(sum(reserved_bytes),0) FROM storage.transfers
                     WHERE direction='upload' AND status IN ('pending','uploading','verifying') AND expires_at>now())",
        )->queryScalar());
    }
}
