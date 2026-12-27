<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Consent\Application\ConsentDefinitionRegistry;
use App\Core\Consent\Application\ConsentReviewMismatchException;
use App\Core\Consent\Application\ConsentService;
use App\Core\Organization\Infrastructure\WorkspaceMembers;
use App\Core\Privacy\Application\DataCategoryRegistry;
use App\Core\Privacy\Application\PrivacyResourceUsePolicy;
use App\Core\Privacy\Application\ProcessingBlockService;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Domain\ProcessingPurposeDefinition;
use App\Environment;
use App\Tests\Support\FunctionalTester;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

use function dirname;
use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertTrue;

final readonly class ConsentCest
{
    public function approvedResourceUseFollowsWithdrawalAtomicallyAndPreservesIndependentBlocks(FunctionalTester $tester): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        $transaction = $db->beginTransaction();
        try {
            $subject = (string) $db->createCommand("INSERT INTO core.persons (given_name, family_name) VALUES ('Review', 'Subject') RETURNING id::text")->queryScalar();
            $other = (string) $db->createCommand("INSERT INTO core.persons (given_name, family_name) VALUES ('Other', 'Subject') RETURNING id::text")->queryScalar();
            $account = (string) $db->createCommand("INSERT INTO core.accounts (person_id,account_type,status) VALUES (:s,'human','active') RETURNING id::text", [':s' => $subject])->queryScalar();
            $consents = $container->get(ConsentService::class);
            $blocks = $container->get(ProcessingBlockService::class);
            $purposes = new ProcessingPurposeRegistry([
                new ProcessingPurposeDefinition(
                    'test.processing',
                    'consent',
                    true,
                    true,
                    ['identity', 'preferences'],
                    ['person'],
                    'test.consent',
                    'operator',
                    consentRequiredCategories: ['identity'],
                ),
            ], $container->get(DataCategoryRegistry::class), $container->get(RetentionPolicyRegistry::class));
            $use = new PrivacyResourceUsePolicy($blocks, $purposes, $consents);
            $review = $container->get(ConsentDefinitionRegistry::class)->get('test.processing');
            assert($review !== null);
            $grant = static fn() => $consents->grant(
                $account,
                'test.processing',
                'en-US',
                (string) $db->createCommand('SELECT uuidv7()::text')->queryScalar(),
                $review->currentDocumentVersion,
                $review->currentDocumentSha256Hex,
            );
            $allowed = static fn(): bool => $use->allowed($subject, 'core.person_contact', $subject, 'identity');
            $organization = (string) $db->createCommand("INSERT INTO core.organizations (code, name)
                VALUES ('consent.test', 'Consent fixture') RETURNING id::text")->queryScalar();
            $db->createCommand(
                'INSERT INTO core.organization_memberships (organization_id, person_id)
                VALUES (:organization, :subject), (:organization, :other)',
                [':organization' => $organization, ':subject' => $subject, ':other' => $other],
            )->execute();
            $members = new WorkspaceMembers($db, $use);
            $visible = static fn(): array => array_column(iterator_to_array($members->visible([$organization])), 'person_id');
            assertSame([], $visible());
            $contact = static fn(string $id, string $value): string => (string) $db->createCommand(
                "INSERT INTO core.person_contacts (person_id, contact_type, value, normalized_value)
                 VALUES (:id, 'email', :value, :value) RETURNING id::text",
                [':id' => $id, ':value' => $value],
            )->queryScalar();
            $first = $contact($subject, 'first@example.test');
            $second = $contact($subject, 'second@example.test');
            $third = $contact($other, 'other@example.test');
            $contacts = [$first => $subject, $third => $other, $second => $subject];
            $allowedContacts = static fn(): array => $use->allowedResources($contacts, 'core.person_contact', 'identity');
            assertFalse($allowed());
            assertFalse($use->allowed($subject, 'core.person_contact', $first, 'identity'));
            assertSame([], $allowedContacts());
            $grant();
            assertSame([$subject], $visible());
            assertSame([$first => $subject, $second => $subject], $allowedContacts());
            assertSame([$other => $subject], $use->allowedResources([$other => $subject, $subject => $other], 'core.person_contact', 'identity'));
            assertTrue($allowed());
            assertSame([$subject => true], $consents->missingReviewedConsent([$subject], ['test.processing', 'test.required']));
            assertSame([$subject => $subject], $use->allowedResources([$subject => $subject, $other => $other], 'core.person_contact', 'identity'));
            assertSame([], $use->excludedResources([$subject], 'core.person_contact', 'identity'));
            $undo = $db->beginTransaction();
            assertTrue($consents->withdraw($account, 'test.processing'));
            assertFalse($allowed());
            assertSame([], $allowedContacts());
            assertSame([], $visible());
            $undo->rollBack();
            assertSame([$subject], $visible());
            assertTrue($allowed());
            assertSame([$first => $subject, $second => $subject], $allowedContacts());
            assertTrue($consents->withdraw($account, 'test.processing'));
            assertFalse($consents->withdraw($account, 'test.processing'));
            assertFalse($allowed());
            assertSame(null, $use->excludedResources([$subject], 'core.person_contact', 'identity'));
            assertSame([$subject => [$subject => true, $other => true]], $use->blockedPairs([
                ['subject' => $subject, 'resource' => $subject], ['subject' => $other, 'resource' => $subject],
            ], 'core.person_contact', 'identity'));
            assertTrue($use->allowed($subject, 'core.account_settings', $subject, 'preferences'));
            assertFalse($blocks->isBlocked($subject, 'test.processing'));
            $actor = new AuthenticatedIdentity($account, $subject, '', ['core.superadmin'], [], null, null);
            $block = $blocks->createBlock($actor, $subject, 'purpose', 'test.processing', null, null, 'separate_review');
            $grant();
            assertFalse($allowed());
            assertSame([], $visible());
            assertTrue($blocks->releaseBlock($actor, $block, 'review_complete'));
            assertSame([$subject], $visible());
            assertTrue($allowed());
        } finally {
            $transaction->rollBack();
        }
    }

    public function ambiguousHistoricalReviewRequiresNewConsentWithoutChangingItsDocument(FunctionalTester $tester): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        $transaction = $db->beginTransaction();
        try {
            $subject = (string) $db->createCommand("INSERT INTO core.persons (given_name, family_name) VALUES ('Review', 'Fixture') RETURNING id::text")->queryScalar();
            $account = (string) $db->createCommand("INSERT INTO core.accounts (person_id,account_type,status) VALUES (:s,'human','active') RETURNING id::text", [':s' => $subject])->queryScalar();
            $consents = $container->get(ConsentService::class);
            $review = $container->get(\App\Core\Consent\Application\ConsentDefinitionRegistry::class)->get('test.processing');
            assert($review !== null);
            $legacy = $db->createCommand(<<<'SQL'
                INSERT INTO core.privacy_consents(granted_by_account_id,subject_person_id,granted_by_person_id,
                    purpose_code,consent_code,document_version,document_sha256,locale,source,granted_at)
                VALUES (:a,:s,:s,'test.processing','test.processing',:v,decode(:h,'hex'),'en-US','self_api',now())
                RETURNING id::text
                SQL, [':s' => $subject, ':a' => $account, ':v' => $review->currentDocumentVersion, ':h' => $review->currentDocumentSha256Hex])->queryScalar();
            $candidate = new \App\Core\Privacy\Domain\RetentionCandidate($subject, 'core.person', $subject, 'test.processing', 'test.consent', 'withdrawal', null, 'test.review');
            $basis = $container->get(\App\Core\Privacy\Application\LawfulProcessingBasisResolver::class);
            assertSame('unknown', $basis->resolve($candidate));
            assertSame([$subject => true], $consents->missingReviewedConsent([$subject], ['test.processing']));
            assertFalse($consents->list($account)['consents'][0]['current']);
            $new = $consents->grant($account, 'test.processing', 'en-US', '018f2892-aaaa-7aaa-8aaa-eeeeeeeeeeee', $review->currentDocumentVersion, $review->currentDocumentSha256Hex);
            assertTrue($new['id'] !== $legacy);
            assertSame('active', $basis->resolve($candidate));
            assertSame($review->currentDocumentSha256Hex, $db->createCommand("SELECT encode(document_sha256,'hex') FROM core.privacy_consents WHERE id=:id AND source='self_api'", [':id' => $legacy])->queryScalar());
        } finally {
            $transaction->rollBack();
        }
    }

    public function grantWithdrawRegrantAndImmutableEvidence(FunctionalTester $tester): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        $service = $container->get(ConsentService::class);
        $review = $container->get(\App\Core\Consent\Application\ConsentDefinitionRegistry::class)->get('test.processing');
        assert($review !== null);
        $transaction = $db->beginTransaction();
        try {
            $personId = $db->createCommand("INSERT INTO core.persons (given_name, family_name) VALUES ('Consent', 'Fixture') RETURNING id::text")->queryScalar();
            $accountId = $db->createCommand(
                "INSERT INTO core.accounts (person_id, account_type, status) VALUES (CAST(:person AS uuid), 'human', 'active') RETURNING id::text",
                [':person' => $personId],
            )->queryScalar();
            assertTrue(is_string($accountId));
            $requestId = '018f2892-aaaa-7aaa-8aaa-eeeeeeeeeeee';
            try {
                $service->grantForSubject($accountId, (string) $personId, 'test.required', 'en-US', $requestId, null, 'test-v1', str_repeat('b', 64));
                $tester->fail('A definition without a published text cannot be granted.');
            } catch (ConsentReviewMismatchException) {
                assertSame([], $service->list($accountId)['consents']);
            }
            $first = $service->grant($accountId, 'test.processing', 'en-US', $requestId, $review->currentDocumentVersion, $review->currentDocumentSha256Hex);
            assertSame($first['id'], $service->grant($accountId, 'test.processing', 'en-US', $requestId, $review->currentDocumentVersion, $review->currentDocumentSha256Hex)['id']);
            assertTrue($first['current']);
            assertCount(1, $service->list($accountId)['consents']);
            assertTrue($service->withdraw($accountId, 'test.processing'));
            assertFalse($service->withdraw($accountId, 'test.processing'));
            $second = $service->grant($accountId, 'test.processing', 'ru-RU', $requestId, $review->currentDocumentVersion, $review->currentDocumentSha256Hex);
            assertTrue($first['id'] !== $second['id']);
            assertSame(2, (int) $db->createCommand('SELECT count(*) FROM core.privacy_consents WHERE subject_person_id = CAST(:id AS uuid)', [':id' => $personId])->queryScalar());

            $savepoint = $db->beginTransaction();
            try {
                $db->createCommand("UPDATE core.privacy_consents SET document_version = 'tampered' WHERE id = CAST(:id AS uuid)", [':id' => $first['id']])->execute();
                throw new \RuntimeException('Immutable evidence was changed.');
            } catch (\Yiisoft\Db\Exception\Exception $exception) {
                assertTrue(str_contains($exception->getMessage(), 'Consent evidence is immutable'));
                $savepoint->rollBack();
            }
        } finally {
            $transaction->rollBack();
        }
    }

    public function activeUniquenessAndHashLengthAreDatabaseInvariants(FunctionalTester $tester): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        $transaction = $db->beginTransaction();
        try {
            $personId = $db->createCommand("INSERT INTO core.persons (given_name, family_name) VALUES ('Consent', 'Invariant') RETURNING id::text")->queryScalar();
            $accountId = $db->createCommand(
                "INSERT INTO core.accounts (person_id, account_type, status) VALUES (CAST(:person AS uuid), 'human', 'active') RETURNING id::text",
                [':person' => $personId],
            )->queryScalar();
            $sql = <<<'SQL'
                INSERT INTO core.privacy_consents
                    (granted_by_account_id, subject_person_id, granted_by_person_id, consent_code,
                     purpose_code, document_version, document_sha256, locale, source)
                VALUES (CAST(:account AS uuid), CAST(:person AS uuid), CAST(:person AS uuid),
                        'test.processing', 'test.processing', 'v1', decode(:hash, 'hex'), 'en-US', 'test')
                SQL;
            $db->createCommand($sql, [':account' => $accountId, ':person' => $personId, ':hash' => str_repeat('a', 64)])->execute();
            foreach ([str_repeat('b', 64), 'abcd'] as $hash) {
                $savepoint = $db->beginTransaction();
                try {
                    $db->createCommand($sql, [':account' => $accountId, ':person' => $personId, ':hash' => $hash])->execute();
                    throw new \RuntimeException('Invalid consent row was accepted.');
                } catch (\Yiisoft\Db\Exception\Exception) {
                    $savepoint->rollBack();
                }
            }
            assertSame(1, (int) $db->createCommand('SELECT count(*) FROM core.privacy_consents WHERE subject_person_id = CAST(:id AS uuid)', [':id' => $personId])->queryScalar());
        } finally {
            $transaction->rollBack();
        }
    }
}
