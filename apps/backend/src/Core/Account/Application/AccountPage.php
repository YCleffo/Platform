<?php

declare(strict_types=1);

namespace App\Core\Account\Application;

final readonly class AccountPage
{
    /**
     * @param list<AccountView> $items
     * @param list<array{status: string, count: int}>|null $statusCounts
     */
    public function __construct(
        public array $items,
        public int $limit,
        public int $offset,
        public int $total,
        public ?array $statusCounts = null,
    ) {}

    public function toArray(): array
    {
        return [
            'items' => array_map(
                static fn(AccountView $account): array => $account->toArray(),
                $this->items,
            ),
            'pagination' => [
                'limit' => $this->limit,
                'offset' => $this->offset,
                'total' => $this->total,
            ],
            ...($this->statusCounts === null ? [] : ['statusCounts' => $this->statusCounts]),
        ];
    }
}
