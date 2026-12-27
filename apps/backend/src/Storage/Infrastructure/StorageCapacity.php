<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure;

use App\PlatformRuntime\InstallationAccess;
use App\Storage\Application\StorageBudget;
use App\Storage\Application\StorageUsageContributor;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Query\QueryInterface;

final readonly class StorageCapacity implements StorageBudget
{
    /** @param list<StorageUsageContributor> $contributors */
    public function __construct(
        private ConnectionInterface $db,
        private InstallationAccess $installation,
        private array $contributors,
    ) {}

    public function assertGrowth(int $bytes): void
    {
        $this->installation->assertGrowth('storage_bytes', $bytes, $this->usedBytes(...));
    }

    public function assertPublication(string $storageKey, int $bytes): void
    {
        $this->installation->assertGrowth(
            'storage_bytes',
            fn(): int => $bytes - $this->objectBytes($storageKey),
            $this->usedBytes(...),
        );
    }

    public function assertRestoration(QueryInterface $objects): void
    {
        $this->installation->assertGrowth('storage_bytes', fn(): int => (int) (new Query($this->db))
            ->from(['restored' => $this->uniqueObjects($objects)])
            ->leftJoin(['charged' => $this->uniqueObjects($this->objects())], 'charged.object_key = restored.object_key')
            ->sum('GREATEST(restored.bytes - COALESCE(charged.bytes, 0), 0)'), $this->usedBytes(...));
    }

    public function assertVersion(string $fileId, int $bytes, string $storageKey): void
    {
        $this->installation->assertGrowth('storage_bytes', function () use ($fileId, $bytes, $storageKey): int {
            $delta = max(0, $bytes - $this->objectBytes($storageKey));
            return $delta - $this->releasableBytes($fileId, $storageKey);
        }, $this->usedBytes(...));
    }

    /** @param array<array-key, mixed>|null $current */
    public function reserveVersion(?array $current, int $size): int
    {
        if ($current === null) {
            $this->assertGrowth($size);
            return $size;
        }

        $reserved = max(0, $size - (int) $current['sizeBytes']);
        $this->installation->assertGrowth('storage_bytes', function () use (&$reserved, $size, $current): int {
            $reserved = max(0, $size - $this->releasableBytes((string) $current['id']));
            return $reserved;
        }, $this->usedBytes(...));
        return $reserved;
    }

    private function releasableBytes(string $fileId, ?string $replacementKey = null): int
    {
        $current = $this->db->createCommand(
            'SELECT v.storage_key::text, v.size_bytes FROM storage.files f JOIN storage.versions v ON v.id=f.current_version_id
             WHERE f.id=CAST(:id AS uuid) AND f.deleted_at IS NULL',
            [':id' => $fileId],
        )->queryOne();
        if (!is_array($current) || $current['storage_key'] === $replacementKey) {
            return 0;
        }
        // Replacing the last reference releases the old bytes. Other owners may retain the same object.
        $retained = $this->objectBytes((string) $current['storage_key'], $fileId);
        return max(0, (int) $current['size_bytes'] - $retained);
    }

    public function usedBytes(): int
    {
        return (int) (new Query($this->db))->from(['originals' => $this->uniqueObjects($this->objects())])->sum('bytes');
    }

    private function uniqueObjects(QueryInterface $objects): Query
    {
        return (new Query($this->db))
            ->select(['object_key', 'bytes' => 'MAX(bytes)'])
            ->from(['objects' => $objects])
            ->groupBy('object_key');
    }

    private function objectBytes(string $storageKey, ?string $exceptFile = null): int
    {
        return (int) (new Query($this->db))
            ->from(['objects' => $this->objects($exceptFile)])
            ->where(['object_key' => $storageKey])
            ->max('bytes');
    }

    private function objects(?string $exceptFile = null): Query
    {
        $objects = (new Query($this->db))
            ->select(['object_key' => 'v.storage_key', 'bytes' => 'v.size_bytes'])
            ->from(['f' => 'storage.files'])
            ->innerJoin(['v' => 'storage.versions'], 'v.id = f.current_version_id')
            ->where('f.deleted_at IS NULL');
        if ($exceptFile !== null) {
            $objects->andWhere(['<>', 'f.id', $exceptFile]);
        }
        $objects->union((new Query($this->db))
            ->select(['object_key' => 'final_storage_key', 'bytes' => 'reserved_bytes'])
            ->from('storage.transfers')
            ->where("direction = 'upload' AND status IN ('pending','uploading','verifying')
                    AND expires_at > statement_timestamp()"), true);
        foreach ($this->contributors as $contributor) {
            $projection = $contributor->storageObjects();
            if ($projection !== null) {
                $objects->union($projection, true);
            }
        }
        return $objects;
    }
}
