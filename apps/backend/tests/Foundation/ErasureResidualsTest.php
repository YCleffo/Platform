<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Console\ErasureResidualsCommand;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Environment;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class ErasureResidualsTest extends TestCase
{
    public function testScanListsResidualCategoriesOnlyForCompletedCasesAndDoesNotChangeData(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $db);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $tx = $db->beginTransaction();
        try {
            $account = (string) $db->createCommand("INSERT INTO core.accounts (account_type, status, label)
                VALUES ('system', 'active', 'Fixture') RETURNING id::text")->queryScalar();
            $org = $db->createCommand("INSERT INTO core.organizations (code,name) VALUES ('residual.test','Fixture') RETURNING id::text")->queryScalar();
            $person = (string) $db->createCommand("INSERT INTO core.persons (given_name,family_name)
                VALUES ('Private','Example') RETURNING id::text")->queryScalar();
            $room = $db->createCommand("INSERT INTO chat.rooms (organization_id,title)
                VALUES (CAST(:org AS uuid),'HiddenTitle') RETURNING id::text", [':org' => $org])->queryScalar();
            $db->createCommand("INSERT INTO chat.members (room_id,organization_id,person_id)
                VALUES (:room,:org,:person)", [':room' => $room, ':org' => $org, ':person' => $person])->execute();
            $db->createCommand("INSERT INTO core.person_contacts (person_id,contact_type,value,normalized_value)
                VALUES (:person,'email','private@example.test','private@example.test')", [':person' => $person])->execute();
            $createCase = fn(string $status): string => (string) $db->createCommand(
                "INSERT INTO core.privacy_erasure_cases (subject_person_id,reason_code,status,created_at,completed_at,updated_at,created_by_account_id)
                 VALUES (:person,'test.residual',:status,now(),CASE WHEN :done THEN now() END,now(),:actor) RETURNING id::text",
                [':person' => $person, ':status' => $status, ':done' => $status === 'completed', ':actor' => $account],
            )->queryScalar();
            $cursor = $createCase('planned');
            $first = $createCase('completed');
            $unfinished = $createCase('failed');
            $last = $createCase('completed');

            $command = new CommandTester($container->get(ErasureResidualsCommand::class));
            self::assertSame(Command::INVALID, $command->execute(['--limit' => '0']));
            self::assertSame(Command::INVALID, $command->execute(['--after' => 'bad']));
            self::assertSame(Command::SUCCESS, $command->execute(['--after' => $cursor, '--limit' => '1']));
            $output = $command->getDisplay();
            self::assertStringContainsString('case=' . $first, $output);
            self::assertStringContainsString('chat.account', $output);
            self::assertStringContainsString('core.person_contact', $output);
            self::assertStringContainsString('subjectCoverage=incomplete', $output);
            self::assertStringContainsString('next=' . $first, $output);
            foreach ([$person, $account, $last, $unfinished, $room, 'HiddenTitle', 'private@example.test'] as $sensitive) {
                self::assertStringNotContainsString($sensitive, $output);
            }
            self::assertSame(Command::SUCCESS, $command->execute(['--after' => $first, '--limit' => '1']));
            self::assertStringContainsString('case=' . $last, $command->getDisplay());
            self::assertStringNotContainsString($unfinished, $command->getDisplay());
            self::assertStringNotContainsString('next=', $command->getDisplay());
            self::assertSame('completed', $db->createCommand('SELECT status FROM core.privacy_erasure_cases WHERE id=:id', [':id' => $first])->queryScalar());
            self::assertSame(1, (int) $db->createCommand('SELECT count(*) FROM chat.members WHERE room_id=:room', [':room' => $room])->queryScalar());
            self::assertSame(1, (int) $db->createCommand('SELECT count(*) FROM core.person_contacts WHERE person_id=:id', [':id' => $person])->queryScalar());
        } finally {
            $tx->rollBack();
        }
    }
}
