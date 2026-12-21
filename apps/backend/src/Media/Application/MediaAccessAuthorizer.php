<?php

declare(strict_types=1);

namespace App\Media\Application;

/**
 * Domain access control adapter for non-owner media asset reads/playback.
 */
interface MediaAccessAuthorizer
{
    /**
     * @param array<string,string> $assets Storage key by media asset ID in the requested organization.
     * @return array<string,true> Readable media asset IDs.
     */
    public function readableAssets(MediaScope $scope, array $assets): array;
}
