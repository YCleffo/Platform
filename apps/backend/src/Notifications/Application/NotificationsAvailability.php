<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Module\Application\ModuleRepository;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class NotificationsAvailability
{
    public function __construct(private ConnectionInterface $db, private ModuleRepository $modules) {}

    public function enabled(): bool
    {
        return $this->modules->findByCode('notifications')?->enabled === true;
    }

    public function assertEnabled(): void
    {
        if (!$this->enabled()) {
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
