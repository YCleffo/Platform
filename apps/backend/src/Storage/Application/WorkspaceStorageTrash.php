<?php

declare(strict_types=1);

namespace App\Storage\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;

interface WorkspaceStorageTrash
{
    public function trashStorageFile(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $spaceId,
        string $path,
        ?string $liveFileId,
        ?string $requestedFileId,
    ): ?string;

    /** @return array{trashId:string,fileId:string}|null */
    public function storageTombstone(string $organizationId, string $spaceId, string $path): ?array;
}
