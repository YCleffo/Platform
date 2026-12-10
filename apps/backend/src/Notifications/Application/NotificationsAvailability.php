<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class NotificationsAvailability
{
    public function __construct(private ConnectionInterface $db) {}

    public function ready(): bool
    {
        return (int) $this->db->createCommand(
            <<<'SQL'
            SELECT CASE WHEN to_regclass('notifications.items') IS NOT NULL
                AND to_regclass('notifications.delivery_settings') IS NOT NULL
                AND to_regclass('notifications.preferences') IS NOT NULL
                AND to_regclass('chat.active_members') IS NOT NULL
                AND to_regclass('chat.visible_messages') IS NOT NULL
                AND to_regclass('chat.message_deletions') IS NOT NULL
            THEN 1 ELSE 0 END
            SQL,
        )->queryScalar() === 1;
    }
}
