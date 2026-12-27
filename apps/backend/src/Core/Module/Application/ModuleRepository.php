<?php

declare(strict_types=1);

namespace App\Core\Module\Application;

interface ModuleRepository
{
    /** @return list<string> Registered codes, independent of runtime availability. */
    public function codes(): array;

    /** @return list<ModuleView> */
    public function findAll(): array;

    public function findByCode(string $code, ?string $accountId = null, ?string $organizationId = null): ?ModuleView;

    /** @return (\Closure(string, string): bool)|null Account and organization predicate for one batch, or null if unavailable. */
    public function accountFilter(string $code): ?\Closure;

    /** @return array<string,\Closure(string, string): bool> Predicates for all enabled modules, evaluated for each membership. */
    public function accountFilters(): array;

    public function setEnabled(string $code, bool $enabled): ?ModuleStateChange;
}
