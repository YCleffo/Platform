<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Console\ErasureJournalCommand;
use App\Core\Audit\Application\AuditService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Privacy\Application\DataCategoryRegistry;
use App\Core\Privacy\Application\DestructionEvidencePolicy;
use App\Core\Privacy\Application\ErasureCaseService;
use App\Core\Privacy\Application\ErasureCaseStateMachine;
use App\Core\Privacy\Application\ErasureExecutor;
use App\Core\Privacy\Application\ErasureRequestCompletionService;
use App\Core\Privacy\Application\ErasureRestoreJournal;
use App\Core\Privacy\Application\LawfulProcessingBasisContributorRegistry;
use App\Core\Privacy\Application\LawfulProcessingBasisResolver;
use App\Core\Privacy\Application\LegalDestructionPackageService;
use App\Core\Privacy\Application\LegalHoldService;
use App\Core\Privacy\Application\PendingErasureProcessor;
use App\Core\Privacy\Application\PersonalDataErasureHandlerRegistry;
use App\Core\Privacy\Application\PrivacyDeadlinePolicy;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionCandidateContributor;
use App\Core\Privacy\Application\RetentionCandidateContributorRegistry;
use App\Core\Privacy\Application\RetentionDecisionService;
use App\Core\Privacy\Application\RetentionDependencyContributorRegistry;
use App\Core\Privacy\Application\RetentionEvaluator;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Domain\ProcessingPurposeDefinition;
use App\Core\Privacy\Domain\RetentionCandidate;
use App\Core\Privacy\Domain\RetentionPolicyDefinition;
use App\Core\Privacy\Infrastructure\CorePersonContactErasureHandler;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Core\Time\Application\ClockInterface;
use App\Environment;
use App\PlatformRuntime\InstallationRepository;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class RestoredErasureTest extends TestCase
{
    public function testReplayRestoresOnlyAuthenticatedCompletedItemsAndRechecksLegalHolds(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $db);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $transaction = $db->beginTransaction();
        try {
            $installation = (string) $db->createCommand('SELECT uuidv7()::text')->queryScalar();
            $subject = (string) $db->createCommand("INSERT INTO core.persons (given_name, family_name, birth_date)
                VALUES ('Restore', 'Fixture', '1990-01-01') RETURNING id::text")->queryScalar();
            $account = (string) $db->createCommand("INSERT INTO core.accounts (person_id, account_type, status)
                VALUES (CAST(:s AS uuid), 'human', 'active') RETURNING id::text", [':s' => $subject])->queryScalar();
            $contact = (string) $db->createCommand("INSERT INTO core.person_contacts (person_id, contact_type, value, normalized_value)
                VALUES (CAST(:s AS uuid), 'email', 'restore@example.test', 'restore@example.test') RETURNING id::text", [':s' => $subject])->queryScalar();
            $actor = new AuthenticatedIdentity($account, $subject, '', ['core.superadmin'], [], null, null);
            $clock = $container->get(ClockInterface::class);
            $audit = $container->get(AuditService::class);
            $holds = $container->get(LegalHoldService::class);
            $categories = $container->get(DataCategoryRegistry::class);
            $completion = $container->get(ErasureRequestCompletionService::class);
            self::assertInstanceOf(ClockInterface::class, $clock);
            self::assertInstanceOf(AuditService::class, $audit);
            self::assertInstanceOf(LegalHoldService::class, $holds);
            self::assertInstanceOf(DataCategoryRegistry::class, $categories);
            self::assertInstanceOf(ErasureRequestCompletionService::class, $completion);
            $policies = new RetentionPolicyRegistry([
                new RetentionPolicyDefinition('restore.contact', 'purpose_completed', null, 'delete', durationUnit: 'event_only'),
            ]);
            $purposes = new ProcessingPurposeRegistry([
                new ProcessingPurposeDefinition('restore.contact', 'consent', true, false, ['identity'], ['person'], 'restore.contact', 'operator'),
            ], $categories, $policies);
            $candidates = new RetentionCandidateContributorRegistry([
                new class ($subject, $contact) implements RetentionCandidateContributor {
                    public function __construct(private string $subject, private string $contact) {}
                    public function code(): string
                    {
                        return 'restore.contact';
                    }
                    public function supportsPurpose(string $purposeCode): bool
                    {
                        return $purposeCode === $this->code();
                    }
                    public function candidates(int $limit, ?string $subjectPersonId = null): iterable
                    {
                        if ($subjectPersonId === $this->subject) {
                            yield new RetentionCandidate(
                                $this->subject,
                                'core.person_contact',
                                $this->contact,
                                $this->code(),
                                $this->code(),
                                'purpose_completed',
                                new DateTimeImmutable('2026-01-01T00:00:00Z'),
                                $this->code(),
                            );
                        }
                    }
                },
            ]);
            $calendar = $container->get(PrivacyDeadlinePolicy::class);
            self::assertInstanceOf(PrivacyDeadlinePolicy::class, $calendar);
            $evaluator = new RetentionEvaluator(
                $purposes,
                $policies,
                $calendar,
                $holds,
                new LawfulProcessingBasisResolver($purposes, new LawfulProcessingBasisContributorRegistry(), $db),
                new RetentionDependencyContributorRegistry(),
                $clock,
            );
            $decisions = new RetentionDecisionService($db, $evaluator, $clock, $audit);
            $handlers = new PersonalDataErasureHandlerRegistry([new CorePersonContactErasureHandler($db)]);
            $cases = new ErasureCaseService($db, $clock, $candidates, $purposes, $decisions, $handlers, $audit);
            $policy = $container->get(DestructionEvidencePolicy::class);
            self::assertInstanceOf(DestructionEvidencePolicy::class, $policy);
            $legal = new LegalDestructionPackageService(
                $db,
                $purposes,
                ['name' => 'Test', 'address' => 'Test'],
                ['informationSystemName' => 'Core', 'informationSystemCode' => 'core', 'destructionMethod' => 'transactional_delete'],
            );
            $executor = new ErasureExecutor(
                $db,
                $clock,
                $candidates,
                $purposes,
                $decisions,
                $handlers,
                $policy,
                new ErasureCaseStateMachine(),
                $audit,
                $completion,
                $legal,
            );
            $journal = new ErasureRestoreJournal($db, $policy, $executor);
            $system = (string) $db->createCommand("INSERT INTO core.accounts (account_type, status, label)
                VALUES ('system', 'active', 'Privacy automation') RETURNING id::text")->queryScalar();
            $local = $this->createStub(InstallationRepository::class);
            $local->method('localId')->willReturn($installation);
            $command = new CommandTester(new ErasureJournalCommand(
                $journal,
                $local,
                new PendingErasureProcessor($db, $executor, $policy, $legal),
            ));
            self::assertSame(1, $command->execute(['operation' => 'export', '--executor-account' => $account]));
            $stale = $journal->export($installation);
            $snapshot = $db->beginTransaction();
            $case = $cases->create($actor, $subject, 'verified_erasure');
            self::assertSame('completed', $executor->executeBatch($actor, $case)['status']);
            $command->setInputs([$stale]);
            self::assertSame(1, $command->execute(['operation' => 'verify', '--executor-account' => $system]));
            self::assertSame(0, $command->execute(['operation' => 'export', '--executor-account' => $system]));
            $sealed = trim($command->getDisplay());
            self::assertNotSame('', $sealed);
            self::assertStringNotContainsString('restore@example.test', $sealed);
            self::assertStringNotContainsString($subject, $sealed);
            $snapshot->rollBack();
            $exists = static fn(): bool => (bool) $db->createCommand('SELECT 1 FROM core.person_contacts WHERE id=CAST(:id AS uuid)', [':id' => $contact])->queryScalar();
            self::assertTrue($exists());
            foreach ([[$installation, substr($sealed, 8)], [$subject, $sealed]] as [$id, $data]) {
                try {
                    $journal->replay($id, $actor, $data);
                    self::fail('A corrupt or foreign journal was accepted.');
                } catch (DomainException) {
                    self::assertTrue($exists());
                }
            }
            $hold = $holds->create($actor, $subject, 'resource', null, 'core.person_contact', $contact, 'review');
            try {
                $journal->replay($installation, $actor, $sealed);
                self::fail('A legal hold must prevent replay.');
            } catch (DomainException) {
                self::assertTrue($exists());
            }
            $holds->release($actor, $hold, 'review_complete');
            $command->setInputs([$sealed]);
            self::assertSame(0, $command->execute(['operation' => 'verify', '--executor-account' => $system]));
            self::assertTrue($exists());
            $command->setInputs([$sealed]);
            self::assertSame(0, $command->execute(['operation' => 'replay', '--executor-account' => $system]));
            self::assertSame('Replayed erasures: 1', trim($command->getDisplay()));
            self::assertFalse($exists());
            self::assertSame(0, $journal->replay($installation, $actor, $sealed));
            self::assertSame(1, (int) $db->createCommand('SELECT count(*) FROM core.privacy_destruction_evidence WHERE case_id=CAST(:case AS uuid)', [':case' => $case])->queryScalar());
        } finally {
            $transaction->rollBack();
        }
    }
}
