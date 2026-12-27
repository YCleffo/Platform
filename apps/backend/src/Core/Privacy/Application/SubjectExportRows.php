<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class SubjectExportRows
{
    public function __construct(private ConnectionInterface $db) {}

    /**
     * @param array<string, string> $queries Owner-defined, ordered SELECTs with a :subject parameter.
     * @return iterable<list<array<string, mixed>>>
     */
    public function pages(string $subjectPersonId, array $queries): iterable
    {
        foreach ($queries as $type => $sql) {
            $offset = 0;
            do {
                $rows = $this->db->createCommand(
                    $sql . "\nLIMIT 200 OFFSET :offset",
                    [':subject' => $subjectPersonId, ':offset' => $offset],
                )->queryAll();
                if ($rows === []) {
                    break;
                }
                $records = [];
                /** @var array<string, mixed> $row */
                foreach ($rows as $row) {
                    $records[] = ['type' => $type, ...$row];
                }
                yield $records;
                $offset += count($rows);
            } while (count($rows) === 200);
        }
    }
}
