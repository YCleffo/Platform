<?php

declare(strict_types=1);

namespace App\DeviceManagement\Application;

use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Keep the subject lookup available for any shared device session still awaiting review. */
final readonly class DeviceSessionPrivacy
{
    public function __construct(private ConnectionInterface $db) {}

    /** @param list<string> $students */
    public function assertStudentsCanBeRemoved(array $students): void
    {
        if ($students === [] || !$this->db->createCommand(
            "SELECT to_regclass('device_management.device_sessions') IS NOT NULL",
        )->queryScalar()) {
            return;
        }
        if ($this->db->createCommand(
            "SELECT 1 FROM device_management.device_sessions WHERE student_id = ANY(CAST(:students AS uuid[]))
             UNION ALL SELECT 1 FROM device_management.device_commands
             WHERE lower(payload->>'studentId') = ANY(CAST(:students AS text[])) LIMIT 1",
            [':students' => '{' . implode(',', $students) . '}'],
        )->queryScalar()) {
            throw new DomainException('Device session history requires separate retention review.');
        }
    }
}
