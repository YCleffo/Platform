<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use DateTimeImmutable;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Notification records in the authorized retention and erasure lifecycles of the modules that produce them. */
final readonly class NotificationPrivacy
{
    private const string SUBJECT_ACCOUNTS = 'SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid)';

    public function __construct(private ConnectionInterface $db) {}

    /** @return list<string> People with any notification record, ordered by ID. */
    public function subjects(int $limit, ?string $subject = null): array
    {
        /** @var list<string> */
        return $this->db->createCommand(<<<'SQL'
            SELECT DISTINCT person_id::text FROM (
                SELECT person_id FROM notifications.items
                UNION ALL SELECT person_id FROM notifications.push_subscriptions
                UNION ALL SELECT a.person_id FROM notifications.preferences p JOIN core.accounts a ON a.id = p.account_id
                UNION ALL SELECT a.person_id FROM notifications.delivery_settings d JOIN core.accounts a ON a.id = d.account_id
            ) AS subjects
            WHERE person_id IS NOT NULL AND (CAST(:subject AS uuid) IS NULL OR person_id = CAST(:subject AS uuid))
            ORDER BY 1 LIMIT :limit
            SQL, [':subject' => $subject, ':limit' => $limit])->queryColumn();
    }

    /**
     * @param list<string> $categories
     * @return list<string> People notified in the given categories, ordered by ID.
     */
    public function itemSubjects(int $limit, array $categories): array
    {
        /** @var list<string> */
        return $this->db->createCommand(<<<'SQL'
            SELECT DISTINCT person_id::text FROM notifications.items
            WHERE category = ANY(string_to_array(:categories, ',')) ORDER BY 1 LIMIT :limit
            SQL, [':categories' => implode(',', $categories), ':limit' => $limit])->queryColumn();
    }

    /** @param list<string> $categories */
    public function latestItemAt(string $subject, array $categories): ?DateTimeImmutable
    {
        $value = $this->db->createCommand(<<<'SQL'
            SELECT max(created_at)::text FROM notifications.items
            WHERE person_id = CAST(:subject AS uuid) AND category = ANY(string_to_array(:categories, ','))
            SQL, [':subject' => $subject, ':categories' => implode(',', $categories)])->queryScalar();
        return is_string($value) ? new DateTimeImmutable($value) : null;
    }

    public function eraseSubject(string $subject): void
    {
        foreach ([
            'DELETE FROM notifications.items WHERE person_id = CAST(:subject AS uuid)',
            'DELETE FROM notifications.preferences WHERE account_id IN (' . self::SUBJECT_ACCOUNTS . ')',
            'DELETE FROM notifications.delivery_settings WHERE account_id IN (' . self::SUBJECT_ACCOUNTS . ')',
            'DELETE FROM notifications.push_subscriptions WHERE person_id = CAST(:subject AS uuid)',
        ] as $sql) {
            $this->erase($sql, [':subject' => $subject]);
        }
    }

    /** @param list<string> $categories */
    public function eraseItems(string $subject, array $categories): void
    {
        $this->erase(<<<'SQL'
            DELETE FROM notifications.items
            WHERE person_id = CAST(:subject AS uuid) AND category = ANY(string_to_array(:categories, ','))
            SQL, [':subject' => $subject, ':categories' => implode(',', $categories)]);
    }

    /**
     * Notices sent to parents about the given students, and every family notice addressed to the subject.
     *
     * @param list<string> $students
     */
    public function eraseFamilyItems(string $subject, array $students): void
    {
        $this->erase(<<<'SQL'
            DELETE FROM notifications.items WHERE parent_student_id = ANY(CAST(:students AS uuid[]))
                OR (parent_student_id IS NOT NULL AND person_id = CAST(:subject AS uuid))
            SQL, [':subject' => $subject, ':students' => '{' . implode(',', $students) . '}']);
    }

    /** @param list<string> $resources */
    public function eraseResourceItems(string $category, array $resources): void
    {
        $this->erase(<<<'SQL'
            DELETE FROM notifications.items WHERE category = :category AND resource_id = ANY(CAST(:resources AS uuid[]))
            SQL, [':category' => $category, ':resources' => '{' . implode(',', $resources) . '}']);
    }

    /** @param array<non-empty-string, string> $params */
    private function erase(string $sql, array $params): void
    {
        if ($this->db->getTransaction() === null) {
            throw new DomainException('Notification erasure requires the authorized transaction of its caller.');
        }
        $this->db->createCommand($sql, $params)->execute();
    }
}
