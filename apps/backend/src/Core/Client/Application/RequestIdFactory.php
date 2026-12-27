<?php

declare(strict_types=1);

namespace App\Core\Client\Application;

use App\Api\Shared\Uuid;

final readonly class RequestIdFactory
{
    public function create(?string $candidate): string
    {
        if ($candidate !== null && Uuid::isValid($candidate)) {
            return strtolower($candidate);
        }

        return \Symfony\Component\Uid\Uuid::v4()->toRfc4122();
    }
}
