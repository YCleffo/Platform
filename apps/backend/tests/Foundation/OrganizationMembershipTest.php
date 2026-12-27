<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Api\OrganizationAction;
use App\Core\Organization\Application\OrganizationAccessPolicy;
use App\Core\Organization\Application\OrganizationService;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Environment;
use App\Workspace\Application\WorkspacePreferencesService;
use HttpSoft\Message\ServerRequest;
use PHPUnit\Framework\TestCase;
use Yiisoft\DataResponse\DataStream\DataStream;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\Route;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class OrganizationMembershipTest extends TestCase
{
    public function testMemberPagesCountOnlyVisibleRowsAndExposeContinuationBeyondLegacyLimit(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $transaction = $db->beginTransaction();
        try {
            $org = $db->createCommand("INSERT INTO core.organizations(code,name)
                VALUES(:code,'Memberships') RETURNING id::text", [':code' => 'test.members.' . bin2hex(random_bytes(8))])->queryScalar();
            $db->createCommand("WITH people AS (
                INSERT INTO core.persons(given_name,family_name)
                SELECT 'Test', 'Member ' || n FROM generate_series(1,1002) n RETURNING id)
                INSERT INTO core.organization_memberships(organization_id,person_id)
                SELECT CAST(:org AS uuid),id FROM people", [':org' => $org])->execute();
            $rows = $db->createCommand('SELECT id::text,person_id::text FROM core.organization_memberships
                WHERE organization_id=CAST(:org AS uuid) ORDER BY joined_at,id', [':org' => $org])->queryAll();
            $person = $rows[0]['person_id'];
            $account = $db->createCommand(
                "INSERT INTO core.accounts(person_id,account_type,status,label)
                VALUES(CAST(:person AS uuid),'human','active','Membership reader') RETURNING id::text",
                [':person' => $person],
            )->queryScalar();
            $db->createCommand("INSERT INTO core.account_roles(account_id,role_id)
                SELECT CAST(:account AS uuid),id FROM core.roles WHERE code='core.superadmin'", [':account' => $account])->execute();
            $db->createCommand(
                "INSERT INTO core.privacy_processing_blocks
                (subject_person_id,scope_type,resource_type,resource_id,reason_code,created_by_account_id,started_at)
                VALUES(CAST(:person AS uuid),'resource','core.organization_membership',CAST(:membership AS uuid),
                'subject_request',CAST(:account AS uuid),now()-interval '1 minute')",
                [':person' => $rows[1]['person_id'], ':membership' => $rows[1]['id'], ':account' => $account],
            )->execute();
            $route = new CurrentRoute();
            $route->setRouteWithArguments(Route::get('/members'), ['operation' => 'members', 'id' => $org]);
            $identity = new AuthenticatedIdentity($account, $person, $account, ['core.superadmin'], [], 'en-US', 'UTC');
            $load = static function (array $query) use ($container, $route, $identity): array {
                $request = (new ServerRequest(method: 'GET', queryParams: $query))
                    ->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $identity);
                $response = (new OrganizationAction())(
                    $request,
                    $route,
                    $container->get(OrganizationService::class),
                    $container->get(OrganizationAccessPolicy::class),
                    $container->get(ResponseFactory::class),
                    $container->get(WorkspacePreferencesService::class),
                );
                self::assertSame(200, $response->getStatusCode());
                $stream = $response->getBody();
                self::assertInstanceOf(DataStream::class, $stream);
                return [$stream->getData()['data'], $response];
            };
            [$legacy, $response] = $load([]);
            self::assertCount(1000, $legacy);
            self::assertSame('1001', $response->getHeaderLine('X-Total-Count'));
            self::assertStringContainsString('offset=1000', $response->getHeaderLine('Link'));
            self::assertNotContains($rows[1]['id'], array_column($legacy, 'id'));
            [$last] = $load(['limit' => '100', 'offset' => '1000']);
            self::assertSame(['limit' => 100, 'offset' => 1000, 'total' => 1001], $last['pagination']);
            self::assertSame([$rows[1001]['id']], array_column($last['items'], 'id'));
            [$past] = $load(['offset' => '1001']);
            self::assertSame([], $past['items']);
            self::assertSame(1001, $past['pagination']['total']);
        } finally {
            $transaction->rollBack();
        }
    }
}
