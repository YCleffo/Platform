<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Privacy\Application\CorePrivacyContributorCoverage;
use App\Core\Privacy\Application\PagedPersonalDataContributor;
use App\Core\Privacy\Application\PersonalDataContributorRegistry;
use App\Core\Privacy\Application\PersonalDataErasureHandlerRegistry;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\RetentionCandidateContributorRegistry;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Environment;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

require_once __DIR__ . '/ActivityPrivacyFixture.php';

final class ActivityParticipantPrivacyTest extends TestCase
{
    public function testParticipantWithoutEducationHasIndependentInventoryPagedExportAndGuardedErasure(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $db);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $transaction = $db->beginTransaction();
        try {
            $person = (string) $db->createCommand("INSERT INTO core.persons (given_name, family_name)
                VALUES ('Independent', 'Participant') RETURNING id::text")->queryScalar();
            $account = (string) $db->createCommand("INSERT INTO core.accounts (person_id, account_type, status)
                VALUES (:person, 'human', 'active') RETURNING id::text", [':person' => $person])->queryScalar();
            $other = (string) $db->createCommand('SELECT uuidv7()::text')->queryScalar();
            $db->createCommand(<<<'SQL'
                WITH item AS (
                    INSERT INTO activity.items (organization_id, plugin_code, author_person_id, title)
                    VALUES (uuidv7(), 'platform-typing', :other, 'Standalone') RETURNING id, organization_id
                ), version AS (
                    INSERT INTO activity.versions (activity_id, version_number, title)
                    SELECT id, 1, 'Standalone' FROM item RETURNING id, activity_id
                ), attempts AS (
                    INSERT INTO activity.attempts
                        (organization_id, activity_id, version_id, participant_person_id, answers, draft_state, review_notes)
                    SELECT item.organization_id, item.id, version.id, CAST(:subject AS uuid),
                        jsonb_build_object('typedText', n), '{"answerKey":"secret"}', 'review-private'
                    FROM item JOIN version ON version.activity_id = item.id CROSS JOIN generate_series(1, 201) n
                    RETURNING id
                )
                INSERT INTO activity.attempt_events (attempt_id, to_state)
                SELECT id, 'CREATED' FROM attempts
                SQL, [':other' => $other, ':subject' => $person])->execute();
            $coverage = $container->get(CorePrivacyContributorCoverage::class);
            self::assertContains('activity.attempts:retention', $coverage->missingForSubject($person, []));
            $inventory = [];
            foreach ($container->get(RetentionCandidateContributorRegistry::class)->inventories() as $source) {
                $inventory[$source->resourceType()] = $source->resourceIds($person);
            }
            self::assertSame([$person], $inventory['activity.attempts']);
            self::assertSame([], $inventory['education.workspace'] ?? []);
            $context = new PersonalDataExportContext($person, $other, $person, $account, null, new DateTimeImmutable());
            $records = [];
            foreach ($container->get(PersonalDataContributorRegistry::class)->all() as $exporter) {
                if ($exporter->code() !== 'activity.attempts') {
                    continue;
                }
                self::assertInstanceOf(PagedPersonalDataContributor::class, $exporter);
                $pages = [...$exporter->pages($context)];
                self::assertCount(2, $pages);
                foreach ($pages as $page) {
                    self::assertSame(['activity'], $page->dataCategories);
                    array_push($records, ...$page->records);
                }
            }
            self::assertCount(201, array_unique(array_column($records, 'id')));
            $json = json_encode($records, JSON_THROW_ON_ERROR);
            self::assertStringContainsString('typedText', $json);
            self::assertStringNotContainsString('secret', $json);
            self::assertStringNotContainsString('review-private', $json);
            $handlers = $container->get(PersonalDataErasureHandlerRegistry::class);
            $handler = $handlers->forAction('activity.attempts', 'delete');
            self::assertNotNull($handler);
            self::assertNull($handlers->forAction('activity.attempts', 'anonymize'));
            self::assertTrue($handler->owns($person, $person));
            self::assertFalse($handler->owns($other, $person));
            try {
                $handler->execute($person, $person, 'delete', $other);
                self::fail('Missing erasure item must not authorize deletion.');
            } catch (DomainException) {
                self::assertTrue($handler->owns($person, $person));
            }
            $item = ActivityPrivacyFixture::approvedItem($db, $person, $account);
            self::assertSame('deleted', $handler->execute($person, $person, 'delete', $item));
            self::assertSame('deleted', $handler->execute($person, $person, 'delete', $item));
            self::assertSame('deleted', $handler->reconcile($item));
            self::assertFalse($handler->owns($person, $person));
            self::assertSame(0, (int) $db->createCommand(
                'SELECT count(*) FROM activity.attempt_events WHERE attempt_id = ANY(CAST(:ids AS uuid[]))',
                [':ids' => '{' . implode(',', array_column($records, 'id')) . '}'],
            )->queryScalar());
        } finally {
            $transaction->rollBack();
        }
    }
}
