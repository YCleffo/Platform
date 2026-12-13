<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use App\Tests\Support\OpenApiResponse;
use Codeception\Util\HttpCode;

final readonly class AuditEventsCest
{
    private const string CONTRACT = 'core-organizations-accounts.yaml';

    public function _before(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
    }

    public function _after(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
    }

    public function filterByActorLiteralActionPrefixAndResult(ApiTester $I): void
    {
        $actor = $I->amAuthenticatedSuperadmin()['accountId'];
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/core/organizations', ['code' => 'test.audit.filters', 'name' => 'Audit filters']);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $path = '/api/core/audit-events';
        $filters = ['actorAccountId' => $actor, 'action' => 'organization.', 'success' => 'true'];
        $I->sendGET($path, $filters);
        OpenApiResponse::see($I, self::CONTRACT, 'get', $path, HttpCode::OK);
        $I->seeResponseContainsJson(['data' => [
            'items' => [['action' => 'organization.created', 'actorAccountId' => $actor, 'success' => true]],
            'pagination' => ['total' => 1],
        ]]);
        $other = $I->amAuthenticatedSuperadmin()['accountId'];
        foreach ([['action' => 'organization_'], ['success' => 'false'], ['actorAccountId' => $other]] as $filter) {
            $I->sendGET($path, $filter + $filters);
            $I->seeResponseCodeIs(HttpCode::OK);
            $I->seeResponseContainsJson(['data' => ['items' => [], 'pagination' => ['total' => 0]]]);
        }
        foreach ([['actorAccountId' => str_repeat('-', 36)], ['action' => "bad\0"], ['success' => 'bad']] as $filter) {
            $I->sendGET($path, $filter);
            OpenApiResponse::see($I, self::CONTRACT, 'get', $path, HttpCode::UNPROCESSABLE_ENTITY);
        }
        $I->amAuthenticatedWithPermissions(['core.accounts.read']);
        $I->sendGET($path, $filters);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->dontSeeResponseContains($actor);
    }
}
