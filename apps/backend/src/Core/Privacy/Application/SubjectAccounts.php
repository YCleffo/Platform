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
     * Each inventory supplies two single-column SELECTs over its own data. Resolve account links
     * before applying the page limit because account order does not imply person order.
     *
     * @param literal-string $people
     * @param literal-string $accounts
     * @return list<string>
     */
    public function referencedSubjects(int $limit, ?string $subject, string $people, string $accounts): array
    {
        /** @var list<string> */
        return $this->db->createCommand(<<<SQL
            WITH people(person_id) AS ({$people}), links(account_id) AS ({$accounts})
            SELECT DISTINCT person_id::text FROM (
                SELECT person_id FROM people
                UNION ALL SELECT a.person_id FROM links l JOIN core.accounts a ON a.id = l.account_id
            ) AS subjects
            WHERE person_id IS NOT NULL AND (CAST(:subject AS uuid) IS NULL OR person_id = CAST(:subject AS uuid))
            ORDER BY 1 LIMIT :limit
            SQL, [':subject' => $subject, ':limit' => $limit])->queryColumn();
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
