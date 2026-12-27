<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Privacy\Application\PersonalDataErasureHandlerRegistry;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final class ActivityPrivacyFixture
{
    public static function eraseAttempts(ContainerInterface $container, string $person, string $actor): void
    {
        $handler = $container->get(PersonalDataErasureHandlerRegistry::class)->forAction('activity.attempts', 'delete');
        Assert::assertNotNull($handler);
        Assert::assertTrue($handler->owns($person, $person), 'Education must leave canonical attempts for their own policy.');
        $item = self::approvedItem($container->get(ConnectionInterface::class), $person, $actor);
        Assert::assertSame('deleted', $handler->execute($person, $person, 'delete', $item));
        Assert::assertSame('deleted', $handler->reconcile($item));
    }

    public static function approvedItem(ConnectionInterface $db, string $person, string $actor): string
    {
        return (string) $db->createCommand(<<<'SQL'
            WITH c AS (
                INSERT INTO core.privacy_erasure_cases (subject_person_id, reason_code, status, created_at, updated_at, created_by_account_id)
                VALUES (:person, 'test.request', 'in_progress', now(), now(), :actor) RETURNING id
            )
            INSERT INTO core.privacy_erasure_items
                (case_id, resource_type, resource_id, policy_code, planned_action, status, created_at, updated_at)
            SELECT id, 'activity.attempts', :person, 'test.approved', 'delete', 'in_progress', now(), now() FROM c RETURNING id::text
            SQL, [':person' => $person, ':actor' => $actor])->queryScalar();
    }
}
