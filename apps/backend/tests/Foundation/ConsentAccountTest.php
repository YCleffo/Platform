<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Consent\Application\ConsentDefinitionRegistry;
use App\Core\Consent\Application\ConsentService;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Environment;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class ConsentAccountTest extends TestCase
{
    /** @return iterable<string, array{string,string}> */
    public static function unavailableActors(): iterable
    {
        foreach (['grant', 'list', 'withdraw'] as $operation) {
            yield $operation . ' after account disabled' => [$operation, "UPDATE core.accounts SET disabled_at=now() WHERE id=:id"];
            yield $operation . ' after login lock' => [$operation, "UPDATE core.accounts SET locked_until=now()+interval '1 day' WHERE id=:id"];
            yield $operation . ' for archived account' => [$operation, "UPDATE core.accounts SET status='archived', archived_at=now() WHERE id=:id"];
            yield $operation . ' for inactive person' => [$operation, "UPDATE core.persons SET status='inactive' WHERE id=(SELECT person_id FROM core.accounts WHERE id=:id)"];
        }
    }

    /** @param literal-string $change */
    #[DataProvider('unavailableActors')]
    public function testAccountMustStillBeUsableAtConsentTime(string $operation, string $change): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $tx = $db->beginTransaction();
        try {
            $person = (string) $db->createCommand(
                "INSERT INTO core.persons(given_name,family_name) VALUES ('Consent','Account') RETURNING id::text",
            )->queryScalar();
            $account = (string) $db->createCommand(
                "INSERT INTO core.accounts(person_id,account_type,status) VALUES (:person,'human','active') RETURNING id::text",
                [':person' => $person],
            )->queryScalar();
            $service = $container->get(ConsentService::class);
            $review = $container->get(ConsentDefinitionRegistry::class)->get('test.processing');
            self::assertNotNull($review);
            $grant = static fn(): array => $service->grantForSubject(
                $account,
                $person,
                $review->code,
                'en-US',
                (string) $db->createCommand('SELECT uuidv7()::text')->queryScalar(),
                null,
                $review->currentDocumentVersion,
                $review->currentDocumentSha256Hex,
            );
            self::assertSame([], $service->list($account)['consents']);
            if ($operation !== 'grant') {
                self::assertTrue($grant()['current']);
            }
            self::assertSame(1, $db->createCommand($change, [':id' => $account])->execute());
            try {
                match ($operation) {
                    'list' => $service->list($account),
                    'grant' => $grant(),
                    'withdraw' => $service->withdrawForSubject($account, $person, $review->code),
                };
                self::fail('Consent operation accepted an unavailable actor.');
            } catch (DomainException $e) {
                self::assertSame('A human Person is required for consent.', $e->getMessage());
            }
            $rows = $db->createCommand(
                'SELECT withdrawn_at FROM core.privacy_consents WHERE subject_person_id=:id',
                [':id' => $person],
            )->queryAll();
            self::assertSame($operation === 'grant' ? [] : [['withdrawn_at' => null]], $rows);
        } finally {
            $tx->rollBack();
        }
    }
}
