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
        if ($this->studentBlockers($students) !== []) {
            throw new DomainException('Device session history requires separate retention review.');
        }
    }

    /**
     * @param list<string> $students
     * @return list<string>
     */
    public function studentBlockers(array $students, bool $teacherRoster = false): array
    {
        if ($students === [] || !$this->db->createCommand(
            "SELECT to_regclass('device_management.device_sessions') IS NOT NULL",
        )->queryScalar()) {
            return [];
        }
        return $this->sharedBlockers([
            ':students' => '{' . implode(',', $students) . '}',
            ':subject' => null, ':accounts' => '{}', ':devices' => '{}',
        ], $teacherRoster);
    }

    /**
     * @param array{':subject':?string,':students':string,':accounts':string,':devices':string} $bindings
     * @return list<string>
     */
    public function sharedBlockers(array $bindings, bool $teacherRoster = false): array
    {
        // Only fixed codes cross the module boundary. A failed session remains a separate terminal state.
        /** @var list<string> */
        return $this->db->createCommand(<<<'SQL'
            SELECT 'device.' || link.role || '.session_' ||
                CASE status WHEN 'CLOSED' THEN 'closed' WHEN 'FAILED' THEN 'failed' ELSE 'open' END AS code
            FROM device_management.device_sessions
            CROSS JOIN LATERAL (VALUES
                (CAST(:role AS text), student_id = ANY(CAST(:students AS uuid[]))),
                ('teacher', device_id = ANY(CAST(:devices AS uuid[])) OR owner_account_id = ANY(CAST(:accounts AS uuid[])))
            ) link(role, matched)
            WHERE link.matched
            UNION
            SELECT 'device.' || link.role || '.command'
            FROM device_management.device_commands
            CROSS JOIN LATERAL (VALUES
                (CAST(:role AS text), lower(payload->>'studentPersonId') = CAST(:subject AS text)
                    OR lower(payload->>'studentId') = ANY(CAST(:students AS text[]))),
                ('teacher', device_id = ANY(CAST(:devices AS uuid[]))
                    AND (payload->>'studentId' IS NOT NULL OR payload->>'studentPersonId' IS NOT NULL))
            ) link(role, matched)
            WHERE link.matched
            SQL, [...$bindings, ':role' => $teacherRoster ? 'teacher' : 'student'])->queryColumn();
    }
}
