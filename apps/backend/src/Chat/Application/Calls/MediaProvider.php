<?php

declare(strict_types=1);

namespace App\Chat\Application\Calls;

/** Call IDs and opaque participant IDs are allocated by Chat. Media never grants room membership. */
interface MediaProvider
{
    public function open(string $callId, int $capacity): void;

    /** @return array{provider: string, endpoint: string, token: string} */
    public function credentials(string $callId, string $mediaId, bool $canPublishCamera): array;

    /** @return list<string> Connected media identities, including any unexpected identities. */
    public function participants(string $callId): array;

    public function remove(string $callId, string $mediaId): void;

    public function close(string $callId): void;
}
