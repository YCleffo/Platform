<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Outbox;

use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Privacy\ControlEmailPurpose;
use Doctrine\DBAL\Connection;

abstract readonly class AccountLinkEmailProcessor extends OutboxEmailProcessor
{
    public function __construct(
        Connection $connection,
        protected TokenCodec $tokens,
        EmailTransport $transport,
        protected string $linkUrl,
        string $messageIdDomain,
        string $event,
        ControlEmailPurpose $purpose,
    ) {
        if (!str_starts_with($linkUrl, 'https://') && !str_starts_with($linkUrl, 'http://localhost:')) {
            throw new \InvalidArgumentException('Account link URL must use HTTPS outside localhost.');
        }
        parent::__construct($connection, $transport, $messageIdDomain, [$event => $purpose]);
    }
}
