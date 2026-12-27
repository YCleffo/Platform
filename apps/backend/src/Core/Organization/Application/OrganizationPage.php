<?php

declare(strict_types=1);

namespace App\Core\Organization\Application;

use App\Core\Time\Application\DateTimeFormatter;

final readonly class OrganizationPage
{
    /** @param list<Organization> $items */
    public function __construct(
        public array $items,
        public int $limit,
        public int $offset,
        public int $total,
    ) {}

    public function toArray(): array
    {
        return [
            'items' => array_map(self::serialize(...), $this->items),
            'pagination' => ['limit' => $this->limit, 'offset' => $this->offset, 'total' => $this->total],
        ];
    }

    private static function serialize(Organization $organization): array
    {
        $data = $organization->toArray();
        foreach (['createdAt', 'updatedAt', 'archivedAt'] as $field) {
            if ($data[$field] !== null) {
                $data[$field] = DateTimeFormatter::rfc3339WithMicroseconds($data[$field]);
            }
        }
        return $data;
    }
}
