<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Module\Application\ModuleRepository;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class NotificationsAvailability
{
    public function __construct(private ConnectionInterface $db, private ModuleRepository $modules) {}

    /** Whether the module works for anyone here; a partial rollout is decided by {@see allows()} for each recipient. */
    public function enabled(): bool
    {
        return $this->modules->accountFilter('notifications') !== null;
    }

    public function allows(string $accountId, string $organizationId): bool
    {
        $available = $this->modules->accountFilter('notifications');
        return $available !== null && $available($accountId, $organizationId);
    }

    /**
     * @param array<string, list<string>> $accounts account IDs by person
     * @return array<string, list<string>>
     */
    public function allowedAccounts(array $accounts, string $organizationId): array
    {
        $available = $this->modules->accountFilter('notifications');
        if ($available === null) {
            return [];
        }
        return array_filter(array_map(
            static fn(array $ids): array => array_values(array_filter($ids, static fn(string $id): bool => $available($id, $organizationId))),
            $accounts,
        ));
    }

    public function assertEnabled(string $accountId, string $organizationId): void
    {
        if (!$this->allows($accountId, $organizationId)) {
            throw new HttpError(404, 'module_unavailable');
        }
    }

    public function ready(): bool
    {
        return (int) $this->db->createCommand(
            <<<'SQL'
            SELECT CASE WHEN to_regclass('notifications.items') IS NOT NULL
                AND to_regclass('notifications.delivery_settings') IS NOT NULL
                AND to_regclass('notifications.preferences') IS NOT NULL
            THEN 1 ELSE 0 END
            SQL,
        )->queryScalar() === 1;
    }
}
