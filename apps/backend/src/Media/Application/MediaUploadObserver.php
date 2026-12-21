<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Media\Domain\MediaStatus;

/** Invoked inside the transaction that finalizes a media upload. */
interface MediaUploadObserver
{
    public function settled(string $assetId, string $organizationId, string $accountId, string $personId, MediaStatus $status): void;
}
