<?php

declare(strict_types=1);

namespace App\DeviceManagement\Application;

interface DeviceSyncAccess
{
    /** @param list<array{organizationId:string,studentId:string}> $students */
    public function hasUnclosedSession(array $students): bool;

    /**
     * Lock a confirmed device and its current assignment before locking any storage space.
     * The caller must own the transaction until the manifest operation commits.
     *
     * @return array{sessionId:string,startedAt:string,syncOutStartedAt:?string,rebaseAllowed:bool}|null
     */
    public function lockSession(string $deviceId, string $organizationId, string $studentId): ?array;
}
