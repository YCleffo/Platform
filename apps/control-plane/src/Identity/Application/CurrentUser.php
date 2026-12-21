<?php

declare(strict_types=1);

namespace ControlPlane\Identity\Application;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class CurrentUser
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return array<string, mixed> */
    public function profile(string $userId): array
    {
        if (!Uuid::isValid($userId)) {
            throw new \InvalidArgumentException('Invalid public identifier.');
        }
        $row = $this->connection->fetchAssociative(
            "SELECT id, email, status, email_verified_at, last_login_at, created_at, updated_at FROM commercial.control_users WHERE id = ? AND status = 'active' AND archived_at IS NULL",
            [$userId],
        );
        if ($row === false) {
            throw new \DomainException('User was not found.');
        }

        return $row;
    }

    public function interfacePreferences(string $userId): \stdClass
    {
        $row = $this->connection->fetchOne(
            "SELECT interface_preferences FROM commercial.control_users WHERE id = ? AND status = 'active' AND archived_at IS NULL",
            [$userId],
        );
        return $this->decodePreferences($row);
    }

    public function saveInterfacePreference(string $userId, string $key, mixed $value): \stdClass
    {
        $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        if (preg_match('/\A[a-zA-Z0-9._-]{1,120}\z/', $key) !== 1 || strlen($encoded) > 1024) {
            throw new \InvalidArgumentException('Invalid interface preference.');
        }

        $row = $this->connection->fetchOne(<<<'SQL'
UPDATE commercial.control_users
SET interface_preferences = interface_preferences || jsonb_build_object(CAST(? AS text), CAST(? AS jsonb))
WHERE id = ? AND status = 'active' AND archived_at IS NULL
AND octet_length((interface_preferences || jsonb_build_object(CAST(? AS text), CAST(? AS jsonb)))::text) <= 16384
RETURNING interface_preferences
SQL, [$key, $encoded, $userId, $key, $encoded]);
        if ($row === false) {
            $this->interfacePreferences($userId);
            throw new \InvalidArgumentException('Interface preferences limit exceeded.');
        }
        return $this->decodePreferences($row);
    }

    private function decodePreferences(mixed $row): \stdClass
    {
        if (!is_string($row)) {
            throw new \DomainException('User was not found.');
        }
        $result = json_decode($row, flags: JSON_THROW_ON_ERROR);
        if (!$result instanceof \stdClass) {
            throw new \UnexpectedValueException('Invalid stored interface preferences.');
        }
        return $result;
    }
}
