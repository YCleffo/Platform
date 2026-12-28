<?php

declare(strict_types=1);

namespace App\DeviceManagement\Infrastructure;

use App\Core\Privacy\Application\ErasurePreflight;
use App\Core\Privacy\Application\ErasureResourceGuard;
use App\Core\Privacy\Application\ReleasesErasureReferences;
use App\Core\Privacy\Infrastructure\SubjectErasureHandler;
use App\DeviceManagement\Application\DeviceSessionPrivacy;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** A teacher's authority over a workstation never authorizes deletion of a learner's session. */
final readonly class DeviceErasureHandler extends SubjectErasureHandler implements ReleasesErasureReferences, ErasurePreflight
{
    public function __construct(
        ConnectionInterface $db,
        DeviceRetention $inventory,
        private DevicePrivacyReferences $references,
        private ErasureResourceGuard $guard,
        private DeviceSessionPrivacy $sessions,
    ) {
        parent::__construct($db, $inventory);
    }

    public function referencedResourceTypes(): array
    {
        return ['education.workspace'];
    }

    public function erasureBlockers(string $subjectPersonId): array
    {
        if (!$this->references->installed()) {
            return [];
        }
        $bindings = $this->references->bindings($subjectPersonId);
        $devices = $this->devices([':subject' => $subjectPersonId, ':accounts' => $bindings[':accounts']], false);
        $ids = '{' . implode(',', array_column($devices, 'id')) . '}';
        $codes = $this->sessions->sharedBlockers([...$bindings, ':devices' => $ids]);
        foreach ($this->commands([':devices' => $ids, ':accounts' => $bindings[':accounts']], false) as $command) {
            if (!$command['released']) {
                $codes[] = 'device.command.pending_review';
                break;
            }
        }
        return $codes;
    }

    /**
     * @param array{':subject':string,':accounts':string} $params
     * @return list<array{id:string,released:bool}>
     */
    private function devices(array $params, bool $lock): array
    {
        /** @var list<array{id:string,released:bool}> */
        return $this->db->createCommand(<<<'SQL'
            SELECT id::text, enrollment_state = 'revoked' AND workstation_id IS NULL AND owner_person_id = :subject
                 AND owner_account_id = ANY(CAST(:accounts AS uuid[])) AS released
            FROM device_management.devices
            WHERE owner_person_id = :subject OR owner_account_id = ANY(CAST(:accounts AS uuid[]))
            ORDER BY id
            SQL . ($lock ? ' FOR UPDATE' : ''), $params)->queryAll();
    }

    /**
     * @param array{':devices':string,':accounts':string} $scope
     * @return list<array{id:string,released:bool}>
     */
    private function commands(array $scope, bool $lock): array
    {
        /** @var list<array{id:string,released:bool}> */
        return $this->db->createCommand(<<<'SQL'
            SELECT id::text, state IN ('acknowledged', 'expired') AND
                (authorized_by_account_id IS NULL OR authorized_by_account_id = ANY(CAST(:accounts AS uuid[]))) AS released
            FROM device_management.device_commands WHERE device_id = ANY(CAST(:devices AS uuid[]))
                OR authorized_by_account_id = ANY(CAST(:accounts AS uuid[])) ORDER BY id
            SQL . ($lock ? ' FOR UPDATE' : ''), $scope)->queryAll();
    }

    protected function erase(string $subject): void
    {
        $bindings = $this->references->bindings($subject, forErasure: true);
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
        $devices = $this->devices($params, true);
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
            UNION ALL SELECT 1 FROM device_management.device_credentials
                WHERE device_id = ANY(CAST(:devices AS uuid[])) AND revoked_at IS NULL
            UNION ALL SELECT 1 FROM device_management.device_enrollments
                WHERE device_id = ANY(CAST(:devices AS uuid[])) AND used_at IS NULL AND expires_at > now()
            LIMIT 1
            SQL, $scope)->queryScalar() || $this->sessions->sharedBlockers([...$bindings, ':devices' => $ids]) !== []) {
            throw new DomainException('Shared session, workstation or live device access remains.');
        }
        $commands = $this->commands($scope, true);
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
