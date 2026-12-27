<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Education\Application\EducationFileTransfers;
use App\Education\Application\EducationService;
use App\Education\Application\Scope;
use App\Education\Application\StoredFile;
use App\Media\Application\MediaScope;
use App\Media\Application\MediaService;
use App\PlatformRuntime\PlanLimitExceeded;
use App\Storage\Infrastructure\StorageCapacity;

require_once __DIR__ . '/ManagedInstallationFixture.php';

final class ManagedStorageCapacityTest extends ManagedInstallationFixture
{
    public function testSignedLimitCoversDriveAndEducationAsOneBudget(): void
    {
        [$org, $person, $account] = $this->admin();
        $scope = new Scope($org, $account, $person, 'en-US', 'UTC');
        $drive = new MediaScope($org, $scope->identity());
        $media = $this->container->get(MediaService::class);
        $capacity = $this->container->get(StorageCapacity::class);
        $baseline = $capacity->usedBytes();
        $this->applyEntitlements(['limit.storage_bytes' => $baseline + 12]);
        $media->reserveUpload($drive, 'image', 'photo.png', 'image/png', 7, str_repeat('a', 64));
        $hash = hash('sha256', 'hello');
        $upload = $this->container->get(EducationFileTransfers::class)->start($scope, 'file', null, [
            'name' => 'file.txt', 'sizeBytes' => 5, 'sha256' => $hash,
        ]);
        self::assertSame($baseline + 12, $capacity->usedBytes());
        $key = (string) $this->db->createCommand(
            'SELECT final_key::text FROM education.file_transfers WHERE id=:id::uuid',
            [':id' => $upload['id']],
        )->queryScalar();
        $this->container->get(EducationService::class)->uploadStored(
            $scope,
            new StoredFile($key, 'file.txt', 'text/plain', 5, $hash),
            null,
            false,
        );
        self::assertSame($baseline + 12, $capacity->usedBytes());
        $reserve = fn() => $media->reserveUpload($drive, 'image', 'other.png', 'image/png', 1, str_repeat('b', 64));
        try {
            $reserve();
            self::fail('Drive exceeded the remaining storage allowance.');
        } catch (PlanLimitExceeded $error) {
            self::assertSame('Plan limit reached.', $error->getMessage());
        }
        self::assertSame($baseline + 12, $capacity->usedBytes());
        $this->applyEntitlements(['limit.storage_bytes' => $baseline + 13]);
        $reserve();
        self::assertSame($baseline + 13, $capacity->usedBytes());
    }
}
