<?php

declare(strict_types=1);

namespace App\DeviceManagement\Infrastructure;

use App\Core\Account\Application\AccountRepository;
use App\Core\Time\Application\DateTimeFormatter;
use App\DeviceManagement\Application\DeviceDiagnostics;
use App\DeviceManagement\Application\DeviceError;
use App\DeviceManagement\Application\DeviceStore;
use App\DeviceManagement\Application\Scope;
use App\DeviceManagement\Application\SessionTransitions;
use App\DeviceManagement\Application\SessionEvidence;
use App\Education\Application\StudentStorageAccess;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use App\Storage\Application\StorageStore;
use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class PostgresDeviceStore implements DeviceStore
{
    // Use the same typed readiness check when a heartbeat arrives and when
    // reading an older snapshot. JSON strings and null flags cannot prove readiness.
    private const AGENT_READY = "(d.agent_state->'machineReady') IS NOT DISTINCT FROM 'true'::jsonb
        AND coalesce(d.agent_state->'hasUnfinishedDocuments', 'false'::jsonb) = 'false'::jsonb
        AND d.agent_state->>'sessionId' IS NULL";

    public const DEVICE_STATUS = "CASE WHEN d.status='AVAILABLE' AND (
        d.enrollment_state<>'confirmed' OR d.last_seen_at IS NULL OR d.last_seen_at < now() - interval '90 seconds'
        OR NOT (" . self::AGENT_READY . ")
    ) THEN 'OFFLINE' ELSE d.status END";

    private const CLASSROOM_MATCH = 'c.id=d.classroom_id AND c.organization_id=d.organization_id AND c.owner_account_id=d.owner_account_id';

    private const DEVICE = 'SELECT d.id::text,d.organization_id::text AS "organizationId",d.owner_account_id::text AS "ownerAccountId",
        d.classroom_id::text AS "classroomId",d.workstation_id::text AS "workstationId",d.name,d.number,' . self::DEVICE_STATUS . ' AS status,
        d.enrollment_state AS "enrollmentState",d.last_seen_at::text AS "lastSeenAt",d.created_at::text AS "createdAt",
        d.state_version AS "stateVersion",c.name AS "classroomName" FROM device_management.devices d
        LEFT JOIN device_management.classrooms c ON ' . self::CLASSROOM_MATCH;

    public function __construct(
        private ConnectionInterface $db,
        private bool $allowTestAdapter = false,
        private ?RealtimeService $realtime = null,
        private ?NotificationsService $notifications = null,
        private ?StorageStore $storage = null,
        private ?AccountRepository $accounts = null,
        private ?\App\PlatformRuntime\InstallationAccess $installation = null,
        private ?StudentStorageAccess $students = null,
    ) {
        if (($realtime !== null || $notifications !== null) && $accounts === null) {
            throw new \LogicException('Device session delivery requires the account repository.');
        }
    }

    private static function where(string $alias): string
    {
        return "$alias.organization_id=CAST(:org AS uuid) AND $alias.owner_account_id=CAST(:actor AS uuid)";
    }

    /** @return array<non-empty-string,string> */
    private static function owner(Scope $scope): array
    {
        return [':org' => $scope->organizationId, ':actor' => $scope->accountId];
    }

    /**
     * @param array<array-key,mixed> $params
     * @return array<string,mixed>|null
     */
    private function one(string $sql, array $params): ?array
    {
        $row = $this->db->createCommand($sql, $params)->queryOne();
        /** @var array<string,mixed>|false $row */
        return is_array($row) ? self::normalize($row) : null;
    }

    /**
     * @param array<array-key,mixed> $params
     * @return list<array<string,mixed>>
     */
    private function all(string $sql, array $params): array
    {
        $rows = $this->db->createCommand($sql, $params)->queryAll();
        /** @var list<array<string,mixed>> $rows */
        return array_map(self::normalize(...), $rows);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function normalize(array $row): array
    {
        foreach ($row as $key => $value) {
            if (str_ends_with($key, 'At') && is_string($value)) {
                $row[$key] = DateTimeFormatter::rfc3339WithMicroseconds($value);
            }
        }
        foreach (['payload','agent_state','evidence'] as $jsonField) {
            $fieldVal = $row[$jsonField] ?? null;
            if (is_string($fieldVal)) {
                $decoded = json_decode($fieldVal, true);
                $row[$jsonField] = is_array($decoded) ? $decoded : [];
            }
        }
        if (isset($row['stateVersion'])) {
            $row['stateVersion'] = (int) $row['stateVersion'];
        }
        return $row;
    }

    public function classroom(Scope $scope, string $id): ?array
    {
        return $this->one(
            'SELECT c.id::text,c.name,c.archived_at::text AS "archivedAt" FROM device_management.classrooms c WHERE ' . self::where('c') . ' AND c.id=CAST(:id AS uuid)',
            [...self::owner($scope), ':id' => $id],
        );
    }

    public function classrooms(Scope $scope, int $offset = 0, ?string $search = null, bool $archived = false): array
    {
        return $this->all(
            'SELECT c.id::text,c.name,c.created_at::text AS "createdAt",c.archived_at::text AS "archivedAt"
            FROM device_management.classrooms c WHERE ' . self::where('c')
            . ($archived ? ' AND c.archived_at IS NOT NULL' : ' AND c.archived_at IS NULL')
            . ($search !== null ? " AND c.name ILIKE :search ESCAPE '!'" : '') . ' ORDER BY c.created_at,c.id LIMIT 51 OFFSET :offset',
            [...self::owner($scope), ':offset' => $offset, ...($search !== null ? [':search' => \App\Workspace\Application\SearchSqlHelper::escapeLike($search)] : [])],
        );
    }

    public function createClassroom(Scope $scope, string $name): array
    {
        return $this->one(
            'INSERT INTO device_management.classrooms(organization_id,owner_account_id,owner_person_id,name)
            VALUES(CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:person AS uuid),:name)
            RETURNING id::text,name,created_at::text AS "createdAt"',
            [...self::owner($scope), ':person' => $scope->personId, ':name' => $name],
        ) ?? throw new DeviceError(409, 'write_not_confirmed');
    }

    public function updateClassroom(Scope $scope, string $id, string $name): array
    {
        return $this->one(
            'UPDATE device_management.classrooms SET name=:name
            WHERE organization_id=CAST(:org AS uuid) AND owner_account_id=CAST(:actor AS uuid) AND id=CAST(:id AS uuid)
            RETURNING id::text,name,created_at::text AS "createdAt"',
            [...self::owner($scope), ':id' => $id, ':name' => $name],
        ) ?? throw new DeviceError(404, 'not_found');
    }

    public function archiveClassroom(Scope $scope, string $id): array
    {
        return $this->db->transaction(function () use ($scope, $id): array {
            $this->one('SELECT c.id::text FROM device_management.classrooms c WHERE ' . self::where('c')
                . ' AND c.id=CAST(:id AS uuid) FOR UPDATE', [...self::owner($scope), ':id' => $id])
                ?? throw new DeviceError(404, 'not_found');
            $devices = $this->all('SELECT d.id::text FROM device_management.devices d WHERE ' . self::where('d')
                . ' AND d.classroom_id=CAST(:id AS uuid) ORDER BY d.id FOR UPDATE', [...self::owner($scope), ':id' => $id]);
            foreach ($devices as $device) {
                if ($this->activeSession((string) $device['id']) !== null) {
                    throw new DeviceError(409, 'classroom_busy');
                }
            }
            // Preserve historical placement. Archived classrooms cannot accept new assignments.
            return $this->one(
                'UPDATE device_management.classrooms SET archived_at=coalesce(archived_at,now())
                WHERE id=CAST(:id AS uuid) RETURNING id::text,name,created_at::text AS "createdAt",archived_at::text AS "archivedAt"',
                [':id' => $id],
            ) ?? throw new DeviceError(409, 'write_not_confirmed');
        });
    }

    /** @return array<string,mixed> */
    public function restoreClassroom(Scope $scope, string $id): array
    {
        return $this->one(
            'UPDATE device_management.classrooms c SET archived_at=NULL WHERE ' . self::where('c')
            . ' AND c.id=CAST(:id AS uuid) RETURNING id::text,name,created_at::text AS "createdAt",archived_at::text AS "archivedAt"',
            [...self::owner($scope), ':id' => $id],
        ) ?? throw new DeviceError(404, 'not_found');
    }

    public function devices(
        Scope $scope,
        int $offset,
        ?string $classroomId = null,
        ?string $status = null,
        ?string $search = null,
    ): array {
        $clauses = [self::where('d')];
        $params = [...self::owner($scope), ':offset' => $offset];

        if ($classroomId !== null) {
            $clauses[] = 'd.classroom_id = CAST(:classroomId AS uuid)';
            $params[':classroomId'] = $classroomId;
        }

        if ($status !== null && $status !== '') {
            $clauses[] = self::DEVICE_STATUS . ' = :status';
            $params[':status'] = $status;
        }

        if ($search !== null && trim($search) !== '') {
            $clauses[] = "(d.name ILIKE :search ESCAPE '!' OR d.number ILIKE :search ESCAPE '!')";
            $params[':search'] = \App\Workspace\Application\SearchSqlHelper::escapeLike(trim($search));
        }

        return $this->all(
            self::DEVICE . ' WHERE ' . implode(' AND ', $clauses) . ' ORDER BY d.created_at,d.id LIMIT 51 OFFSET :offset',
            $params,
        );
    }

    public function device(Scope $scope, string $id): ?array
    {
        return $this->one(
            self::DEVICE . ' WHERE ' . self::where('d') . ' AND d.id=CAST(:id AS uuid)',
            [...self::owner($scope), ':id' => $id],
        );
    }

    public function ownedDeviceIds(Scope $scope, array $ids): array
    {
        /** @var list<string> $visible */
        $visible = $this->db->createCommand(
            'SELECT d.id::text FROM device_management.devices d WHERE ' . self::where('d') . '
            AND d.id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)',
            [...self::owner($scope), ':ids' => json_encode($ids, JSON_THROW_ON_ERROR)],
        )->queryColumn();
        return $visible;
    }

    public function sessionStudents(Scope $scope, array $ids): array
    {
        /** @var list<array{id:string,student_id:string}> $sessions */
        $sessions = $this->db->createCommand(
            'SELECT s.id::text, s.student_id::text' . self::ownedSessions() . '
            AND s.id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)',
            [...self::owner($scope), ':ids' => json_encode($ids, JSON_THROW_ON_ERROR)],
        )->queryAll();
        return array_column($sessions, 'student_id', 'id');
    }

    private static function ownedSessions(): string
    {
        return ' FROM device_management.device_sessions s JOIN device_management.devices d ON d.id=s.device_id
            AND s.organization_id=d.organization_id AND s.owner_account_id=d.owner_account_id
            WHERE ' . self::where('d');
    }

    private static function sessionScope(): string
    {
        return self::ownedSessions() . ' AND s.device_id=CAST(:device AS uuid)';
    }

    public function deviceSessionStudentIds(Scope $scope, string $deviceId): array
    {
        /** @var list<string> $ids */
        $ids = $this->db->createCommand(
            'SELECT DISTINCT s.student_id::text' . self::sessionScope(),
            [...self::owner($scope), ':device' => $deviceId],
        )->queryColumn();
        return $ids;
    }

    public function deviceSessions(Scope $scope, string $deviceId, array $allowedStudentIds, array $excludedSessionIds, int $offset = 0): array
    {
        if ($allowedStudentIds === []) {
            return [];
        }
        return $this->all(
            'SELECT s.id::text,s.device_id::text AS "deviceId",s.student_id::text AS "studentId",
            s.status,s.desired_status AS "desiredStatus",s.classroom_id::text AS "classroomId",
            s.started_at::text AS "startedAt",s.ended_at::text AS "endedAt",s.created_at::text AS "createdAt"'
            . self::sessionScope() . '
            AND s.student_id IN (SELECT jsonb_array_elements_text(CAST(:allowed AS jsonb))::uuid)
            AND s.id NOT IN (SELECT jsonb_array_elements_text(CAST(:excluded AS jsonb))::uuid)
            ORDER BY s.created_at DESC,s.id DESC LIMIT 51 OFFSET :offset',
            [...self::owner($scope), ':device' => $deviceId, ':offset' => $offset,
                ':allowed' => json_encode($allowedStudentIds, JSON_THROW_ON_ERROR),
                ':excluded' => json_encode($excludedSessionIds, JSON_THROW_ON_ERROR)],
        );
    }

    public function createDevice(Scope $scope, ?string $classroomId, string $name, string $number): array
    {
        return $this->db->transaction(function () use ($scope, $classroomId, $name, $number): array {
            $this->installation?->assertGrowth('devices', 1, fn(): int => (int) $this->db->createCommand(
                'SELECT count(*) FROM device_management.devices',
            )->queryScalar());
            if ($classroomId !== null) {
                $classroom = $this->one('SELECT c.id::text,c.archived_at::text AS "archivedAt" FROM device_management.classrooms c WHERE ' . self::where('c') . ' AND c.id=CAST(:id AS uuid) FOR SHARE', [...self::owner($scope), ':id' => $classroomId]) ?? throw new DeviceError(404, 'not_found');
                if ($classroom['archivedAt'] !== null) {
                    throw new DeviceError(409, 'classroom_archived');
                }
            }
            if ($classroomId !== null && $number !== '') {
                $duplicate = $this->one(
                    'SELECT id::text FROM device_management.devices
                    WHERE organization_id=CAST(:org AS uuid) AND owner_account_id=CAST(:actor AS uuid) AND classroom_id=CAST(:classroom AS uuid)
                    AND number=:number',
                    [...self::owner($scope), ':classroom' => $classroomId, ':number' => $number],
                );
                if ($duplicate !== null) {
                    throw new DeviceError(409, 'duplicate_device_number');
                }
            }
            $created = $this->one(
                'INSERT INTO device_management.devices(organization_id,owner_account_id,owner_person_id,classroom_id,name,number)
                VALUES(CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:person AS uuid),' . ($classroomId !== null ? 'CAST(:classroom AS uuid)' : 'NULL') . ',:name,:number)
                RETURNING id::text,name,number,status,enrollment_state AS "enrollmentState",created_at::text AS "createdAt"',
                [...self::owner($scope), ':person' => $scope->personId, ...($classroomId !== null ? [':classroom' => $classroomId] : []),
                    ':name' => $name, ':number' => $number],
            ) ?? throw new DeviceError(409, 'write_not_confirmed');
            $this->publishDeviceUpdate((string) $created['id']);
            return $this->device($scope, (string) $created['id']) ?? throw new DeviceError(409, 'write_not_confirmed');
        });
    }

    public function updateDevice(Scope $scope, string $id, ?string $classroomId, string $name, string $number): array
    {
        return $this->db->transaction(function () use ($scope, $id, $classroomId, $name, $number): array {
            $existing = $this->one(self::DEVICE . ' WHERE ' . self::where('d') . ' AND d.id=CAST(:id AS uuid) FOR UPDATE OF d', [...self::owner($scope), ':id' => $id]) ?? throw new DeviceError(404, 'not_found');
            if (($existing['classroomId'] !== $classroomId || $existing['number'] !== $number) && $this->activeSession($id) !== null) {
                throw new DeviceError(409, 'device_busy');
            }
            if ($classroomId !== null) {
                $classroom = $this->one('SELECT c.id::text,c.archived_at::text AS "archivedAt" FROM device_management.classrooms c WHERE ' . self::where('c') . ' AND c.id=CAST(:id AS uuid) FOR SHARE', [...self::owner($scope), ':id' => $classroomId]) ?? throw new DeviceError(404, 'not_found');
                if ($classroom['archivedAt'] !== null) {
                    throw new DeviceError(409, 'classroom_archived');
                }
            }
            if ($classroomId !== null && $number !== '') {
                $duplicate = $this->one(
                    'SELECT id::text FROM device_management.devices
                    WHERE organization_id=CAST(:org AS uuid) AND owner_account_id=CAST(:actor AS uuid) AND classroom_id=CAST(:classroom AS uuid)
                    AND number=:number AND id<>CAST(:id AS uuid)',
                    [...self::owner($scope), ':classroom' => $classroomId, ':number' => $number, ':id' => $id],
                );
                if ($duplicate !== null) {
                    throw new DeviceError(409, 'duplicate_device_number');
                }
            }
            $classroomSql = $classroomId !== null ? 'CAST(:classroom AS uuid)' : 'NULL';
            $updated = $this->one(
                "UPDATE device_management.devices
                SET classroom_id=$classroomSql, workstation_id=NULL, name=:name, number=:number,state_version=state_version+1
                WHERE organization_id=CAST(:org AS uuid) AND owner_account_id=CAST(:actor AS uuid) AND id=CAST(:id AS uuid)
                RETURNING id::text,name,number,status,enrollment_state AS \"enrollmentState\",created_at::text AS \"createdAt\"",
                [...self::owner($scope), ':id' => $id, ...($classroomId !== null ? [':classroom' => $classroomId] : []),
                    ':name' => $name, ':number' => $number],
            ) ?? throw new DeviceError(409, 'write_not_confirmed');
            $this->publishDeviceUpdate($id);
            return $this->device($scope, (string) $updated['id']) ?? throw new DeviceError(409, 'write_not_confirmed');
        });
    }

    public function createEnrollment(Scope $scope, string $deviceId, string $codeHash, string $expiresAt): array
    {
        if ($this->activeSession($deviceId) !== null) {
            throw new DeviceError(409, 'device_busy');
        }
        return $this->one(
            'INSERT INTO device_management.device_enrollments(device_id,code_hash,expires_at)
            SELECT d.id,:code,:expires FROM device_management.devices d WHERE ' . self::where('d') . ' AND d.id=CAST(:device AS uuid)
            RETURNING id::text,device_id::text AS "deviceId",expires_at::text AS "expiresAt"',
            [...self::owner($scope), ':device' => $deviceId, ':code' => $codeHash, ':expires' => $expiresAt],
        ) ?? throw new DeviceError(404, 'not_found');
    }

    public function findEnrollment(string $codeHash): ?array
    {
        return $this->one(
            'SELECT e.id::text,e.device_id::text AS "deviceId",e.expires_at::text AS "expiresAt",e.used_at::text AS "usedAt"
            FROM device_management.device_enrollments e WHERE e.code_hash=:hash',
            [':hash' => $codeHash],
        );
    }

    public function confirmEnrollment(string $enrollmentId, string $deviceId, string $credentialHash): array
    {
        return $this->db->transaction(function () use ($enrollmentId, $deviceId, $credentialHash): array {
            $enrollment = $this->one(
                'SELECT id::text,device_id::text AS "deviceId",expires_at::text AS "expiresAt",used_at::text AS "usedAt"
                FROM device_management.device_enrollments WHERE id=CAST(:id AS uuid) FOR UPDATE',
                [':id' => $enrollmentId],
            );
            if ($enrollment === null || $enrollment['deviceId'] !== $deviceId) {
                throw new DeviceError(404, 'not_found');
            }
            if ($enrollment['usedAt'] !== null
                || new DateTimeImmutable((string) $enrollment['expiresAt']) <= new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
                throw new DeviceError(409, 'enrollment_invalid');
            }
            $device = $this->one(
                "SELECT id::text,enrollment_state AS \"enrollmentState\" FROM device_management.devices
                WHERE id=CAST(:device AS uuid) FOR UPDATE",
                [':device' => $deviceId],
            );
            if ($device === null || $device['enrollmentState'] === 'revoked') {
                throw new DeviceError(409, 'device_revoked');
            }
            $this->db->createCommand(
                'UPDATE device_management.device_enrollments SET used_at=now() WHERE id=CAST(:id AS uuid)',
                [':id' => $enrollmentId],
            )->execute();
            // Re-enrollment rotates the device key: previous active credentials stop working immediately.
            $this->db->createCommand(
                'UPDATE device_management.device_credentials SET revoked_at=now()
                WHERE device_id=CAST(:device AS uuid) AND revoked_at IS NULL',
                [':device' => $deviceId],
            )->execute();
            $credential = $this->db->createCommand(
                'INSERT INTO device_management.device_credentials(device_id,credential_hash)
                VALUES(CAST(:device AS uuid),:hash) RETURNING id::text',
                [':device' => $deviceId, ':hash' => $credentialHash],
            )->queryScalar();
            $this->db->createCommand(
                "UPDATE device_management.devices SET enrollment_state='confirmed',
                status=CASE WHEN status='AVAILABLE' THEN 'OFFLINE' ELSE status END,
                last_seen_at=NULL,agent_state='{}',state_version=state_version+1 WHERE id=CAST(:device AS uuid)",
                [':device' => $deviceId],
            )->execute();
            $this->publishDeviceUpdate($deviceId);
            return ['deviceId' => $deviceId, 'credentialId' => (string) $credential];
        });
    }

    public function credentialDevice(string $credentialHash): ?array
    {
        return $this->one(
            'SELECT c.device_id::text AS "deviceId",c.id::text AS "credentialId",d.organization_id::text AS "organizationId",
            d.owner_account_id::text AS "ownerAccountId",d.status,d.enrollment_state AS "enrollmentState"
            FROM device_management.device_credentials c JOIN device_management.devices d ON d.id=c.device_id
            WHERE c.credential_hash=:hash AND c.revoked_at IS NULL AND d.enrollment_state<>\'revoked\'',
            [':hash' => $credentialHash],
        );
    }

    public function revokeDevice(Scope $scope, string $deviceId): void
    {
        $this->db->transaction(function () use ($scope, $deviceId): void {
            $this->lockOwnedDevice($scope, $deviceId, null);
            if ($this->activeSession($deviceId) !== null) {
                throw new DeviceError(409, 'device_busy');
            }
            $this->db->createCommand(
                "UPDATE device_management.devices SET enrollment_state='revoked',state_version=state_version+1
                WHERE id=CAST(:device AS uuid) AND organization_id=CAST(:org AS uuid) AND owner_account_id=CAST(:actor AS uuid)",
                [...self::owner($scope), ':device' => $deviceId],
            )->execute();
            $this->db->createCommand(
                'UPDATE device_management.device_credentials SET revoked_at=now()
                 WHERE device_id=CAST(:device AS uuid) AND revoked_at IS NULL',
                [':device' => $deviceId],
            )->execute();
            $this->publishDeviceUpdate($deviceId);
            $this->notifications?->notify(
                organizationId: $scope->organizationId,
                personId: $scope->personId,
                request: new NotificationRequest(
                    category: 'devices',
                    kind: 'device_revoked',
                    title: 'Device access revoked',
                    resourceType: 'device',
                    resourceId: $deviceId,
                    resourcePath: '/devices',
                    eventKey: 'device:revoked:' . $deviceId,
                    priority: 'high',
                    accountId: $scope->accountId,
                ),
            );
        });
    }

    public function heartbeat(string $deviceId, string $state): void
    {
        $this->db->transaction(function () use ($deviceId, $state): void {
            // Serialize readiness with enrollment and assignment. Compare JSONB, not wire key order.
            $change = $this->one(
                "WITH previous AS (
                    SELECT id, status, last_seen_at, agent_state FROM device_management.devices
                    WHERE id=CAST(:device AS uuid) AND enrollment_state='confirmed' FOR UPDATE
                )
                UPDATE device_management.devices target
                SET last_seen_at=clock_timestamp(), agent_state=d.agent_state,
                    status=CASE WHEN previous.status IN ('OFFLINE','AVAILABLE') AND NOT EXISTS (
                        SELECT 1 FROM device_management.device_sessions s WHERE s.device_id=target.id AND s.status<>'CLOSED'
                    ) THEN CASE WHEN " . self::AGENT_READY . " THEN 'AVAILABLE' ELSE 'OFFLINE' END ELSE previous.status END
                FROM previous CROSS JOIN (SELECT CAST(:state AS jsonb) AS agent_state) d
                WHERE target.id=previous.id
                RETURNING previous.last_seen_at IS NULL
                    OR previous.last_seen_at < target.last_seen_at - interval '90 seconds'
                    OR previous.agent_state IS DISTINCT FROM target.agent_state
                    OR previous.status IS DISTINCT FROM target.status AS changed",
                [':device' => $deviceId, ':state' => $state],
            );
            if ($change === null) {
                throw new DeviceError(409, 'device_revoked');
            }
            if ($change['changed']) {
                $this->db->createCommand(
                    'INSERT INTO device_management.device_heartbeats(device_id,received_at,state)
                     SELECT id,last_seen_at,agent_state FROM device_management.devices WHERE id=CAST(:device AS uuid)',
                    [':device' => $deviceId],
                )->execute();
                $this->publishDeviceUpdate($deviceId);
            }
        });
    }

    private function publishDeviceUpdate(string $deviceId): void
    {
        if ($this->realtime === null) {
            return;
        }
        $device = $this->one(
            'SELECT organization_id::text AS org, owner_account_id::text AS account, owner_person_id::text AS person
             FROM device_management.devices WHERE id=CAST(:device AS uuid)',
            [':device' => $deviceId],
        );
        if ($device === null) {
            return;
        }
        $owner = $this->accounts?->findById((string) $device['account']);
        if ($owner === null || $owner->status !== 'active' || $owner->personId === null || $owner->personId !== $device['person']) {
            return;
        }
        $this->realtime->publish(
            organizationId: (string) $device['org'],
            channel: 'user:' . $owner->personId,
            eventType: 'classroom.device.updated',
            payload: ['deviceId' => $deviceId],
            targetPersonIds: [$owner->personId],
            aggregateType: 'device',
            aggregateId: $deviceId,
        );
    }

    public function activeSession(string $deviceId): ?array
    {
        return $this->one(
            "SELECT s.id::text,s.student_id::text AS \"studentId\",s.status,s.desired_status AS \"desiredStatus\",
            s.started_at::text AS \"startedAt\",s.organization_id::text AS \"organizationId\"
            FROM device_management.device_sessions s WHERE s.device_id=CAST(:device AS uuid) AND s.status<>'CLOSED'
            ORDER BY s.created_at DESC LIMIT 1",
            [':device' => $deviceId],
        );
    }

    public function startSession(Scope $scope, string $deviceId, string $studentId, array $student, ?int $stateVersion = null): array
    {
        return $this->db->transaction(function () use ($scope, $deviceId, $studentId, $student, $stateVersion): array {
            // Hold the roster link through both inserts. An erasure which won
            // the lock may have removed it since the access check.
            $owner = $this->students?->lockOwner($scope->organizationId, $studentId, $scope->accountId);
            if ($owner === null || $owner['personId'] !== ($student['personId'] ?? null)) {
                throw new DeviceError(404, 'not_found');
            }
            // Erasure and archiving lock the classroom before its computers.
            // Check placement again once the computer itself is locked.
            $params = [...self::owner($scope), ':id' => $deviceId];
            $classroom = $this->one(
                'SELECT c.id::text, c.archived_at IS NOT NULL AS archived
                 FROM device_management.classrooms c
                 JOIN device_management.devices d ON ' . self::CLASSROOM_MATCH . '
                 WHERE ' . self::where('d') . ' AND d.id = CAST(:id AS uuid) FOR SHARE OF c',
                $params,
            );
            $device = $this->one(
                self::DEVICE . ' WHERE ' . self::where('d') . ' AND d.id=CAST(:id AS uuid) FOR UPDATE OF d',
                $params,
            ) ?? throw new DeviceError(404, 'not_found');
            self::assertDeviceStateVersion($device, $stateVersion);
            if ($device['enrollmentState'] === 'revoked') {
                throw new DeviceError(409, 'device_revoked');
            }
            if ($device['enrollmentState'] !== 'confirmed') {
                throw new DeviceError(409, 'device_not_confirmed');
            }
            if ($device['classroomId'] !== ($classroom['id'] ?? null)) {
                throw new DeviceError(409, 'state_version_conflict');
            }
            if ($classroom['archived'] ?? false) {
                throw new DeviceError(409, 'classroom_archived');
            }
            $existing = $this->activeSession($deviceId);
            if ($existing !== null) {
                if (SessionTransitions::isTransitionBlocking((string) $existing['status'])) {
                    throw new DeviceError(409, 'sync_pending');
                }
                throw new DeviceError(409, 'device_busy');
            }
            if ($device['status'] !== 'AVAILABLE' || $device['lastSeenAt'] === null || new DateTimeImmutable((string) $device['lastSeenAt']) < new DateTimeImmutable('-90 seconds')) {
                throw new DeviceError(409, 'device_not_ready');
            }
            $session = $this->one(
                'INSERT INTO device_management.device_sessions(device_id,student_id,organization_id,owner_account_id,classroom_id,status,desired_status)
                VALUES(CAST(:device AS uuid),CAST(:student AS uuid),CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:classroom AS uuid),\'AUTHORIZED\',\'AUTHORIZED\')
                RETURNING id::text,device_id::text AS "deviceId",student_id::text AS "studentId",status,desired_status AS "desiredStatus",
                started_at::text AS "startedAt"',
                [...self::owner($scope), ':device' => $deviceId, ':student' => $studentId, ':classroom' => $device['classroomId'] ?? null],
            ) ?? throw new DeviceError(409, 'device_busy');
            $this->db->createCommand("UPDATE device_management.devices SET status='RESERVED',state_version=state_version+1 WHERE id=CAST(:device AS uuid)", [':device' => $deviceId])->execute();
            $this->queueCommand($deviceId, 'start_session', [
                'sessionId' => (string) $session['id'], 'studentId' => $studentId,
            ], (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+15 minutes')->format(DateTimeImmutable::ATOM));
            $this->publishDeviceUpdate($deviceId);
            return [...$session, 'studentPersonId' => $student['personId'], 'studentName' => $student['name']];
        });
    }

    public function session(Scope $scope, string $deviceId, string $sessionId): ?array
    {
        return $this->one(
            'SELECT s.id::text,s.device_id::text AS "deviceId",s.student_id::text AS "studentId",s.status,
            s.desired_status AS "desiredStatus",s.started_at::text AS "startedAt",s.ended_at::text AS "endedAt"
            FROM device_management.device_sessions s JOIN device_management.devices d ON d.id=s.device_id
            WHERE ' . self::where('d') . ' AND s.device_id=CAST(:device AS uuid) AND s.id=CAST(:session AS uuid)',
            [...self::owner($scope), ':device' => $deviceId, ':session' => $sessionId],
        );
    }

    public function requestSessionEnd(Scope $scope, string $deviceId, string $sessionId): void
    {
        $this->db->transaction(function () use ($scope, $deviceId, $sessionId): void {
            // Keep the same device-first lock order as agent state transitions.
            $this->one(
                'SELECT d.id::text FROM device_management.devices d WHERE ' . self::where('d') . '
                AND d.id=CAST(:device AS uuid) FOR UPDATE',
                [...self::owner($scope), ':device' => $deviceId],
            ) ?? throw new DeviceError(404, 'not_found');
            $session = $this->one(
                'SELECT id::text,status,desired_status AS "desiredStatus" FROM device_management.device_sessions
                WHERE device_id=CAST(:device AS uuid) AND id=CAST(:session AS uuid) AND organization_id=CAST(:org AS uuid)
                AND owner_account_id=CAST(:actor AS uuid) FOR UPDATE',
                [...self::owner($scope), ':device' => $deviceId, ':session' => $sessionId],
            ) ?? throw new DeviceError(404, 'not_found');
            if (SessionTransitions::terminal((string) $session['status'])) {
                return;
            }
            if ($session['desiredStatus'] === 'ENDING') {
                return; // The command is redelivered until acknowledged; do not duplicate it.
            }
            if ($session['status'] !== 'ACTIVE') {
                throw new DeviceError(409, 'session_not_active');
            }
            $this->db->createCommand(
                "UPDATE device_management.device_sessions SET desired_status='ENDING' WHERE id=CAST(:session AS uuid)",
                [':session' => $sessionId],
            )->execute();
            $this->db->createCommand('UPDATE device_management.devices SET state_version=state_version+1 WHERE id=CAST(:device AS uuid)', [':device' => $deviceId])->execute();
            $this->queueCommand(
                $deviceId,
                'end_session',
                ['sessionId' => $sessionId],
                (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+15 minutes')->format(DateTimeImmutable::ATOM),
            );
            $this->publishDeviceUpdate($deviceId);
        });
    }

    public function transitionSession(string $deviceId, string $sessionId, string $status, array $evidence = []): array
    {
        return $this->db->transaction(function () use ($deviceId, $sessionId, $status, $evidence): array {
            $device = $this->one(
                'SELECT d.owner_account_id::text AS account, d.owner_person_id::text AS person
                 FROM device_management.devices d
                 WHERE d.id = CAST(:device AS uuid) FOR UPDATE OF d',
                [':device' => $deviceId],
            ) ?? throw new DeviceError(404, 'not_found');
            $session = $this->one(
                'SELECT id::text,status,desired_status AS "desiredStatus",organization_id::text AS "organizationId",student_id::text AS "studentId" FROM device_management.device_sessions
                WHERE device_id=CAST(:device AS uuid) AND id=CAST(:session AS uuid) FOR UPDATE',
                [':device' => $deviceId, ':session' => $sessionId],
            ) ?? throw new DeviceError(404, 'not_found');
            $current = (string) $session['status'];
            if (!SessionTransitions::allowed($current, $status)) {
                throw new DeviceError(409, 'invalid_transition');
            }
            SessionEvidence::assertTransition($status, $evidence, $this->allowTestAdapter);
            if ($current === $status) {
                if (!SessionTransitions::terminal($status)) {
                    $this->db->createCommand('UPDATE device_management.device_sessions SET evidence=evidence || CAST(:evidence AS jsonb) WHERE id=CAST(:session AS uuid)', [':evidence' => json_encode((object) $evidence, JSON_THROW_ON_ERROR), ':session' => $sessionId])->execute();
                }
                return ['sessionId' => $sessionId, 'deviceId' => $deviceId, 'status' => $status];
            }
            if (in_array($status, ['ENDING', 'SYNCING_OUT'], true) && $session['desiredStatus'] !== 'ENDING') {
                throw new DeviceError(409, 'end_not_requested');
            }
            if ($status === 'CLOSED' && $current !== 'CLEANUP') {
                throw new DeviceError(409, 'storage_not_confirmed');
            }
            if (in_array($status, ['STORAGE_CONFIRMED', 'CLEANUP', 'CLOSED'], true)) {
                $this->assertStorageConfirmed($deviceId, $session);
            }
            $endedAt = SessionTransitions::terminal($status) ? 'now()' : 'NULL';
            $this->db->createCommand(
                "UPDATE device_management.device_sessions SET status=:status,ended_at=$endedAt,desired_status=:desired,evidence=evidence || CAST(:evidence AS jsonb)
                WHERE id=CAST(:session AS uuid)",
                [':status' => $status, ':session' => $sessionId, ':evidence' => json_encode((object) $evidence, JSON_THROW_ON_ERROR),
                    ':desired' => SessionTransitions::terminal($status) ? $status : $session['desiredStatus']],
            )->execute();
            $deviceStatus = match ($status) {
                'AUTHORIZED', 'PREPARING' => 'RESERVED',
                'WINDOWS_PROFILE_READY' => 'PREPARING',
                'SYNCING_IN' => 'SYNCING_IN',
                'ACTIVE' => 'ACTIVE',
                'ENDING', 'SYNCING_OUT' => 'SYNCING_OUT',
                'STORAGE_CONFIRMED', 'CLEANUP' => 'CLEANUP',
                'SYNC_PENDING' => 'RECOVERY_REQUIRED',
                'RECOVERY_REQUIRED' => 'RECOVERY_REQUIRED',
                'FAILED' => 'ERROR',
                default => 'AVAILABLE',
            };
            $this->db->createCommand(
                "UPDATE device_management.devices SET status=:status,state_version=state_version+1 WHERE id=CAST(:device AS uuid)",
                [':status' => $deviceStatus, ':device' => $deviceId],
            )->execute();
            $this->recordEvent($deviceId, 'session_state', ['sessionId' => $sessionId, 'from' => $current, 'status' => $status]);
            $owner = $this->accounts?->findById((string) $device['account']);
            if ($owner !== null && $owner->status === 'active'
                && $owner->personId !== null && $owner->personId === $device['person']) {
                $person = $owner->personId;
                $org = (string) $session['organizationId'];
                $this->realtime?->publish(
                    organizationId: $org,
                    channel: 'user:' . $person,
                    eventType: 'classroom.session.updated',
                    payload: ['deviceId' => $deviceId, 'sessionId' => $sessionId, 'status' => $status],
                    targetPersonIds: [$person],
                    aggregateType: 'classroom.session',
                    aggregateId: $sessionId,
                );
                if (in_array($status, ['FAILED', 'RECOVERY_REQUIRED'], true)) {
                    $this->notifications?->notify(
                        organizationId: $org,
                        personId: $person,
                        request: new NotificationRequest(
                            category: 'devices',
                            kind: 'classroom_session_needs_attention',
                            title: 'Classroom session needs attention',
                            resourceType: 'classroom.session',
                            resourceId: $sessionId,
                            resourcePath: '/devices',
                            eventKey: 'classroom-session:' . $sessionId . ':' . $status,
                            priority: 'high',
                            accountId: (string) $device['account'],
                        ),
                    );
                }
            }
            return ['sessionId' => $sessionId, 'deviceId' => $deviceId, 'status' => $status];
        });
    }

    private function assertStorageConfirmed(string $deviceId, array $session): void
    {
        if ($this->storage?->hasConfirmedDeviceSync(
            $deviceId,
            (string) $session['id'],
            (string) $session['organizationId'],
            (string) $session['studentId'],
        ) !== true) {
            throw new DeviceError(409, 'storage_not_confirmed');
        }
    }

    /** Commands are part of a session transition and share its transaction and locks.
     * @return array<string,mixed>
     */
    private function queueCommand(string $deviceId, string $kind, array $payload, string $expiresAt): array
    {
        return $this->one(
            'INSERT INTO device_management.device_commands(device_id,kind,payload,expires_at)
            VALUES(CAST(:device AS uuid),:kind,CAST(:payload AS jsonb),:expires)
            RETURNING id::text,device_id::text AS "deviceId",kind,payload,expires_at::text AS "expiresAt",state',
            [':device' => $deviceId, ':kind' => $kind,
                ':payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), ':expires' => $expiresAt],
        ) ?? throw new DeviceError(409, 'write_not_confirmed');
    }

    public function pendingCommands(string $deviceId): array
    {
        return $this->db->transaction(function () use ($deviceId): array {
            $this->db->createCommand(
                "UPDATE device_management.device_commands SET state='expired'
                WHERE device_id=CAST(:device AS uuid) AND state IN ('queued','delivered') AND expires_at<now()",
                [':device' => $deviceId],
            )->execute();
            // A poll must not overwrite the expiration written by a concurrent cancellation.
            $commands = $this->all(
                "SELECT id::text,kind,payload,expires_at::text AS \"expiresAt\",state FROM device_management.device_commands
                WHERE device_id=CAST(:device AS uuid)
                AND (state='queued' OR (state='delivered' AND delivered_at < now() - interval '30 seconds'))
                ORDER BY id LIMIT 20 FOR UPDATE",
                [':device' => $deviceId],
            );
            foreach ($commands as $command) {
                // Every delivery, including a retry after a lost acknowledgment,
                // starts a fresh interval before this command may be sent again.
                $this->db->createCommand(
                    "UPDATE device_management.device_commands SET state='delivered',delivered_at=now() WHERE id=CAST(:id AS uuid)",
                    [':id' => $command['id']],
                )->execute();
            }
            return $commands;
        });
    }

    public function command(string $deviceId, string $commandId): ?array
    {
        return $this->one(
            'SELECT id::text,kind,payload,state,expires_at::text AS "expiresAt" FROM device_management.device_commands
            WHERE device_id=CAST(:device AS uuid) AND id=CAST(:command AS uuid)',
            [':device' => $deviceId, ':command' => $commandId],
        );
    }

    public function acknowledgeCommand(string $deviceId, string $commandId): array
    {
        return $this->db->transaction(function () use ($deviceId, $commandId): array {
            $command = $this->one(
                'SELECT id::text,state,expires_at::text AS "expiresAt" FROM device_management.device_commands
                WHERE device_id=CAST(:device AS uuid) AND id=CAST(:command AS uuid) FOR UPDATE',
                [':device' => $deviceId, ':command' => $commandId],
            ) ?? throw new DeviceError(404, 'not_found');
            if ($command['state'] === 'acknowledged') {
                return ['commandId' => $commandId, 'acknowledged' => true];
            }
            if ($command['state'] === 'expired' || new DateTimeImmutable((string) $command['expiresAt']) <= new DateTimeImmutable()) {
                throw new DeviceError(409, 'command_expired');
            }
            $this->db->createCommand(
                "UPDATE device_management.device_commands SET state='acknowledged',acknowledged_at=now()
                WHERE id=CAST(:command AS uuid)",
                [':command' => $commandId],
            )->execute();
            $this->publishDeviceUpdate($deviceId);
            return ['commandId' => $commandId, 'acknowledged' => true];
        });
    }

    public function recordEvent(string $deviceId, string $kind, array $payload): void
    {
        $this->db->transaction(function () use ($deviceId, $kind, $payload): void {
            $this->db->createCommand(
                'INSERT INTO device_management.device_events(device_id,kind,payload,created_at) VALUES(CAST(:device AS uuid),:kind,CAST(:payload AS jsonb),clock_timestamp())',
                [':device' => $deviceId, ':kind' => $kind, ':payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            )->execute();
            if (in_array($kind, ['agent_error', 'session_error', 'assignment_cancelled', 'recovery_requested'], true)) {
                $this->publishDeviceUpdate($deviceId);
            }
        });
    }

    public function deviceEvents(Scope $scope, string $deviceId, int $offset): array
    {
        $rows = $this->all(
            'SELECT e.id::text,e.kind,e.payload,e.created_at::text AS "createdAt" FROM device_management.device_events e
            JOIN device_management.devices d ON d.id=e.device_id
            WHERE ' . self::where('d') . ' AND e.device_id=CAST(:device AS uuid)
            ORDER BY e.id DESC LIMIT 51 OFFSET :offset',
            [...self::owner($scope), ':device' => $deviceId, ':offset' => $offset],
        );
        return array_map(DeviceDiagnostics::event(...), $rows);
    }

    /** @return array<string,mixed> */
    public function agentInfo(string $deviceId): array
    {
        return $this->one('SELECT d.id::text,d.number,d.name,d.enrollment_state AS "enrollmentState",c.name AS "classroomName"
            FROM device_management.devices d LEFT JOIN device_management.classrooms c ON c.id=d.classroom_id
            WHERE d.id=CAST(:device AS uuid)', [':device' => $deviceId]) ?? throw new DeviceError(404, 'not_found');
    }

    /** @return list<array<string,mixed>> */
    public function commands(Scope $scope, string $deviceId, int $offset = 0): array
    {
        $rows = $this->all(
            'SELECT c.id::text,c.kind,c.payload,c.state AS status,c.created_at::text AS "createdAt",
            c.expires_at::text AS "expiresAt",c.acknowledged_at::text AS "acknowledgedAt"
            FROM device_management.device_commands c JOIN device_management.devices d ON d.id=c.device_id
            WHERE ' . self::where('d') . ' AND d.id=CAST(:device AS uuid) ORDER BY c.created_at DESC,c.id DESC LIMIT 51 OFFSET :offset',
            [...self::owner($scope), ':device' => $deviceId, ':offset' => $offset],
        );
        return array_map(DeviceDiagnostics::command(...), $rows);
    }

    /** @return array<string,mixed> */
    public function lifecycleDetails(Scope $scope, string $deviceId): array
    {
        $device = $this->device($scope, $deviceId) ?? throw new DeviceError(404, 'not_found');
        $session = $this->activeSession($deviceId);
        $row = $this->one('SELECT agent_state,evidence FROM device_management.devices d
            LEFT JOIN device_management.device_sessions s ON s.id=(SELECT id FROM device_management.device_sessions
                WHERE device_id=d.id AND status<>\'CLOSED\' ORDER BY created_at DESC LIMIT 1)
            WHERE d.id=CAST(:device AS uuid)', [':device' => $deviceId]) ?? [];
        $decode = static function (mixed $value): array {
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                return is_array($decoded) ? $decoded : [];
            }
            return is_array($value) ? $value : [];
        };
        $state = $decode($row['agent_state'] ?? null);
        $evidence = $decode($row['evidence'] ?? null);
        $error = $this->one("SELECT payload,created_at::text AS at FROM device_management.device_events
            WHERE device_id=CAST(:device AS uuid) AND kind IN ('agent_error','session_error') ORDER BY created_at DESC,id DESC LIMIT 1", [':device' => $deviceId]);
        $payload = $decode($error['payload'] ?? null);
        $lastError = DeviceDiagnostics::error($evidence['error'] ?? ($error === null ? null : [
            'code' => $payload['code'] ?? $payload['message'] ?? null,
            'at' => (new DateTimeImmutable((string) $error['at']))->format(DateTimeImmutable::ATOM),
        ]));
        $online = $device['enrollmentState'] === 'confirmed' && $device['lastSeenAt'] !== null
            && new DateTimeImmutable((string) $device['lastSeenAt']) >= new DateTimeImmutable('-90 seconds');
        $archived = $device['classroomId'] !== null && ($this->classroom($scope, (string) $device['classroomId'])['archivedAt'] ?? null) !== null;
        $recovery = $session !== null && in_array($session['status'], ['SYNC_PENDING','RECOVERY_REQUIRED','FAILED'], true);
        return ['activeSession' => $session === null ? null : [
            'id' => $session['id'], 'status' => $session['status'], 'desiredStatus' => $session['desiredStatus'],
        ],
            'availableActions' => \App\DeviceManagement\Application\DeviceAvailableActions::forDevice($device, $session, $online, $archived),
            'commands' => array_slice($this->commands($scope, $deviceId), 0, 50),
            'progress' => DeviceDiagnostics::progress($evidence['progress'] ?? $state['progress'] ?? null),
            'lastError' => $lastError, 'recovery' => $recovery ? ['required' => true, 'reason' => $session['status'], 'retryAllowed' => $online] : null,
            'stateVersion' => (int) $device['stateVersion'], 'online' => $online,
            'agentVersion' => DeviceDiagnostics::version($state['version'] ?? null),
            'testAdapter' => $this->allowTestAdapter && ($evidence['testAdapter'] ?? false) === true];
    }

    private function lockOwnedDevice(Scope $scope, string $deviceId, ?int $stateVersion = null): array
    {
        $device = $this->one(
            self::DEVICE . ' WHERE ' . self::where('d') . ' AND d.id=CAST(:device AS uuid) FOR UPDATE OF d',
            [...self::owner($scope), ':device' => $deviceId],
        ) ?? throw new DeviceError(404, 'not_found');
        if ($device['enrollmentState'] === 'revoked') {
            throw new DeviceError(409, 'device_revoked');
        }
        self::assertDeviceStateVersion($device, $stateVersion);
        return $device;
    }

    private static function assertDeviceStateVersion(array $device, ?int $stateVersion): void
    {
        if ($stateVersion !== null && (int) $device['stateVersion'] !== $stateVersion) {
            throw new DeviceError(409, 'state_version_conflict');
        }
    }

    /** @return array<string,mixed> */
    public function cancelAssignment(Scope $scope, string $deviceId, string $sessionId, ?int $stateVersion): array
    {
        return $this->db->transaction(function () use ($scope, $deviceId, $sessionId, $stateVersion): array {
            // Take the same locks in the same order as the agent's AUTHORIZED -> PREPARING transition.
            $device = $this->lockOwnedDevice($scope, $deviceId);
            $session = $this->one(
                'SELECT status,evidence->>\'cleanupDone\' AS "cleanupDone" FROM device_management.device_sessions
                WHERE device_id=CAST(:device AS uuid) AND id=CAST(:session AS uuid) AND organization_id=CAST(:org AS uuid)
                AND owner_account_id=CAST(:actor AS uuid) FOR UPDATE',
                [...self::owner($scope), ':device' => $deviceId, ':session' => $sessionId],
            ) ?? throw new DeviceError(404, 'not_found');
            if ($session['status'] === 'CLOSED') {
                // Real completion has validated cleanup evidence. Check the recorded result before the stale version
                // on a cancellation retry, as the original write already advanced the version.
                $cancelled = $session['cleanupDone'] !== 'true' && $this->one(
                    "SELECT 1 FROM device_management.device_events
                    WHERE device_id=CAST(:device AS uuid) AND kind='assignment_cancelled' AND payload->>'sessionId'=:session
                    LIMIT 1",
                    [':device' => $deviceId, ':session' => $sessionId],
                ) !== null;
                if ($cancelled) {
                    return ['sessionId' => $sessionId, 'cancelled' => true];
                }
            }
            if ($session['status'] !== 'AUTHORIZED') {
                throw new DeviceError(409, 'assignment_already_started');
            }
            self::assertDeviceStateVersion($device, $stateVersion);
            $this->db->createCommand("UPDATE device_management.device_sessions SET status='CLOSED',desired_status='CLOSED',ended_at=now()
                WHERE id=CAST(:session AS uuid)", [':session' => $sessionId])->execute();
            $this->db->createCommand(
                "UPDATE device_management.device_commands SET state='expired' WHERE device_id=CAST(:device AS uuid)
                AND kind='start_session' AND payload->>'sessionId'=:session AND state IN ('queued','delivered')",
                [':device' => $deviceId, ':session' => $sessionId],
            )->execute();
            $this->db->createCommand("UPDATE device_management.devices SET status='OFFLINE',state_version=state_version+1 WHERE id=CAST(:device AS uuid)", [':device' => $deviceId])->execute();
            $this->recordEvent($deviceId, 'assignment_cancelled', ['sessionId' => $sessionId]);
            return ['sessionId' => $sessionId, 'cancelled' => true];
        });
    }

    /** @return array<string,mixed> */
    public function retryRecovery(Scope $scope, string $deviceId, ?int $stateVersion): array
    {
        return $this->db->transaction(function () use ($scope, $deviceId, $stateVersion): array {
            $this->lockOwnedDevice($scope, $deviceId, $stateVersion);
            $session = $this->activeSession($deviceId) ?? throw new DeviceError(404, 'not_found');
            if (!in_array($session['status'], ['SYNC_PENDING','RECOVERY_REQUIRED','FAILED'], true)) {
                throw new DeviceError(409, 'recovery_not_required');
            }
            $this->db->createCommand("UPDATE device_management.device_sessions SET status=CASE WHEN status='FAILED' THEN 'RECOVERY_REQUIRED' ELSE status END,desired_status='ENDING',ended_at=NULL
                WHERE id=CAST(:session AS uuid)", [':session' => $session['id']])->execute();
            $command = $this->one(
                "SELECT id::text FROM device_management.device_commands WHERE device_id=CAST(:device AS uuid)
                AND kind='end_session' AND payload->>'sessionId'=:session AND state IN ('queued','delivered') AND expires_at>now()",
                [':device' => $deviceId, ':session' => $session['id']],
            );
            if ($command === null) {
                $command = $this->queueCommand($deviceId, 'end_session', ['sessionId' => $session['id']], (new DateTimeImmutable('+15 minutes'))->format(DateTimeImmutable::ATOM));
            }
            $this->db->createCommand(
                'UPDATE device_management.device_commands SET authorized_by_account_id=CAST(:actor AS uuid) WHERE id=CAST(:command AS uuid)',
                [':actor' => $scope->accountId, ':command' => $command['id']],
            )->execute();
            $this->db->createCommand('UPDATE device_management.devices SET state_version=state_version+1 WHERE id=CAST(:device AS uuid)', [':device' => $deviceId])->execute();
            $this->recordEvent($deviceId, 'recovery_requested', ['sessionId' => $session['id']]);
            return ['sessionId' => $session['id'], 'retrying' => true];
        });
    }

    /** @return array<string,mixed> */
    public function requestLocalSessionEnd(string $deviceId, string $sessionId): array
    {
        $device = $this->one('SELECT organization_id::text AS org,owner_account_id::text AS actor,owner_person_id::text AS person
            FROM device_management.devices WHERE id=CAST(:device AS uuid) AND enrollment_state=\'confirmed\'', [':device' => $deviceId])
            ?? throw new DeviceError(404, 'not_found');
        $active = $this->activeSession($deviceId);
        if ($active === null || $active['id'] !== $sessionId || $active['status'] !== 'ACTIVE') {
            throw new DeviceError(409, 'session_not_active');
        }
        $scope = new Scope((string) $device['org'], (string) $device['actor'], (string) $device['person'], 'ru-RU', 'UTC');
        $this->requestSessionEnd($scope, $deviceId, $sessionId);
        $this->recordEvent($deviceId, 'local_end_requested', ['sessionId' => $sessionId]);
        return ['sessionId' => $sessionId, 'ending' => true];
    }

}
