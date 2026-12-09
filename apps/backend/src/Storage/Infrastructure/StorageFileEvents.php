<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure;

use App\Realtime\Application\RealtimeService;

final class StorageFileEvents
{
    public static function changed(
        ?RealtimeService $realtime,
        string $organizationId,
        string $fileId,
        mixed $recipient,
        ?string $actorAccountId,
    ): void {
        if (!is_string($recipient) || $recipient === '') {
            return;
        }
        $realtime?->publish(
            organizationId: $organizationId,
            channel: 'user:' . $recipient,
            eventType: 'storage.file.changed',
            payload: ['fileId' => $fileId],
            actorAccountId: $actorAccountId,
            targetPersonIds: [$recipient],
            aggregateType: 'storage.file',
            aggregateId: $fileId,
        );
    }
}
