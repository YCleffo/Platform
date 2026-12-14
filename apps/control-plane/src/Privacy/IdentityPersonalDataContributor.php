<?php

declare(strict_types=1);

namespace ControlPlane\Privacy;

use Doctrine\DBAL\Connection;

final readonly class IdentityPersonalDataContributor implements PersonalDataContributor
{
    public function __construct(private Connection $connection)
    {
    }

    public function code(): string
    {
        return 'control_identity';
    }

    public function export(string $controlUserId): array
    {
        $row = $this->connection->fetchAssociative(<<<'SQL'
SELECT id, email, status, created_at, archived_at, email_verified_at, last_login_at, interface_preferences
FROM commercial.control_users WHERE id = ?
SQL, [$controlUserId]);

        if ($row === false) {
            return [];
        }
        $row['interface_preferences'] = json_decode((string) $row['interface_preferences'], flags: JSON_THROW_ON_ERROR);
        return [$row];
    }
}
