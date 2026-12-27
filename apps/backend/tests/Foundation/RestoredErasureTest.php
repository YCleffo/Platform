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
use App\Core\Privacy\Application\PrivacyCleanupPolicy;
use App\Core\Privacy\Application\PrivacyCleanupService;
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
use Yiisoft\Db\Exception\Exception as DatabaseException;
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
            $source = new class ($subject, $contact) implements RetentionCandidateContributor {
                /** @var array<string, array<string, ?DateTimeImmutable>> trigger dates by subject and contact */
                public array $contacts;
                public function __construct(string $subject, string $contact)
                {
                    $this->contacts = [$subject => [$contact => new DateTimeImmutable('2026-01-01T00:00:00Z')]];
                }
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
                    foreach ($this->contacts[$subjectPersonId] ?? [] as $contact => $triggeredAt) {
                        yield new RetentionCandidate(
                            (string) $subjectPersonId,
                            'core.person_contact',
                            $contact,
                            $this->code(),
                            $this->code(),
                            'purpose_completed',
                            $triggeredAt,
                            $this->code(),
                        );
                    }
                }
            };
            $candidates = new RetentionCandidateContributorRegistry([$source]);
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
            $journal = new ErasureRestoreJournal($db, $policy, $executor, $holds);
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
            $held = $journal->replay($installation, $actor, $sealed);
            self::assertSame([['case' => $case, 'resource' => 'core.person_contact', 'reason' => 'blocked_by_legal_hold']], $held->unresolved);
            self::assertSame(0, $held->replayed);
            self::assertTrue($exists());
            $holds->release($actor, $hold, 'review_complete');
            $command->setInputs([$sealed]);
            self::assertSame(0, $command->execute(['operation' => 'verify', '--executor-account' => $system]));
            self::assertTrue($exists());
            $command->setInputs([$sealed]);
            self::assertSame(0, $command->execute(['operation' => 'replay', '--executor-account' => $system]));
            self::assertSame('Replayed erasures: 1', trim($command->getDisplay()));
            self::assertFalse($exists());
            self::assertSame(0, $journal->replay($installation, $actor, $sealed)->replayed);
            self::assertSame(1, (int) $db->createCommand('SELECT count(*) FROM core.privacy_destruction_evidence WHERE case_id=CAST(:case AS uuid)', [':case' => $case])->queryScalar());

            $newConfiguration = [
                'code' => 'test.destruction_evidence', 'unit' => 'hours', 'duration' => 26304,
                'hmacKey' => str_repeat('n', 32),
            ];
            $retired = new DestructionEvidencePolicy($calendar, $newConfiguration);
            $rotated = new DestructionEvidencePolicy($calendar, $newConfiguration + ['previousHmacKeys' => [str_repeat('x', 32)]]);
            $rotatedJournal = new ErasureRestoreJournal($db, $rotated, $executor, $holds);
            $currentJournal = new ErasureRestoreJournal($db, $retired, $executor, $holds);
            self::assertCount(1, $rotatedJournal->verify($installation, $sealed));
            $resealed = $rotatedJournal->export($installation);
            self::assertCount(1, $currentJournal->verify($installation, $resealed));
            self::assertSame($policy->referenceKeyId(), $db->createCommand(
                'SELECT reference_key_id FROM core.privacy_destruction_evidence WHERE case_id=CAST(:id AS uuid)',
                [':id' => $case],
            )->queryScalar());
            try {
                $currentJournal->export($installation);
                self::fail('A missing verification key was ignored.');
            } catch (DomainException $error) {
                self::assertStringContainsString('incomplete', $error->getMessage());
            }

            $future = $this->createStub(ClockInterface::class);
            $future->method('now')->willReturn($clock->now()->modify('+5 years'));
            $cleanup = new PrivacyCleanupService($db, $future, new PrivacyCleanupPolicy(), $rotated);
            $unauthorized = $db->beginTransaction();
            try {
                $db->createCommand('UPDATE core.privacy_erasure_items SET evidence_retired=true WHERE case_id=CAST(:case AS uuid)', [':case' => $case])->execute();
                self::fail('Unapproved retirement was accepted.');
            } catch (DatabaseException $error) {
                self::assertStringContainsString('Unverified evidence retirement', $error->getMessage());
            } finally {
                $unauthorized->rollBack();
            }
            $cleanupSnapshot = $db->beginTransaction();
            self::assertSame(0, (new PrivacyCleanupService($db, $clock, new PrivacyCleanupPolicy(), $rotated))
                ->execute('destruction_evidence', 10, false)['deleted']);
            $hold = $holds->create($actor, $subject, 'subject', null, null, null, 'review');
            self::assertSame(0, $cleanup->execute('destruction_evidence', 10, false)['deleted']);
            $holds->release($actor, $hold, 'review_complete');
            self::assertSame(1, $cleanup->execute('destruction_evidence')['selected']);
            try {
                (new PrivacyCleanupService($db, $future, new PrivacyCleanupPolicy(), $retired))
                    ->execute('destruction_evidence', 10, false);
                self::fail('Cleanup accepted unverified evidence.');
            } catch (DomainException $error) {
                self::assertStringContainsString('evidence', $error->getMessage());
            }
            self::assertSame(1, $cleanup->execute('destruction_evidence', 10, false)['deleted']);
            self::assertSame(0, $cleanup->execute('destruction_evidence')['selected']);
            $afterRetirement = $currentJournal->export($installation);
            $retiredEntries = $currentJournal->verify($installation, $afterRetirement);
            self::assertCount(1, $retiredEntries);
            self::assertNull($retiredEntries[0]['resource_reference_hash']);
            self::assertTrue($retiredEntries[0]['evidence_retired']);
            self::assertSame([], $currentJournal->replay($installation, $actor, $resealed)->unresolved);
            $cleanupSnapshot->rollBack();
            self::assertSame([], $rotatedJournal->replay($installation, $actor, $afterRetirement)->unresolved);

            // A historical gap must not be treated as approved lifecycle cleanup.
            $gap = $db->beginTransaction();
            $db->createCommand("SET LOCAL app.privacy_lifecycle = 'on'")->execute();
            $db->createCommand('DELETE FROM core.privacy_destruction_evidence WHERE case_id=CAST(:case AS uuid)', [':case' => $case])->execute();
            try {
                $journal->export($installation);
                self::fail('Missing evidence was treated as retired.');
            } catch (DomainException $error) {
                self::assertStringContainsString('incomplete', $error->getMessage());
            }
            self::assertSame(['evidence_mismatch'], array_column($journal->replay($installation, $actor, $sealed)->unresolved, 'reason'));
            $gap->rollBack();

            // The source goes on after this snapshot: facts, resources and cases appear that the snapshot has never seen.
            $person = fn(string $name): string => (string) $db->createCommand("INSERT INTO core.persons (given_name, family_name)
                VALUES (:name, 'Fixture') RETURNING id::text", [':name' => $name])->queryScalar();
            $addContact = fn(string $owner, string $value): string => (string) $db->createCommand("INSERT INTO core.person_contacts
                (person_id, contact_type, value, normalized_value) VALUES (CAST(:s AS uuid), 'email', :value, :value) RETURNING id::text", [':s' => $owner, ':value' => $value])->queryScalar();
            $remaining = fn(): array => $db->createCommand("SELECT value FROM core.person_contacts WHERE value LIKE '%@replay.test' ORDER BY value")->queryColumn();
            $due = new DateTimeImmutable('2026-01-01T00:00:00Z');
            [$held, $free] = [$person('Held'), $person('Free')];
            $heldContact = $addContact($held, 'held@replay.test');
            $freeContact = $addContact($free, 'free@replay.test');
            $unfinished = $addContact($free, 'unfinished@replay.test');
            $snapshot = $db->beginTransaction();
            $newcomer = $person('Newcomer');
            $source->contacts = [
                $held => [$heldContact => $due],
                $free => [$freeContact => $due, $addContact($free, 'late@replay.test') => $due, $unfinished => null],
                $newcomer => [$addContact($newcomer, 'newcomer@replay.test') => $due],
            ];
            $statuses = [];
            foreach ([$held, $free, $newcomer] as $owner) {
                $statuses[$owner] = $executor->executeBatch($actor, $cases->create($actor, $owner, 'verified_erasure'))['status'];
            }
            self::assertSame([$held => 'completed', $free => 'partially_completed', $newcomer => 'completed'], $statuses);
            self::assertSame(['unfinished@replay.test'], $remaining());
            $sealed = $journal->export($installation);
            $snapshot->rollBack();
            $source->contacts = [$free => [$freeContact => null, $unfinished => null]];
            $holds->create($actor, $held, 'subject', null, null, null, 'review');

            $result = $journal->replay($installation, $actor, $sealed);
            self::assertSame(1, $result->replayed);
            self::assertSame(2, $result->absent);
            self::assertSame(['blocked_by_legal_hold'], array_column($result->unresolved, 'reason'));
            self::assertSame(['held@replay.test', 'unfinished@replay.test'], $remaining());
            self::assertSame('partially_completed', $db->createCommand('SELECT status FROM core.privacy_erasure_cases WHERE subject_person_id=CAST(:id AS uuid)', [':id' => $free])->queryScalar());
            $command->setInputs([$sealed]);
            self::assertSame(1, $command->execute(['operation' => 'replay', '--executor-account' => $system]));
            self::assertStringContainsString('Unresolved: ', $command->getDisplay());
        } finally {
            $transaction->rollBack();
        }
    }
}
