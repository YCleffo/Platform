<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;

final readonly class SearchQuery
{
    public const MAX_RESULTS = 200;

    /**
     * @param list<string> $permissions
     * @param array<string,array<string,true>> $modulesByOrganization
     */
    public function __construct(
        public string $query,
        public string $likePattern,
        public ?string $category,
        public string $scope,
        public int $limit,
        public int $offset,
        public AuthenticatedIdentity $identity,
        public string $organizationId,
        public string $accountId,
        public string $personId,
        public array $permissions,
        public bool $isSuperadmin,
        public bool $isOrgAdmin,
        private array $modulesByOrganization,
        public string $locale,
        public ?string $entityType = null,
    ) {}

    public function hasPermission(string $code): bool
    {
        return $this->isSuperadmin || in_array($code, $this->permissions, true);
    }

    public function isModuleEnabled(string $code): bool
    {
        return isset($this->modulesByOrganization[$this->organizationId][$code]);
    }

    /** @return list<string> */
    public function organizationIds(string ...$requiredModules): array
    {
        $allowed = [];
        foreach ($this->modulesByOrganization as $organization => $enabled) {
            foreach ($requiredModules as $code) {
                if (!isset($enabled[$code])) {
                    continue 2;
                }
            }
            $allowed[] = $organization;
        }
        return $allowed;
    }

    public function fetchLimit(): int
    {
        return min(self::MAX_RESULTS, $this->offset + $this->limit);
    }
}
