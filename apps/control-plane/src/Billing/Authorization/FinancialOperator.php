<?php

declare(strict_types=1);

namespace ControlPlane\Billing\Authorization;

use Doctrine\DBAL\Connection;

final class FinancialOperator
{
    /** Mutations hold the operator grant and its owner until the enclosing transaction commits. */
    public static function isAuthorized(Connection $db, string $userId, bool $lock = false): bool
    {
        $sql = <<<'SQL'
SELECT 1 FROM commercial.financial_operators o
JOIN commercial.control_users u ON u.id = o.control_user_id
WHERE o.control_user_id = ? AND o.revoked_at IS NULL AND u.status = 'active' AND u.archived_at IS NULL
SQL;
        return $db->fetchOne($sql . ($lock ? ' FOR SHARE OF o, u' : ''), [$userId]) !== false;
    }
}
