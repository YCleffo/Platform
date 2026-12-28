<?php

declare(strict_types=1);

namespace App\Education\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

/** Historical records remain discoverable independently of the learner's current enrollment. */
final readonly class StudentPrivacyDirectory
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return list<string> */
    public function ids(string $person, bool $forErasure = false): array
    {
        if ($forErasure && $this->db->getTransaction() === null) {
            throw new \LogicException('Student erasure locks require a transaction.');
        }
        /** @var list<string> */
        return $this->db->createCommand(
            'SELECT s.id::text FROM education.students s WHERE s.person_id = :person ORDER BY s.id'
                . ($forErasure ? ' FOR UPDATE' : ''),
            [':person' => $person],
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
            'SELECT DISTINCT person_id::text FROM education.students WHERE id = ANY(CAST(:ids AS uuid[])) ORDER BY 1',
            [':ids' => '{' . implode(',', $ids) . '}'],
        )->queryColumn();
    }
}
