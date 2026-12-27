<?php

declare(strict_types=1);

namespace App\Storage\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Module\Application\ModuleRepository;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;

final readonly class StorageAccess
{
    public function __construct(
        private ModuleRepository $modules,
        private EducationAccess $educationAccess,
        private StorageStore $store,
    ) {}

    /**
     * A file change must still invalidate the student's list after a move to trash.
     * @param list<string> $ids
     * @return list<string>
     */
    public function visibleFileIds(AuthenticatedIdentity $identity, string $organization, array $ids, bool $includeDeleted = false): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            return $this->store->visibleFileIds($this->studentScope($identity, $organization), $ids, $includeDeleted);
        } catch (StorageError $error) {
            if (!in_array($error->status, [403, 404], true)) {
                throw $error;
            }
            return [];
        }
    }

    public function studentScope(AuthenticatedIdentity $identity, string $organizationId): StorageScope
    {
        if ($this->modules->findByCode('storage', $identity->accountId, $organizationId)?->enabled !== true) {
            throw new StorageError(404, 'module_unavailable');
        }
        try {
            $scope = $this->educationAccess->studentScope($identity, $organizationId, 'education.student.use');
        } catch (EducationError $error) {
            throw new StorageError($error->status, $error->reason);
        }
        return new StorageScope(
            $scope->organizationId,
            $scope->accountId,
            $scope->personId,
            $scope->locale,
            $scope->timezone,
            (string) $scope->studentId,
        );
    }
}
