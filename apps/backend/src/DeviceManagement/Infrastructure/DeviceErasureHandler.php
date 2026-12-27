<?php

declare(strict_types=1);

namespace App\DeviceManagement\Infrastructure;

use App\Core\Privacy\Application\ErasureResourceGuard;
use App\Core\Privacy\Application\ReleasesErasureReferences;
use App\Core\Privacy\Infrastructure\SubjectErasureHandler;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** A teacher's authority over a workstation never authorizes deletion of a learner's session. */
final readonly class DeviceErasureHandler extends SubjectErasureHandler implements ReleasesErasureReferences
{
    public function __construct(
        ConnectionInterface $db,
        DeviceRetention $inventory,
        private DevicePrivacyReferences $references,
        private ErasureResourceGuard $guard,
    ) {
        parent::__construct($db, $inventory);
    }

    public function referencedResourceTypes(): array
    {
        return ['education.workspace'];
    }

    protected function erase(string $subject): void
    {
        $bindings = $this->references->bindings($subject);
        $params = [':subject' => $subject, ':accounts' => $bindings[':accounts']];
        $this->guard->assertReleased('device', $subject, 'device.account', [$subject]);
        /** @var list<array{id:string,released:bool}> $rooms */
        $rooms = $this->db->createCommand(<<<'SQL'
            SELECT id::text, archived_at IS NOT NULL AND owner_person_id = :subject
                 AND owner_account_id = ANY(CAST(:accounts AS uuid[])) AS released
            FROM device_management.classrooms
            WHERE owner_person_id = :subject OR owner_account_id = ANY(CAST(:accounts AS uuid[]))
            ORDER BY id FOR UPDATE
            SQL, $params)->queryAll();
        foreach ($rooms as $room) {
            if (!$room['released']) {
                throw new DomainException('An assigned classroom requires ownership review.');
            }
        }
        $this->guard->assertReleased('device', $subject, 'classroom', array_column($rooms, 'id'));
        /** @var list<array{id:string,released:bool}> $devices */
        $devices = $this->db->createCommand(<<<'SQL'
            SELECT id::text, enrollment_state = 'revoked' AND workstation_id IS NULL AND owner_person_id = :subject
                 AND owner_account_id = ANY(CAST(:accounts AS uuid[])) AS released
            FROM device_management.devices
            WHERE owner_person_id = :subject OR owner_account_id = ANY(CAST(:accounts AS uuid[]))
            ORDER BY id FOR UPDATE
            SQL, $params)->queryAll();
        foreach ($devices as $device) {
            if (!$device['released']) {
                throw new DomainException('An assigned device requires ownership review.');
            }
        }
        $this->guard->assertReleased('device', $subject, 'device', array_column($devices, 'id'));
        $ids = '{' . implode(',', array_column($devices, 'id')) . '}';
        $scope = [':devices' => $ids, ':accounts' => $bindings[':accounts']];
        if ($this->db->createCommand(<<<'SQL'
            SELECT 1 FROM device_management.workstations WHERE owner_account_id = ANY(CAST(:accounts AS uuid[]))
            UNION ALL SELECT 1 FROM device_management.device_sessions WHERE device_id = ANY(CAST(:devices AS uuid[]))
                OR owner_account_id = ANY(CAST(:accounts AS uuid[])) OR student_id = ANY(CAST(:students AS uuid[]))
            UNION ALL SELECT 1 FROM device_management.device_credentials
                WHERE device_id = ANY(CAST(:devices AS uuid[])) AND revoked_at IS NULL
            UNION ALL SELECT 1 FROM device_management.device_enrollments
                WHERE device_id = ANY(CAST(:devices AS uuid[])) AND used_at IS NULL AND expires_at > now()
            UNION ALL SELECT 1 FROM device_management.device_commands
                WHERE lower(payload->>'studentPersonId') = CAST(:subject AS text)
                    OR lower(payload->>'studentId') = ANY(CAST(:students AS text[]))
                    OR (device_id = ANY(CAST(:devices AS uuid[])) AND
                        (payload->>'studentId' IS NOT NULL OR payload->>'studentPersonId' IS NOT NULL))
            LIMIT 1
            SQL, [...$scope, ':students' => $bindings[':students'], ':subject' => $subject])->queryScalar()) {
            throw new DomainException('Shared session, workstation or live device access remains.');
        }
        /** @var list<array{id:string,released:bool}> $commands */
        $commands = $this->db->createCommand(<<<'SQL'
            SELECT id::text, state IN ('acknowledged', 'expired') AND
                (authorized_by_account_id IS NULL OR authorized_by_account_id = ANY(CAST(:accounts AS uuid[]))) AS released
            FROM device_management.device_commands WHERE device_id = ANY(CAST(:devices AS uuid[]))
                OR authorized_by_account_id = ANY(CAST(:accounts AS uuid[])) ORDER BY id FOR UPDATE
            SQL, $scope)->queryAll();
        foreach ($commands as $command) {
            if (!$command['released']) {
                throw new DomainException('Device command requires review.');
            }
        }
        $this->guard->assertReleased('device', $subject, 'device.command', array_column($commands, 'id'));
        $dependentTables = ['device_events' => 'device.event', 'device_credentials' => 'device.credential',
            'device_enrollments' => 'device.enrollment'];
        foreach ($dependentTables as $table => $type) {
            $idsToCheck = $this->db->createCommand(
                "SELECT id::text FROM device_management.{$table} WHERE device_id = ANY(CAST(:devices AS uuid[])) ORDER BY id FOR UPDATE",
                [':devices' => $ids],
            )->queryColumn();
            $this->guard->assertReleased('device', $subject, $type, array_values(array_map(strval(...), $idsToCheck)));
        }
        // All checks completed. The enclosing erasure transaction owns these locks and the receipt.
        $this->db->createCommand(
            'UPDATE device_management.device_commands SET authorized_by_account_id = NULL
             WHERE id = ANY(CAST(:commands AS uuid[])) AND authorized_by_account_id = ANY(CAST(:accounts AS uuid[]))',
            [':accounts' => $bindings[':accounts'], ':commands' => '{' . implode(',', array_column($commands, 'id')) . '}'],
        )->execute();
        foreach ([...array_keys($dependentTables), 'device_commands'] as $table) {
            $this->db->createCommand(
                "DELETE FROM device_management.{$table} WHERE device_id = ANY(CAST(:devices AS uuid[]))",
                [':devices' => $ids],
            )->execute();
        }
        $this->db->createCommand(
            'DELETE FROM device_management.devices WHERE id = ANY(CAST(:ids AS uuid[]))',
            [':ids' => $ids],
        )->execute();
        $this->db->createCommand(
            'DELETE FROM device_management.classrooms WHERE id = ANY(CAST(:ids AS uuid[]))',
            [':ids' => '{' . implode(',', array_column($rooms, 'id')) . '}'],
        )->execute();
    }
}
