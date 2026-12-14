<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use App\Tests\Support\OpenApiResponse;
use Codeception\Util\HttpCode;

use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertStringContainsString;
use function PHPUnit\Framework\assertStringNotContainsString;

final readonly class OrganizationsCest
{
    private const string CONTRACT = 'core-organizations-accounts.yaml';

    public function _before(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
        $I->amAuthenticatedSuperadmin();
        $I->haveHttpHeader('Content-Type', 'application/json');
    }

    public function _after(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
    }

    public function membershipLifecycleAndMultipleOrganizations(ApiTester $I): void
    {
        $person = $this->person();
        $a = $this->organization($I, 'test.organization.a');
        $b = $this->organization($I, 'test.organization.b');
        $I->sendGET('/api/core/organizations');
        OpenApiResponse::see($I, self::CONTRACT, 'get', '/api/core/organizations', HttpCode::OK);
        $I->seeResponseContainsJson(['data' => [['id' => $a], ['id' => $b]]]);
        $I->sendPOST('/api/core/organizations', ['code' => 'test.organization.a', 'name' => 'Duplicate']);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->sendPOST('/api/core/organizations', ['code' => 'test.invalid', 'name' => 'Invalid', 'status' => 'active']);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);

        foreach ([$a, $b] as $organization) {
            $I->sendPOST('/api/core/organizations/' . $organization . '/members', ['personId' => $person]);
            OpenApiResponse::see($I, self::CONTRACT, 'post', '/api/core/organizations/{id}/members', HttpCode::CREATED);
        }
        $I->sendPOST('/api/core/organizations/' . $a . '/members', ['personId' => $person]);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->sendPOST('/api/core/organizations/' . $a . '/members', ['personId' => $person, 'role' => 'student']);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendGET('/api/core/organizations/' . $b . '/members');
        OpenApiResponse::see($I, self::CONTRACT, 'get', '/api/core/organizations/{id}/members', HttpCode::OK);
        $I->seeResponseContainsJson(['data' => [['personId' => $person, 'organizationId' => $b]]]);

        $I->sendPOST('/api/core/organizations/' . $a . '/members/' . $person . '/leave');
        OpenApiResponse::see($I, self::CONTRACT, 'post', '/api/core/organizations/{id}/members/{personId}/leave', HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['status' => 'left']]);
        $I->sendPOST('/api/core/organizations/' . $a . '/members/' . $person . '/leave');
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->sendPOST('/api/core/organizations/' . $a . '/members', ['personId' => $person]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
    }

    public function scopeAndPermissionMustBothHold(ApiTester $I): void
    {
        $actor = $this->person();
        $target = $this->person();
        $limited = $this->person();
        $outsider = $this->person();
        $a = $this->organization($I, 'test.scope.a');
        $b = $this->organization($I, 'test.scope.b');
        foreach ([[$a, $actor], [$a, $limited], [$b, $target], [$b, $outsider]] as [$organization, $person]) {
            $I->sendPOST('/api/core/organizations/' . $organization . '/members', ['personId' => $person]);
            $I->seeResponseCodeIs(HttpCode::CREATED);
        }
        $auth = $I->amAuthenticatedWithPermissions([
            'core.organizations.read', 'core.organization_memberships.read', 'core.organization_memberships.manage',
        ]);
        $this->attachPerson($auth['accountId'], $actor);
        $I->sendGET('/api/core/organizations/' . $a . '/members');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendGET('/api/core/organizations/' . $b . '/members');
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->sendPOST('/api/core/organizations/' . $b . '/members', ['personId' => $actor]);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->sendGET('/api/core/organizations');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => [['id' => $a]]]);
        $I->dontSeeResponseContains($b);

        $I->sendGET('/api/core/organizations/page?q=test.scope');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['items' => [['id' => $a]], 'pagination' => ['total' => 1]]]);
        $I->dontSeeResponseContains($b);
        $I->sendGET('/api/core/organizations/page?q=test.scope.b');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['items' => [], 'pagination' => ['total' => 0]]]);

        ApiTester::getDb()->createCommand(<<<'SQL'
            INSERT INTO core.privacy_processing_blocks
                (subject_person_id, scope_type, resource_type, resource_id, reason_code, started_at, created_by_account_id)
            SELECT person_id, 'resource', 'core.organization_membership', id, 'test.block', now() - interval '1 minute', CAST(:actor AS uuid)
            FROM core.organization_memberships
            WHERE organization_id = CAST(:organization AS uuid) AND person_id = CAST(:person AS uuid)
            SQL, [':actor' => $auth['accountId'], ':organization' => $a, ':person' => $actor])->execute();
        $I->sendGET('/api/core/organizations/page?q=test.scope');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['items' => [], 'pagination' => ['total' => 0]]]);
        $I->dontSeeResponseContains($a);

        $withoutPermission = $I->amAuthenticatedWithPermissions(['core.organizations.read']);
        $this->attachPerson($withoutPermission['accountId'], $limited);
        $I->sendGET('/api/core/organizations/' . $a . '/members');
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);

        $withoutScope = $I->amAuthenticatedWithPermissions(['core.organization_memberships.read']);
        $this->attachPerson($withoutScope['accountId'], $outsider);
        $I->sendGET('/api/core/organizations/' . $a . '/members');
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->sendGET('/api/core/organizations/page');
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
    }

    public function organizationPageLimitsSearchAndSortBeforeSlicing(ApiTester $I): void
    {
        ApiTester::getDb()->createCommand(<<<'SQL'
            INSERT INTO core.organizations (code, name, created_at)
            SELECT 'test.page.' || lpad(i::text, 2, '0'),
                   'Test page ' || lpad((32 - i)::text, 2, '0'), now() - i * interval '1 minute'
            FROM generate_series(1, 31) i
            SQL)->execute();

        $path = '/api/core/organizations/page';
        $I->sendGET($path . '?q=TEST.PAGE.');
        OpenApiResponse::see($I, self::CONTRACT, 'get', $path, HttpCode::OK);
        $first = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data'];
        assertSame(['limit' => 25, 'offset' => 0, 'total' => 31], $first['pagination']);
        assertCount(25, $first['items']);
        assertSame('test.page.01', $first['items'][0]['code']);
        assertSame('test.page.25', $first['items'][24]['code']);

        $I->sendGET($path . '?q=test.page.&sort=name&direction=asc&limit=2&offset=2');
        $I->seeResponseCodeIs(HttpCode::OK);
        $sorted = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data'];
        assertSame(['test.page.29', 'test.page.28'], array_column($sorted['items'], 'code'));

        $I->sendGET($path . '?q=test.page.&sort=createdAt&direction=desc&offset=25');
        $I->seeResponseCodeIs(HttpCode::OK);
        $last = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data'];
        assertSame(['limit' => 25, 'offset' => 25, 'total' => 31], $last['pagination']);
        assertSame('test.page.26', $last['items'][0]['code']);
        assertCount(6, $last['items']);

        $I->sendGET($path . '?q=%25');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['items' => [], 'pagination' => ['total' => 0]]]);
        foreach (['limit=101', 'direction=sideways', 'sort=unsupported', 'q[]=test'] as $invalid) {
            $I->sendGET($path . '?' . $invalid);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        }
        $I->deleteHeader('Authorization');
        $I->sendGET($path);
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
    }

    public function restoresAccountSettingsWithTheFirstPage(ApiTester $I): void
    {
        $first = $this->organization($I, 'test.restore.a');
        $last = $this->organization($I, 'test.restore.z');
        $person = $this->person();
        $I->sendPOST('/api/core/organizations/' . $first . '/members', ['personId' => $person]);
        $I->seeResponseCodeIs(HttpCode::CREATED);

        $values = [
            'collections.admin.organizations.pagination' => ['size' => 10, 'offset' => 90],
            'collections.admin.organizations.sort' => ['key' => 'code', 'direction' => 'desc'],
            'shell.admin.sidebar.collapsed' => true,
        ];
        foreach ($values as $key => $value) {
            $I->sendPUT('/api/workspace/preferences', ['scope' => 'global', 'key' => $key, 'value' => $value]);
            $I->seeResponseCodeIs(HttpCode::OK);
        }

        $path = '/api/core/organizations/page';
        $restored = $path . '?restorePreferences=1&q=test.restore';
        $I->sendGET($restored);
        OpenApiResponse::see($I, self::CONTRACT, 'get', $path, HttpCode::OK);
        assertStringContainsString('no-store', (string) $I->grabHttpHeader('Cache-Control'));
        assertSame([$last, $first], $I->grabDataFromResponseByJsonPath('$.data.items[*].id'));
        $I->seeResponseContainsJson(['data' => [
            'pagination' => ['limit' => 10, 'offset' => 0, 'total' => 2],
            'workspacePreferences' => ['preferences' => $values],
        ]]);

        $I->sendGET($restored . '&limit=1&offset=0&sort=code&direction=asc');
        $I->seeResponseCodeIs(HttpCode::OK);
        assertSame([$first], $I->grabDataFromResponseByJsonPath('$.data.items[*].id'));

        $auth = $I->amAuthenticatedWithPermissions(['core.organizations.read']);
        $this->attachPerson($auth['accountId'], $person);
        $I->sendGET($restored);
        $I->seeResponseCodeIs(HttpCode::OK);
        assertSame([$first], $I->grabDataFromResponseByJsonPath('$.data.items[*].id'));
        $I->seeResponseContainsJson(['data' => [
            'pagination' => ['limit' => 25, 'offset' => 0, 'total' => 1],
            'workspacePreferences' => ['items' => []],
        ]]);
        $I->dontSeeResponseContains('shell.admin.sidebar.collapsed');
    }

    public function createPermissionAndMutationAudit(ApiTester $I): void
    {
        $I->amAuthenticatedSuperadmin();
        $person = $this->person();
        $organization = $this->organization($I, 'test.audit.first');
        $I->sendPOST('/api/core/organizations/' . $organization . '/members', ['personId' => $person]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->sendPOST('/api/core/organizations/' . $organization . '/members/' . $person . '/leave');
        $I->seeResponseCodeIs(HttpCode::OK);
        $rows = ApiTester::getDb()->createCommand(<<<'SQL'
            SELECT action, metadata::text FROM core.audit_events
            WHERE action IN ('organization.created', 'organization_membership.added', 'organization_membership.left')
            ORDER BY id
            SQL)->queryAll();
        assertCount(3, $rows);
        assertSame(
            ['organization.created', 'organization_membership.added', 'organization_membership.left'],
            array_column($rows, 'action'),
        );
        foreach ($rows as $row) {
            assertStringNotContainsString('name', $row['metadata']);
            assertStringNotContainsString('email', $row['metadata']);
            assertStringNotContainsString('phone', $row['metadata']);
        }

        $I->amAuthenticatedWithPermissions(['core.organizations.manage']);
        $I->sendPOST('/api/core/organizations', ['code' => 'test.audit.allowed', 'name' => 'Allowed']);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->amAuthenticatedWithPermissions([]);
        $I->sendPOST('/api/core/organizations', ['code' => 'test.audit.denied', 'name' => 'Denied']);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
    }

    private function person(): string
    {
        return (string) ApiTester::getDb()->createCommand(
            "INSERT INTO core.persons (given_name, family_name) VALUES ('Test', 'Member') RETURNING id::text",
        )->queryScalar();
    }

    private function attachPerson(string $accountId, string $personId): void
    {
        ApiTester::getDb()->createCommand(
            'UPDATE core.accounts SET person_id = CAST(:person AS uuid) WHERE id = CAST(:account AS uuid)',
            [':person' => $personId, ':account' => $accountId],
        )->execute();
    }

    private function organization(ApiTester $I, string $code): string
    {
        $I->sendPOST('/api/core/organizations', ['code' => $code, 'name' => $code]);
        OpenApiResponse::see($I, self::CONTRACT, 'post', '/api/core/organizations', HttpCode::CREATED);
        $response = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        return (string) $response['data']['id'];
    }
}
