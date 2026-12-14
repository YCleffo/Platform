<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use App\Tests\Support\OpenApiResponse;
use Codeception\Util\HttpCode;
use PHPUnit\Framework\Assert;

final readonly class AccountsCest
{
    private const string CONTRACT = 'core-organizations-accounts.yaml';

    public function _before(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
        $I->amAuthenticatedSuperadmin();
    }

    public function _after(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
    }

    public function createReadAndListSafeAccount(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/core/accounts', [
            'accountType' => 'service',
            'label' => 'API integration service',
        ]);

        OpenApiResponse::see($I, self::CONTRACT, 'post', '/api/core/accounts', HttpCode::CREATED);
        $created = $this->response($I);
        $id = (string) $created['data']['id'];
        $I->dontSeeResponseContains('securityStamp');

        $I->sendGET('/api/core/accounts/' . $id);
        OpenApiResponse::see($I, self::CONTRACT, 'get', '/api/core/accounts/{id}', HttpCode::OK);
        $I->seeResponseContainsJson([
            'data' => [
                'id' => $id,
                'accountType' => 'service',
                'label' => 'API integration service',
            ],
        ]);
        $I->dontSeeResponseContains('securityStamp');

        $I->sendGET('/api/core/accounts?limit=10&offset=0');
        OpenApiResponse::see($I, self::CONTRACT, 'get', '/api/core/accounts', HttpCode::OK);
        $I->seeResponseContainsJson([
            'data' => [
                'pagination' => [
                    'limit' => 10,
                    'offset' => 0,
                ],
            ],
        ]);
    }

    public function searchMatchesLabelsAndIdsBeforePagination(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        foreach (['One', 'Two'] as $suffix) {
            $I->sendPOST('/api/core/accounts', ['accountType' => 'service', 'label' => 'Audit_% ' . $suffix]);
            $I->seeResponseCodeIs(HttpCode::CREATED);
        }
        $id = (string) $this->response($I)['data']['id'];
        $I->sendGET('/api/core/accounts', ['q' => '  AUDIT_% ', 'limit' => 1, 'offset' => 1]);
        OpenApiResponse::see($I, self::CONTRACT, 'get', '/api/core/accounts', HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['items' => [['id' => $id]], 'pagination' => ['total' => 2]]]);
        $I->sendGET('/api/core/accounts', ['q' => strtoupper($id)]);
        $I->seeResponseContainsJson(['data' => ['items' => [['id' => $id]], 'pagination' => ['total' => 1]]]);
        $I->sendGET('/api/core/accounts', ['q' => 'audit%']);
        $I->seeResponseContainsJson(['data' => ['items' => [], 'pagination' => ['total' => 0]]]);
        foreach (["bad\nlabel", str_repeat('a', 161), ['bad']] as $query) {
            $I->sendGET('/api/core/accounts', ['q' => $query]);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        }
        $I->amAuthenticatedWithPermissions([]);
        $I->sendGET('/api/core/accounts', ['q' => $id]);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->dontSeeResponseContains($id);
    }

    public function rejectsHumanAccountWithoutPerson(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/core/accounts', ['accountType' => 'human']);

        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->seeResponseContainsJson(['error' => ['code' => 'validation.failed']]);
    }

    public function statusCountsCoverAllMatchingAccountsBeforePagination(ApiTester $I): void
    {
        ApiTester::getDb()->createCommand(<<<'SQL'
            INSERT INTO core.accounts (account_type, status, label, created_at, disabled_at, archived_at)
            SELECT 'service',
                (CASE fixture WHEN 102 THEN 'disabled' WHEN 103 THEN 'archived' ELSE 'active' END)::core.account_status,
                'Status count fixture ' || fixture,
                now() - (104 - fixture) * interval '1 second',
                CASE WHEN fixture >= 102 THEN now() END,
                CASE WHEN fixture = 103 THEN now() END
            FROM generate_series(1, 103) AS fixture
            SQL)->execute();

        $I->amAuthenticatedWithPermissions(['core.accounts.read']);
        foreach ([0, 101, 102] as $offset) {
            $I->sendGET('/api/core/accounts', ['q' => 'status count fixture', 'limit' => 1, 'offset' => $offset, 'includeStatusCounts' => '1']);
            OpenApiResponse::see($I, self::CONTRACT, 'get', '/api/core/accounts', HttpCode::OK);
            $data = $this->response($I)['data'];
            Assert::assertCount($offset < 102 ? 1 : 0, $data['items']);
            Assert::assertSame(102, $data['pagination']['total']);
            Assert::assertSame(['active' => 101, 'disabled' => 1], array_column($data['statusCounts'], 'count', 'status'));
        }

        $I->sendGET('/api/core/accounts', ['q' => 'no matching status count fixture', 'includeStatusCounts' => '1']);
        OpenApiResponse::see($I, self::CONTRACT, 'get', '/api/core/accounts', HttpCode::OK);
        $empty = $this->response($I)['data'];
        Assert::assertSame([], $empty['statusCounts']);
        Assert::assertSame(0, $empty['pagination']['total']);
        $I->sendGET('/api/core/accounts', ['q' => 'status count fixture', 'limit' => 1]);
        OpenApiResponse::see($I, self::CONTRACT, 'get', '/api/core/accounts', HttpCode::OK);
        Assert::assertArrayNotHasKey('statusCounts', $this->response($I)['data']);

        $I->amAuthenticatedWithPermissions([]);
        $I->sendGET('/api/core/accounts', ['includeStatusCounts' => '1']);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->dontSeeResponseContains('statusCounts');
    }

    public function rejectsUnsafeAccountLabelsAtValidationBoundary(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        foreach (['   ', "bad\0label", "bad\nlabel", str_repeat('a', 161)] as $label) {
            $I->sendPOST('/api/core/accounts', ['accountType' => 'service', 'label' => $label]);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
            $I->seeResponseContainsJson(['error' => ['code' => 'validation.failed']]);
        }
    }

    public function securityLifecycleUsesNamedOperations(ApiTester $I): void
    {
        $target = $I->havePasswordAccount();

        $I->sendPOST('/api/core/accounts/' . $target['accountId'] . '/disable');
        OpenApiResponse::see($I, self::CONTRACT, 'post', '/api/core/accounts/{id}/disable', HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['status' => 'disabled']]);

        $I->sendPOST('/api/core/accounts/' . $target['accountId'] . '/enable');
        OpenApiResponse::see($I, self::CONTRACT, 'post', '/api/core/accounts/{id}/enable', HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['status' => 'active']]);

        $I->sendPOST('/api/core/accounts/' . $target['accountId'] . '/archive');
        OpenApiResponse::see($I, self::CONTRACT, 'post', '/api/core/accounts/{id}/archive', HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['status' => 'archived']]);
        $I->sendGET('/api/core/accounts', ['q' => $target['accountId']]);
        $I->seeResponseContainsJson(['data' => ['items' => [], 'pagination' => ['total' => 0]]]);
    }

    /** @return array<string, mixed> */
    private function response(ApiTester $I): array
    {
        /** @var array<string, mixed> */
        return json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
    }
}
