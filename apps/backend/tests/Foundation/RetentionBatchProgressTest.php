<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Console\RetentionEvaluateCommand;
use App\Core\Privacy\Application\DataCategoryRegistry;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionBatchEvaluator;
use App\Core\Privacy\Application\RetentionCandidateContributorRegistry;
use App\Core\Privacy\Application\RetentionDecisionService;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Application\SubjectLifecycle;
use App\Core\Privacy\Domain\DataCategoryDefinition;
use App\Core\Privacy\Domain\ProcessingPurposeDefinition;
use App\Core\Privacy\Domain\RetentionCursor;
use App\Core\Privacy\Infrastructure\CoreResourceRetentionCandidateContributor;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Environment;
use App\Storage\Infrastructure\RetentionCandidateContributor as StorageCandidates;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class RetentionBatchProgressTest extends TestCase
{
    private const FIRST = '00000000-0000-7000-8000-000000000001';
    private const LAST = '00000000-0000-7000-8000-000000000003';

    public function testInstalledContributorsAndLostCheckpointDoNotSilentlyRestartThePass(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $tx = $db->beginTransaction();
        try {
            $db->createCommand(
                "INSERT INTO core.persons (id, given_name, family_name) VALUES (:id, 'One', 'Test')",
                [':id' => self::FIRST],
            )->execute();
            $db->createCommand("INSERT INTO core.person_contacts (person_id, contact_type, value, normalized_value)
                VALUES (:first, 'email', 'scan@example.test', 'scan@example.test')", [':first' => self::FIRST])->execute();
            $worker = $container->get(RetentionBatchEvaluator::class);
            self::assertSame(1, $worker->evaluate(1)['candidates']);
            self::assertSame(self::FIRST, $db->createCommand('SELECT subject_id FROM core.privacy_retention_scan')->queryScalar());
            self::assertSame(1, $worker->evaluate(1)['candidates']);
            self::assertSame(2, (int) $db->createCommand('SELECT count(*) FROM core.privacy_retention_decisions
                WHERE subject_person_id = :person', [':person' => self::FIRST])->queryScalar());
            $db->createCommand('DELETE FROM core.privacy_retention_scan')->execute();
            $command = new CommandTester(new RetentionEvaluateCommand($worker));
            self::assertSame(Command::FAILURE, $command->execute(['--limit' => '1']));
        } finally {
            $tx->rollBack();
        }
    }

    public function testTwoScheduledWorkersCannotAdvanceTheSamePage(): void
    {
        $application = fn() => (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $first = $application();
        $second = $application();
        $a = $first->get(ConnectionInterface::class);
        $b = $second->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($a);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($b);
        self::assertNotSame($a->createCommand('SELECT pg_backend_pid()')->queryScalar(), $b->createCommand('SELECT pg_backend_pid()')->queryScalar());
        $one = $a->beginTransaction();
        $two = $b->beginTransaction();
        try {
            $first->get(RetentionBatchEvaluator::class)->evaluate(1);
            $b->createCommand("SET LOCAL lock_timeout = '250ms'")->execute();
            $worker = $second->get(RetentionBatchEvaluator::class);
            try {
                $worker->evaluate(1);
                self::fail('Second worker acquired the first worker’s uncommitted position.');
            } catch (\Yiisoft\Db\Exception\Exception $e) {
                self::assertStringContainsString('55P03', $e->getMessage());
            }
            $one->rollBack();
            self::assertArrayHasKey('complete', $worker->evaluate(1));
        } finally {
            if ($one->isActive()) {
                $one->rollBack();
            }
            $two->rollBack();
        }
    }

    public function testContributorSeeksBeyondTheCaseLimitEvenAfterPreviousResourceWasRemoved(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $db);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $tx = $db->beginTransaction();
        try {
            $db->createCommand(
                "INSERT INTO core.persons (id, given_name, family_name) VALUES (:id, 'One', 'Test')",
                [':id' => self::FIRST],
            )->execute();
            $db->createCommand(
                "INSERT INTO core.person_contacts (person_id, contact_type, value, normalized_value)
                SELECT :id, 'email', x || '@example.test', x || '@example.test' FROM generate_series(1,1003) x",
                [':id' => self::FIRST],
            )->execute();
            $db->createCommand(
                'INSERT INTO storage.spaces (subject_person_id, account_id, organization_id, student_id)
                SELECT :id, uuidv7(), uuidv7(), uuidv7() FROM generate_series(1,1003)',
                [':id' => self::FIRST],
            )->execute();
            $policies = $container->get(RetentionPolicyRegistry::class);
            $purposes = new ProcessingPurposeRegistry([
                new ProcessingPurposeDefinition('test.z', 'consent', true, true, ['identity', 'storage'], ['person'], 'test.consent', 'operator'),
                new ProcessingPurposeDefinition('test.a', 'consent', true, true, ['identity', 'storage'], ['person'], 'test.consent', 'operator'),
            ], new DataCategoryRegistry([], [new DataCategoryDefinition('storage')]), $policies);
            $contacts = new CoreResourceRetentionCandidateContributor($db, $purposes, $policies, 'core.person_contact');
            $spaces = new StorageCandidates($db, $purposes, $policies, $container->get(SubjectLifecycle::class));
            $registry = new RetentionCandidateContributorRegistry([$spaces, $contacts]);
            foreach (['core.person_contacts' => $contacts, 'storage.spaces' => $spaces] as $table => $contributor) {
                $owner = $contributor === $contacts ? 'person_id' : 'subject_person_id';
                $tail = $db->createCommand(
                    "SELECT id FROM $table WHERE $owner = :id ORDER BY id DESC LIMIT 3",
                    [':id' => self::FIRST],
                )->queryAll();
                $after = new RetentionCursor($contributor->code(), $tail[2]['id'], 'test.a');
                $next = $registry->page(2, self::FIRST, $after);
                self::assertSame($tail[2]['id'], $next[0]->resourceId);
                self::assertSame('test.z', $next[0]->purposeCode);
                self::assertSame('test.a', $next[1]->purposeCode);
                self::assertSame($tail[1]['id'], $next[1]->resourceId);
                $db->createCommand("DELETE FROM $table WHERE id = :id", [':id' => $tail[2]['id']])->execute();
                $next = $registry->page(4, self::FIRST, $after);
                self::assertCount(4, $next);
                self::assertSame($tail[1]['id'], $next[0]->resourceId);
                self::assertSame($tail[0]['id'], $next[3]->resourceId);
            }
        } finally {
            $tx->rollBack();
        }
    }

    public function testManualAndScheduledRunsAdvanceAcrossPurposesResourcesContributorsAndSubjects(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $db);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $tx = $db->beginTransaction();
        try {
            $db->createCommand(
                "INSERT INTO core.persons (id, given_name, family_name) VALUES
                (:first, 'One', 'Test'), ('00000000-0000-7000-8000-000000000002', 'Empty', 'Test'), (:last, 'Two', 'Test')",
                [':first' => self::FIRST, ':last' => self::LAST],
            )->execute();
            $db->createCommand("INSERT INTO core.person_contacts (person_id, contact_type, value, normalized_value) VALUES
                (:first, 'email', 'a@example.test', 'a@example.test'), (:first, 'email', 'b@example.test', 'b@example.test'),
                (:last, 'email', 'c@example.test', 'c@example.test')", [':first' => self::FIRST, ':last' => self::LAST])->execute();
            $db->createCommand("WITH org AS (INSERT INTO core.organizations (code, name)
                VALUES ('batch.test', 'Batch') RETURNING id)
                INSERT INTO core.organization_memberships (organization_id, person_id)
                SELECT id, :person FROM org", [':person' => self::FIRST])->execute();
            $contributor = fn(string $type) => new CoreResourceRetentionCandidateContributor(
                $db,
                $container->get(ProcessingPurposeRegistry::class),
                $container->get(RetentionPolicyRegistry::class),
                $type,
            );
            $contacts = $contributor('core.person_contact');
            $memberships = $contributor('core.organization_membership');
            $worker = fn(bool $reverse) => new RetentionBatchEvaluator(
                new RetentionCandidateContributorRegistry($reverse ? [$contacts, $memberships] : [$memberships, $contacts]),
                $container->get(RetentionDecisionService::class),
                $db,
            );
            $total = fn(): int => (int) $db->createCommand('SELECT count(*) FROM core.privacy_retention_decisions
                WHERE subject_person_id IN (:first, :last)', [':first' => self::FIRST, ':last' => self::LAST])->queryScalar();
            self::assertSame(1, $worker(true)->evaluate(1)['candidates']);
            self::assertSame(1, $total());
            $db->createCommand('SAVEPOINT page')->execute();
            self::assertSame(1, $worker(true)->evaluate(1)['candidates']);
            self::assertSame(2, $total());
            $db->createCommand('ROLLBACK TO SAVEPOINT page')->execute();
            self::assertSame(1, $total());

            $command = new CommandTester(new RetentionEvaluateCommand($worker(false)));
            self::assertSame(Command::SUCCESS, $command->execute(['--limit' => '1']));
            self::assertSame(2, $total());
            self::assertStringContainsString('Pass complete: no', $command->getDisplay());
            self::assertStringNotContainsString(self::FIRST, $command->getDisplay());
            for ($i = 3; $i <= 6; ++$i) {
                self::assertSame(1, $worker($i % 2 === 0)->evaluate(1)['candidates']);
                self::assertSame($i, $total());
            }
            $empty = $worker(false)->evaluate(1);
            self::assertSame(0, $empty['candidates']);
            self::assertFalse($empty['complete']);
            $db->createCommand("INSERT INTO core.person_contacts (person_id, contact_type, value, normalized_value)
                VALUES (:first, 'email', 'late@example.test', 'late@example.test')", [':first' => self::FIRST])->execute();
            self::assertSame(2, $worker(true)->evaluate(2)['candidates']);
            self::assertSame(8, $total());
            // Do not rely on the order in which other tests created unrelated subjects.
            for ($page = 0; $page < 10 && $total() < 10; ++$page) {
                $worker(false)->evaluate(100);
            }
            self::assertSame(10, $total());
            self::assertSame(8, count((new RetentionCandidateContributorRegistry([$contacts, $memberships]))->collect(1001, self::FIRST)));
        } finally {
            $tx->rollBack();
        }
    }
}
