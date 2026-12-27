<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Core\Privacy\Application\ModulePersonalDataContributor;
use App\Core\Privacy\Application\PagedPersonalDataContributor;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\PersonalDataSection;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Participant data for an authorized privacy request. Account IDs on imports may identify an operator. */
final readonly class ActivityPrivacyService implements PagedPersonalDataContributor, ModulePersonalDataContributor
{
    public const RESOURCE = 'activity.attempts';
    private const PAGE_SIZE = 200;

    public function __construct(private ConnectionInterface $db) {}

    public function code(): string
    {
        return self::RESOURCE;
    }

    public function categories(): array
    {
        return ['activity'];
    }

    public function isInstalled(): bool
    {
        return $this->db->createCommand("SELECT 1 WHERE to_regclass('activity.attempts') IS NOT NULL")->queryScalar() !== false;
    }

    public function collect(PersonalDataExportContext $context): PersonalDataSection
    {
        $records = [];
        foreach ($this->pages($context) as $page) {
            array_push($records, ...$page->records);
        }
        return new PersonalDataSection($this->code(), $this->categories(), $records);
    }

    public function pages(PersonalDataExportContext $context): iterable
    {
        $after = $created = null;
        do {
            $rows = $this->attempts($context->subjectPersonId, $after, $created);
            if ($rows === [] && $after !== null) {
                return;
            }
            yield new PersonalDataSection($this->code(), $this->categories(), $this->records($rows));
            if (count($rows) < self::PAGE_SIZE) {
                return;
            }
            $last = $rows[self::PAGE_SIZE - 1];
            $after = (string) $last['id'];
            $created = (string) $last['attemptCreatedAt'];
        } while (true);
    }

    /** @return list<array<string, mixed>> */
    private function attempts(string $personId, ?string $after, ?string $created): array
    {
        // Never include the exercise snapshot, answer keys, review notes or full evaluation.
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT a.id::text, a.organization_id::text AS "organizationId", i.plugin_code AS "activityCode",
                   a.version_id::text AS "versionId", a.runtime_config AS config, a.answers AS "clientState",
                   a.revision AS "stateVersion", a.state AS status, a.started_at::text AS "startedAt",
                   COALESCE(a.evaluated_at, a.submitted_at)::text AS "finishedAt",
                   CASE WHEN a.state IN ('CANCELLED','INVALIDATED') THEN a.updated_at::text END AS "revokedAt",
                   v.version_number AS version, COALESCE(a.evaluation->'metrics', '{}'::jsonb) AS metrics,
                   COALESCE(a.passed, false) AS passed,
                   COALESCE(a.evaluated_at, a.submitted_at, a.created_at)::text AS "createdAt",
                   a.results_published_at AS "publishedAt", a.created_at::text AS "attemptCreatedAt"
            FROM activity.attempts a
            JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
            JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = a.activity_id
            WHERE a.participant_person_id = CAST(:person AS uuid)
              AND (CAST(:after AS uuid) IS NULL
                  OR (a.created_at, a.id) > (CAST(:created AS timestamptz), CAST(:after AS uuid)))
            ORDER BY a.created_at, a.id LIMIT :limit
            SQL, [':person' => $personId, ':after' => $after, ':created' => $created, ':limit' => self::PAGE_SIZE])->queryAll();
        return $rows;
    }

    /** @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function records(array $rows): array
    {
        $records = [];
        foreach ($rows as $row) {
            $result = [
                'type' => 'activity_result',
                'attemptId' => $row['id'],
                'activityType' => $row['activityCode'],
                'version' => $row['version'],
                'metrics' => $row['metrics'],
                'passed' => $row['passed'],
                'createdAt' => $row['createdAt'],
            ];
            $published = $row['publishedAt'] !== null;
            unset($row['attemptCreatedAt'], $row['version'], $row['metrics'], $row['passed'], $row['createdAt'], $row['publishedAt']);
            $records[] = ['type' => 'activity_attempt', ...$row];
            if (in_array($row['status'], ['EVALUATED', 'COMPLETED', 'EXPIRED'], true)
                && (!in_array($row['activityCode'], ['platform-assessment', 'platform-quiz'], true) || $published)) {
                $records[] = $result;
            }
        }
        return $records;
    }

    /**
     * Called after the workspace has released its homework references.
     * @param list<string> $studentIds
     * @param list<string> $assignmentIds
     */
    public function releaseWorkspaceAssignments(string $personId, array $studentIds, array $assignmentIds): void
    {
        // Removing an assignment detaches all attempts. Their own erasure policy still applies.
        $this->db->createCommand(<<<'SQL'
            DELETE FROM activity.assignments
            WHERE assigned_by_person_id = CAST(:person AS uuid)
               OR (target_type = 'person' AND target_id = CAST(:person AS uuid))
               OR (target_type IN ('student', 'homework') AND target_id = ANY(CAST(:students AS uuid[])))
               OR id = ANY(CAST(:assignments AS uuid[]))
            SQL, [
            ':person' => $personId,
            ':students' => '{' . implode(',', $studentIds) . '}',
            ':assignments' => '{' . implode(',', $assignmentIds) . '}',
        ])->execute();
    }
}
