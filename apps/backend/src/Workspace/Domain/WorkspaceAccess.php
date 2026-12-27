<?php

declare(strict_types=1);

namespace App\Workspace\Domain;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Organization\Application\Organization;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Workspace\Application\EducationRoleProvider;
use App\Workspace\Application\TrashAccess;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WorkspaceAccess implements TrashAccess
{
    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        private ModuleRepository $modules,
        private ?EducationRoleProvider $education = null,
    ) {}

    public function assertAccess(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $permission = 'workspace.use',
    ): string {
        $personId = $identity->personId;
        if ($personId === null || $personId === '') {
            throw new HttpError(403, 'access_denied');
        }
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        if (!$this->organizations->activeMember($personId, $orgId)) {
            throw new HttpError(403, 'organization_access_denied');
        }
        if (!$this->hasPermission($identity, $permission)) {
            throw new HttpError(403, 'access_denied');
        }
        return $personId;
    }

    public function hasPermission(AuthenticatedIdentity $identity, string $code): bool
    {
        return $this->permissions->hasPermission($identity->accountId, $code);
    }

    public function isSuperadmin(AuthenticatedIdentity $identity): bool
    {
        return $identity->hasRole('core.superadmin');
    }

    public function isOrgAdmin(AuthenticatedIdentity $identity): bool
    {
        return $identity->hasRole('core.superadmin')
            || $identity->hasRole('core.admin')
            || $this->hasPermission($identity, 'workspace.manage');
    }

    /** Call after assertAccess has verified active membership in the requested organization. */
    public function canEmptyOrganizationTrash(AuthenticatedIdentity $identity): bool
    {
        if (!$this->permissions->hasExplicitPermission($identity->accountId, 'workspace.trash.empty_organization')) {
            return false;
        }
        foreach ($this->permissions->getRoles($identity->accountId) as $role) {
            if (in_array($role->code, ['core.admin', 'core.superadmin'], true)) {
                return true;
            }
        }

        return false;
    }

    public function isModuleEnabled(string $moduleCode): bool
    {
        return $this->modules->findByCode($moduleCode)?->enabled === true;
    }

    /**
     * Evaluates installation and account rules once per module for the whole search or dashboard.
     * The empty organization is the account-only scope.
     *
     * @param list<string> $organizationIds
     * @return array<string,array<string,true>>
     */
    public function enabledModulesByOrganization(AuthenticatedIdentity $identity, array $organizationIds): array
    {
        $map = array_fill_keys($organizationIds, []);
        foreach ($this->modules->accountFilters() as $code => $allows) {
            if ($this->education === null && in_array($code, ['education', 'device_management'], true)) {
                continue;
            }
            foreach ($organizationIds as $organization) {
                if ($allows($identity->accountId, $organization)) {
                    $map[$organization][$code] = true;
                }
            }
        }
        return $map;
    }

    /** @return list<string> */
    public function permittedOrganizationIds(string $personId): array
    {
        return array_map(
            static fn(Organization $organization): string => strtolower($organization->id),
            $this->organizations->listFor($personId),
        );
    }

    /** @return list<array{id: string, name: string}> */
    public function organizationOptions(AuthenticatedIdentity $identity): array
    {
        // A system identity must never reach listFor(null), which is the admin-wide list.
        if ($identity->personId === null || $identity->personId === '') {
            return [];
        }
        return array_map(
            static fn(Organization $organization): array => ['id' => $organization->id, 'name' => $organization->name],
            $this->organizations->listFor($identity->personId),
        );
    }

    /**
     * Resolves Education actor roles within the organization without leaking or failing when Education is absent.
     *
     * @return array{teacher: bool, student: bool, parent: bool, admin: bool}
     */
    public function educationRoles(AuthenticatedIdentity $identity, string $organizationId, string $personId): array
    {
        $roles = ['teacher' => false, 'student' => false, 'parent' => false];
        if ($this->education !== null && $this->modules->findByCode('education', $identity->accountId, $organizationId)?->enabled === true && $identity->personId === $personId
            && $this->hasPermission($identity, 'education.access')) {
            $roles = $this->education->roles($identity, $organizationId);
        }

        return [...$roles, 'admin' => $this->isOrgAdmin($identity)];
    }

    public function tableExists(string $schemaTable): bool
    {
        $res = $this->db->createCommand('SELECT to_regclass(:tbl) IS NOT NULL', [':tbl' => $schemaTable])->queryScalar();
        return in_array($res, [true, 1, '1', 't'], true);
    }

    /** @return list<string> */
    public function availablePermissionCodes(AuthenticatedIdentity $identity): array
    {
        $codes = [];
        foreach ($this->permissions->getPermissions($identity->accountId) as $perm) {
            $codes[] = $perm->code;
        }
        return array_values(array_unique($codes));
    }
}
