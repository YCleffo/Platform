<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Privacy\Application\DataCategoryRegistry;
use App\Core\Privacy\Application\LawfulProcessingBasisContributorRegistry;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Application\SubjectLifecycle;
use App\Core\Privacy\Domain\ProcessingPurposeDefinition;
use App\Core\Privacy\Domain\RetentionCandidate;
use App\Core\Privacy\Domain\RetentionPolicyDefinition;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Education\Infrastructure\LawfulProcessingBasisContributor as EducationBasis;
use App\Education\Infrastructure\RetentionCandidateContributor as EducationRetention;
use App\Environment;
use App\Notifications\Application\NotificationPrivacy;
use App\Storage\Infrastructure\LawfulProcessingBasisContributor as StorageBasis;
use App\Storage\Infrastructure\RetentionCandidateContributor as StorageRetention;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class PrivacySubjectLifecycleTest extends TestCase
{
    private ConnectionInterface $db;
    private ContainerInterface $container;
    private ProcessingPurposeRegistry $purposes;
    private RetentionPolicyRegistry $policies;
    private string $person;
    private string $organization;

    protected function setUp(): void
    {
        $this->container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $this->db = $this->container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($this->db);
        $this->db->beginTransaction();
        $this->person = (string) $this->db->createCommand("INSERT INTO core.persons(given_name,family_name) VALUES ('Synthetic','Subject') RETURNING id")->queryScalar();
        $this->organization = (string) $this->db->createCommand("INSERT INTO core.organizations(code,name) VALUES ('test.lifecycle','Fixture') RETURNING id")->queryScalar();

        $definitions = $policies = [];
        foreach (['account_archived', 'relationship_end', 'withdrawal', 'event_only', 'person_archived'] as $trigger) {
            $code = 'test.' . $trigger;
            $consent = $trigger === 'withdrawal';
            $policies[] = new RetentionPolicyDefinition($code, $trigger, null, 'delete', durationUnit: 'event_only');
            $definitions[] = new ProcessingPurposeDefinition(
                $code,
                $consent ? 'consent' : 'contract',
                $consent,
                false,
                ['education', 'storage'],
                ['person'],
                $code,
                'operator',
            );
        }
        $definitions[] = new ProcessingPurposeDefinition(
            'test.identity',
            'contract',
            false,
            false,
            ['identity'],
            ['person'],
            'test.account_archived',
            'operator',
        );
        $this->policies = new RetentionPolicyRegistry($policies);
        $this->purposes = new ProcessingPurposeRegistry($definitions, $this->container->get(DataCategoryRegistry::class), $this->policies);
    }

    protected function tearDown(): void
    {
        $this->db->getTransaction()?->rollBack();
    }

    public function testNonConsentBasisRequiresAnExistingPersonAndEitherAnActiveAccountOrMembership(): void
    {
        $subjects = $this->container->get(SubjectLifecycle::class);
        $education = new EducationBasis($subjects, $this->purposes);
        $storage = new StorageBasis($subjects, $this->purposes);
        self::assertSame('education.workspace_basis', $education->code());
        self::assertSame('storage.space_basis', $storage->code());
        self::assertFalse($education->supports('test.account_archived', 'storage.space'));
        self::assertFalse($storage->supports('test.account_archived', 'education.workspace'));
        foreach (['education.workspace' => $education, 'storage.space' => $storage] as $resource => $basis) {
            self::assertFalse($basis->supports('test.identity', $resource));
            self::assertSame('unknown', $basis->resolve(new RetentionCandidate(
                $this->person,
                $resource,
                $this->person,
                'test.identity',
                'test.account_archived',
                'account_archived',
                null,
                $resource . '_retention',
            )));
        }
        $registry = new LawfulProcessingBasisContributorRegistry([$education, $storage]);
        $check = static function (string $person, string $expected) use ($registry): void {
            foreach (['education.workspace', 'storage.space'] as $resource) {
                self::assertFalse($registry->supports('test.withdrawal', $resource));
                self::assertFalse($registry->supports('test.unknown', $resource));
                self::assertSame($expected, $registry->resolve(new RetentionCandidate(
                    $person,
                    $resource,
                    $person,
                    'test.account_archived',
                    'test.account_archived',
                    'account_archived',
                    null,
                    $resource . '_retention',
                )));
            }
        };
        $check((string) $this->db->createCommand('SELECT uuidv7()')->queryScalar(), 'unknown');
        $check($this->person, 'inactive');
        $account = $this->createAccount();
        $check($this->person, 'active');
        $this->db->createCommand("UPDATE core.accounts SET status='archived', archived_at=now() WHERE id=:id", [':id' => $account])->execute();
        $check($this->person, 'inactive');
        $this->db->createCommand('INSERT INTO core.organization_memberships(organization_id,person_id) VALUES (:org,:subject)', [
            ':org' => $this->organization, ':subject' => $this->person,
        ])->execute();
        $check($this->person, 'active');
        $this->db->createCommand("UPDATE core.organization_memberships SET status='left', left_at=now() WHERE person_id=:subject", [':subject' => $this->person])->execute();
        $check($this->person, 'inactive');
    }

    public function testBothResourcesUseTheLatestApplicableTriggerAndKeepEducationEventsLocal(): void
    {
        $account = $this->createAccount();
        $params = [':subject' => $this->person, ':account' => $account];
        $this->db->createCommand("INSERT INTO education.groups(organization_id, owner_account_id, owner_person_id, name, created_at)
            VALUES (:org,:account,:subject,'Fixture','2024-01-02T03:00:00Z')", [...$params, ':org' => $this->organization])->execute();
        $space = (string) $this->db->createCommand('INSERT INTO storage.spaces(subject_person_id,account_id,organization_id,student_id)
            VALUES (:subject,:account,:org,uuidv7()) RETURNING id', [...$params, ':org' => $this->organization])->queryScalar();
        $subjects = $this->container->get(SubjectLifecycle::class);
        $education = new EducationRetention(
            $this->db,
            $this->purposes,
            $this->policies,
            $this->container->get(NotificationPrivacy::class),
            $subjects,
        );
        $storage = new StorageRetention($this->db, $this->purposes, $this->policies, $subjects);
        $check = function (?string $archived, ?string $left, ?string $withdrawn) use ($education, $storage, $space): void {
            foreach ([$education, $storage] as $contributor) {
                $expected = [
                    'account_archived' => $archived,
                    'event_only' => $contributor === $education ? '2024-01-02T03:00:00+00:00' : null,
                    'person_archived' => null,
                    'relationship_end' => $left,
                    'withdrawal' => $withdrawn,
                ];
                $dates = [];
                foreach ($contributor->candidates(10, $this->person) as $candidate) {
                    self::assertSame($contributor === $education ? $this->person : $space, $candidate->resourceId);
                    self::assertSame('test.' . $candidate->triggerCode, $candidate->purposeCode);
                    $dates[$candidate->triggerCode] = $candidate->triggeredAt?->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
                }
                self::assertSame($expected, $dates);
            }
        };
        $check(null, null, null);
        $consents = "INSERT INTO core.privacy_consents(granted_by_account_id,subject_person_id,granted_by_person_id,
            purpose_code, consent_code, document_version, document_sha256, locale, source, granted_at, withdrawn_at, legacy_record)
            SELECT :account,:subject,:subject,purpose,code,'test',decode(repeat('ab',32),'hex'),'en','test',
                '2024-01-01',withdrawn::timestamptz,:legacy FROM (VALUES
                ('test.withdrawal','first','2024-02-02T00:00:00Z'),
                ('test.withdrawal','second','2024-02-03T04:00:00+03:00'),
                ('test.withdrawal','active',null),
                ('test.other','other','2024-04-01T00:00:00Z')
            ) AS fixture(purpose,code,withdrawn)";
        $attempt = $this->db->beginTransaction();
        try {
            $this->db->createCommand($consents, [...$params, ':legacy' => true])->execute();
            self::fail('A new legacy consent must not enter the inventory.');
        } catch (\Yiisoft\Db\Exception\IntegrityException $error) {
            self::assertStringContainsString('New legacy consent evidence is forbidden', $error->getMessage());
        } finally {
            $attempt->rollBack();
        }
        $this->db->createCommand($consents, [...$params, ':legacy' => false])->execute();
        $this->db->createCommand(
            "INSERT INTO core.organization_memberships(organization_id,person_id,status,joined_at,left_at)
            VALUES (:org,:subject,'left','2024-01-01','2024-02-01T00:00:00Z'),(:org,:subject,'left','2024-03-01','2024-03-07T00:00:00Z')",
            [':org' => $this->organization, ':subject' => $this->person],
        )->execute();
        $this->db->createCommand("UPDATE core.accounts SET status='archived', archived_at='2024-04-04T00:00:00Z' WHERE id=:id", [':id' => $account])->execute();
        $check('2024-04-04T00:00:00+00:00', '2024-03-07T00:00:00+00:00', '2024-02-03T01:00:00+00:00');
        $this->db->createCommand("UPDATE core.persons SET status='archived', archived_at='2024-05-05T00:00:00Z' WHERE id=:id", [':id' => $this->person])->execute();
        $check('2024-05-05T00:00:00+00:00', '2024-03-07T00:00:00+00:00', '2024-02-03T01:00:00+00:00');
    }

    private function createAccount(): string
    {
        return (string) $this->db->createCommand("INSERT INTO core.accounts(person_id,account_type,status)
            VALUES (:subject,'human','active') RETURNING id", [':subject' => $this->person])->queryScalar();
    }
}
