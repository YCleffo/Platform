<?php

declare(strict_types=1);

namespace App\Core\Organization\Application;

final readonly class OrganizationPageQuery
{
    public const array SORT_KEYS = ['name', 'code', 'createdAt'];

    public function __construct(
        public int $limit,
        public int $offset,
        public string $search,
        public string $sort,
        public bool $descending,
    ) {}
}
