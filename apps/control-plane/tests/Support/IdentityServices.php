<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Support;

use ControlPlane\Identity\Application\AuthSecurityService;
use ControlPlane\Identity\Application\AuthService;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Identity\Security\TotpSecretCipher;
use Doctrine\DBAL\Connection;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasher;

/** One login stack for isolated integration tests and their concurrent workers. */
final readonly class IdentityServices
{
    public AuthService $sessions;
    public AuthSecurityService $security;

    public function __construct(Connection $connection)
    {
        $tokens = new TokenCodec('test-only-control-token-secret-at-least-32-chars');
        $hasher = new UserPasswordHasher(new PasswordHasherFactory([ControlUserPrincipal::class => ['algorithm' => 'auto']]));
        $limiter = new DatabaseRateLimiter($connection, $tokens);
        $this->sessions = new AuthService($connection, $hasher, $tokens, $limiter, 3600, 900, 2592000);
        $this->security = new AuthSecurityService(
            $connection, $hasher, $tokens, new TotpSecretCipher('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='),
            $limiter, $this->sessions, 3600, 300, 600, 900,
        );
    }
}
