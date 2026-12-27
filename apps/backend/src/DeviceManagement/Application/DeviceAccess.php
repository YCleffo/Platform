<?php

declare(strict_types=1);

namespace App\DeviceManagement\Application;

use App\Api\Shared\Uuid;
use App\Core\Account\Application\GetAccount;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Privacy\Application\PrivacyResourceUsePolicy;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationStore;
use App\Education\Application\Scope as EducationScope;
use DateTimeZone;

final readonly class DeviceAccess
{
    public function __construct(
        private ModuleRepository $modules,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        private PrivacyResourceUsePolicy $privacy,
        private GetAccount $accounts,
        private DeviceStore $store,
        private EducationStore $educationStore,
        private EducationAccess $educationAccess,
    ) {}

    public function assertAvailable(AuthenticatedIdentity $identity, ?string $organizationId = null): string
    {
        if ($this->modules->findByCode('device_management', $identity->accountId, $organizationId)?->enabled !== true) {
            throw new DeviceError(404, 'module_unavailable');
        }
        $personId = $identity->personId;
        if ($personId === null || $this->accounts->activePersonId($identity->accountId) !== $personId
            || !$this->organizations->activePerson($personId)
            || !$this->permissions->hasPermission($identity->accountId, 'education.devices.manage')) {
            throw new DeviceError(403, 'access_denied');
        }
        return $personId;
    }

    public function scope(AuthenticatedIdentity $identity, string $organizationId): Scope
    {
        $personId = $this->assertAvailable($identity, $organizationId);
        if (!Uuid::isAnyLine($organizationId)
            || !$this->organizations->activeMember($personId, $organizationId)) {
            throw new DeviceError(403, 'access_denied');
        }
        $timezone = $identity->timezone ?? 'UTC';
        if ($timezone === '') {
            $timezone = 'UTC';
        }
        try {
            new DateTimeZone($timezone);
        } catch (\Exception) {
            throw new DeviceError(422, 'invalid_timezone');
        }
        return new Scope($organizationId, $identity->accountId, $personId, $identity->locale ?? 'ru-RU', $timezone);
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    public function visibleResourceIds(AuthenticatedIdentity $identity, string $organization, string $type, array $ids): array
    {
        if ($ids === [] || !in_array($type, ['device', 'classroom.session'], true)) {
            return [];
        }
        try {
            $scope = $this->scope($identity, $organization);
        } catch (DeviceError $error) {
            if (!in_array($error->status, [403, 404], true)) {
                throw $error;
            }
            return [];
        }
        if ($type === 'device') {
            return $this->store->ownedDeviceIds($scope, $ids);
        }
        $sessions = $this->store->sessionStudents($scope, $ids);
        // Notifications and Realtime carry only the owner's technical session state, even after a student leaves.
        $visible = $this->educationAccess->allowedStudentSubjects(
            $this->studentSubjects($scope, array_values(array_unique($sessions))),
        );
        $subjects = [];
        foreach ($sessions as $sessionId => $studentId) {
            if (isset($visible[$studentId])) {
                $subjects[$sessionId] = $visible[$studentId];
            }
        }
        return array_keys($this->privacy->allowedResources($subjects, 'classroom.session', 'device'));
    }

    /**
     * @param list<string> $ids
     * @return array<string,array{personId:string,name:string}>
     */
    public function visibleStudents(Scope $scope, array $ids, bool $requireStudent = false): array
    {
        return $this->educationAccess->visibleStudents(
            $this->studentSubjects($scope, $ids, $requireStudent),
            $scope->organizationId,
        );
    }

    /**
     * @param list<string> $ids
     * @return array<string,string> Scoped student ID => person ID
     */
    private function studentSubjects(Scope $scope, array $ids, bool $requireStudent = false): array
    {
        $educationScope = new EducationScope(
            $scope->organizationId,
            $scope->accountId,
            $scope->personId,
            $scope->locale,
            $scope->timezone,
        );
        $students = $this->educationStore->studentPersonIds($educationScope, $ids);
        if ($requireStudent && $students === []) {
            throw new DeviceError(404, 'not_found');
        }
        $people = array_values($students);
        $allowed = $this->privacy->allowedResources(array_combine($people, $people), 'device.account', 'device');
        return array_intersect($students, $allowed);
    }

    /**
     * @param array<string,array{personId:string,name:string}> $students
     * @return list<string>|null Null closes access to the page if restrictions changed during the read.
     */
    public function excludedSessions(Scope $scope, array $students): ?array
    {
        $ids = $this->privacy->excludedResources(array_column($students, 'personId'), 'classroom.session', 'device');
        if ($ids === null || $ids === []) {
            return $ids;
        }
        // A restriction belongs to the named subject, even when several students share a device.
        $pairs = [];
        foreach ($this->store->sessionStudents($scope, $ids) as $session => $student) {
            if (isset($students[$student])) {
                $pairs[] = ['subject' => $students[$student]['personId'], 'resource' => $session];
            }
        }
        return array_keys($this->privacy->blockedPairs($pairs, 'classroom.session', 'device'));
    }
}
