<?php

declare(strict_types=1);

namespace ControlPlane\Privacy;

use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class ControlPrivacyOperator
{
    public function __construct(private Connection $connection) {}

    public function isAuthorized(string $userId, bool $lock = false): bool
    {
        $sql = <<<'SQL'
SELECT 1 FROM commercial.privacy_operators o JOIN commercial.control_users u ON u.id = o.control_user_id
WHERE o.control_user_id = ? AND o.authorization_reference <> '' AND u.status = 'active' AND u.archived_at IS NULL LIMIT 1
SQL;
        return $this->connection->fetchOne($sql . ($lock ? ' FOR SHARE OF o, u' : ''), [$userId]) !== false;
    }

    public function assertAuthorized(string $userId): void
    {
        if (!$this->isAuthorized($userId)) {
            throw new AccessDeniedException('Privacy operator authorization required.');
        }
    }
}
