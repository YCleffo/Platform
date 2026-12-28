<?php

declare(strict_types=1);

namespace App\DeviceManagement\Infrastructure;

use App\Core\Privacy\Application\SubjectAccounts;
use App\Education\Application\StudentPrivacyDirectory;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class DevicePrivacyReferences
{
    public function __construct(
        private ConnectionInterface $db,
        private SubjectAccounts $accounts,
        private ?StudentPrivacyDirectory $students,
    ) {}

    public function installed(): bool
    {
        return (bool) $this->db->createCommand("SELECT to_regclass('device_management.devices') IS NOT NULL")->queryScalar();
    }

    /** @return array{':subject':string,':accounts':string,':students':string} */
    public function bindings(string $subject, bool $forErasure = false): array
    {
        $hasLearnerData = (bool) $this->db->createCommand(
            "SELECT 1 FROM device_management.device_sessions UNION ALL
             SELECT 1 FROM device_management.device_commands WHERE payload->>'studentId' IS NOT NULL LIMIT 1",
        )->queryScalar();
        if ($this->students === null && $hasLearnerData) {
            throw new DomainException('Device session inventory requires the student directory.');
        }
        // The first assignment can still be uncommitted. Take its roster lock
        // before reading session and command history in the next statement.
        $ids = ($hasLearnerData || $forErasure) && $this->students !== null
            ? $this->students->ids($subject, $forErasure)
            : [];
        return [
            ':subject' => $subject,
            ':accounts' => '{' . implode(',', $this->accounts->ids($subject)) . '}',
            ':students' => '{' . implode(',', $ids) . '}',
        ];
    }

    /** @return list<string> */
    public function subjects(int $limit, ?string $subject): array
    {
        if (!$this->installed()) {
            return [];
        }
        $sql = <<<'SQL'
            WITH identifiers(kind, id) AS (
                SELECT 'person', owner_person_id FROM device_management.devices
                UNION SELECT 'person', owner_person_id FROM device_management.classrooms
                UNION SELECT 'account', owner_account_id FROM device_management.devices
                UNION SELECT 'account', owner_account_id FROM device_management.classrooms
                UNION SELECT 'account', owner_account_id FROM device_management.workstations
                UNION SELECT 'account', owner_account_id FROM device_management.device_sessions
                UNION SELECT 'account', authorized_by_account_id FROM device_management.device_commands WHERE authorized_by_account_id IS NOT NULL
                UNION SELECT 'student', student_id FROM device_management.device_sessions
                UNION SELECT 'person', (payload->>'studentPersonId')::uuid FROM device_management.device_commands
                    WHERE pg_input_is_valid(payload->>'studentPersonId', 'uuid')
                UNION SELECT 'student', (payload->>'studentId')::uuid FROM device_management.device_commands
                    WHERE pg_input_is_valid(payload->>'studentId', 'uuid')
            )
            SQL;
        if ($subject !== null) {
            $found = $this->db->createCommand($sql . <<<'SQL'
                SELECT 1 FROM identifiers WHERE (kind = 'person' AND id = :subject)
                    OR (kind = 'account' AND id = ANY(CAST(:accounts AS uuid[])))
                    OR (kind = 'student' AND id = ANY(CAST(:students AS uuid[]))) LIMIT 1
                SQL, $this->bindings($subject))->queryScalar();
            return $found ? [$subject] : [];
        }
        $people = [];
        $kind = '';
        $id = null;
        do {
            /** @var list<array{kind:'person'|'student'|'account',id:string}> $rows */
            $rows = $this->db->createCommand($sql . <<<'SQL'
                SELECT kind, id::text FROM identifiers
                WHERE (kind, id) > (:kind, CAST(:id AS uuid)) ORDER BY kind, identifiers.id LIMIT 500
                SQL, [':kind' => $kind, ':id' => $id])->queryAll();
            $keys = ['person' => [], 'account' => [], 'student' => []];
            foreach ($rows as $row) {
                $kind = $row['kind'];
                $id = $row['id'];
                $keys[$kind][] = $id;
            }
            if ($keys['student'] !== [] && $this->students === null) {
                throw new DomainException('Device session inventory requires the student directory.');
            }
            $learners = $keys['student'] === [] ? [] : $this->students->subjects($keys['student']);
            foreach ([...$keys['person'], ...$this->accounts->subjects($keys['account']), ...$learners] as $person) {
                $people[$person] = true;
            }
        } while (count($rows) === 500 && count($people) < $limit);
        return array_slice(array_keys($people), 0, $limit);
    }
}
