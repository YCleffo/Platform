<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

/** Privacy inventory includes disabled and archived accounts as long as the identity link exists. */
final readonly class SubjectAccounts
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return list<string> */
    public function ids(string $person): array
    {
        $scope = new SubjectAccountScope($person);
        /** @var list<string> */
        return $this->db->createCommand(
            "SELECT id::text FROM ({$scope->sql}) accounts ORDER BY 1",
            $scope->params,
        )->queryColumn();
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    public function subjects(array $ids): array
    {
        /** @var list<string> */
        return $this->db->createCommand(
            'SELECT DISTINCT person_id::text FROM core.accounts
             WHERE id = ANY(CAST(:ids AS uuid[])) AND person_id IS NOT NULL ORDER BY 1',
            [':ids' => '{' . implode(',', $ids) . '}'],
        )->queryColumn();
    }
}
