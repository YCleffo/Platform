<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use Codeception\Util\HttpCode;

use function PHPUnit\Framework\assertSame;

final readonly class CustomRolesCest
{
    public function _before(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
        $I->haveHttpHeader('Content-Type', 'application/json');
    }

    public function _after(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
    }

    public function customRoleLifecycleAndProtectedSystemRoles(ApiTester $I): void
    {
        $I->sendPOST('/api/core/roles', ['code' => 'custom.editor', 'name' => 'Editor']);
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
        $I->amAuthenticatedSuperadmin();
        $I->sendPOST('/api/core/roles', ['code' => 'custom.editor', 'name' => 'Editor']);
        $I->seeResponseCodeIs(HttpCode::OK);
        $role = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data'];
        assertSame('custom.editor', $role['code']);
        $id = $role['id'];
        $I->sendPUT('/api/core/roles/' . $id . '/permissions', ['permissions' => ['core.accounts.read', 'core.rbac.read']]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendGET('/api/core/roles/' . $id . '/permissions');
        $I->seeResponseCodeIs(HttpCode::OK);
        assertSame(['core.accounts.read', 'core.rbac.read'], json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['permissions']);
        $path = '/api/core/roles/' . $id . '/permissions';
        $original = ['core.rbac.read', 'core.accounts.read'];
        $I->sendPUT($path, ['permissions' => ['core.rbac.read'], 'expectedPermissions' => $original]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendPUT($path, ['expectedPermissions' => $original, 'permissions' => ['core.accounts.read']]);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->sendPUT($path, ['permissions' => [], 'expectedPermissions' => []]);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        foreach ([null, 'core.rbac.read', ['core.rbac.read', 'core.rbac.read']] as $invalid) {
            $I->sendPUT($path, ['permissions' => [], 'expectedPermissions' => $invalid]);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        }
        $I->sendGET($path);
        $I->seeResponseCodeIs(HttpCode::OK);
        assertSame(['core.rbac.read'], json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['permissions']);
        $I->sendGET('/api/core/audit-events?action=core.rbac.permissions_updated');
        $I->seeResponseCodeIs(HttpCode::OK);
        $items = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['items'];
        $changes = array_values(array_filter($items, static fn(array $event): bool => $event['resourceId'] === $id));
        assertSame(2, count($changes));
        assertSame('custom.editor', $changes[0]['metadata']['roleCode']);
        assertSame('core.accounts.read', $changes[0]['metadata']['revokedPermission']);
        assertSame(1, $changes[0]['metadata']['revokedCount']);
        assertSame(0, $changes[0]['metadata']['grantedCount']);
        assertSame(1, $changes[0]['metadata']['permissionCount']);
        assertSame(2, $changes[1]['metadata']['grantedCount']);
        assertSame(2, $changes[1]['metadata']['permissionCount']);
        $I->sendPUT($path, ['permissions' => $original, 'expectedPermissions' => ['core.rbac.read']]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendGET('/api/core/audit-events?action=core.rbac.permissions_updated&limit=1');
        $I->seeResponseCodeIs(HttpCode::OK);
        $change = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['items'][0];
        assertSame($id, $change['resourceId']);
        assertSame('core.accounts.read', $change['metadata']['grantedPermission']);
        assertSame(2, $change['metadata']['permissionCount']);
        $I->sendPATCH('/api/core/roles/' . $id, ['name' => 'Senior Editor']);
        $I->seeResponseCodeIs(HttpCode::OK);
        assertSame('Senior Editor', json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['name']);
        $I->sendPUT('/api/core/roles/' . $id . '/permissions', ['permissions' => ['missing.permission']]);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);

        $system = ApiTester::getDb()->createCommand("SELECT id::text FROM core.roles WHERE code = 'core.superadmin'")->queryScalar();
        $I->sendPATCH('/api/core/roles/' . $system, ['name' => 'Renamed']);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->sendDELETE('/api/core/roles/' . $system);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->sendPUT('/api/core/roles/' . $system . '/permissions', ['permissions' => []]);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);

        $I->sendDELETE('/api/core/roles/' . $id);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendGET('/api/core/roles/' . $id . '/permissions');
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }
}
