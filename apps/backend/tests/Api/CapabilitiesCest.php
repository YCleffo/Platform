<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use Codeception\Util\HttpCode;

use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertTrue;

final readonly class CapabilitiesCest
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

    public function onlyEffectiveValuesAreReturned(ApiTester $I): void
    {
        $path = '/api/auth/me/capabilities';
        $I->sendGET($path);
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
        $db = ApiTester::getDb();
        $actor = (string) $db->createCommand("INSERT INTO core.persons (given_name, family_name) VALUES ('Actor', 'Fixture') RETURNING id::text")->queryScalar();
        $account = (string) $db->createCommand(
            "INSERT INTO core.accounts (person_id, account_type, status) VALUES (:id, 'human', 'active') RETURNING id::text",
            [':id' => $actor],
        )->queryScalar();
        $I->amAuthenticatedAccount($account);
        $db->createCommand(
            "INSERT INTO core.modules (code,name,version,enabled,enabled_at) VALUES ('chat','Chat','1',true,now())
             ON CONFLICT (code) DO UPDATE SET enabled=true, enabled_at=now(), disabled_at=NULL",
        )->execute();
        $db->createCommand(
            "INSERT INTO core.feature_flags (code,enabled,rollout_percent,config)
             VALUES ('chat.calls.video',true,100,CAST(:config AS jsonb))",
            [':config' => json_encode(['users' => [$account => false]], JSON_THROW_ON_ERROR)],
        )->execute();
        $I->sendGET($path);
        $I->seeResponseCodeIs(HttpCode::OK);
        $data = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data'];
        assertTrue($data['modules']['chat']);
        assertTrue($data['features']['chat.calls.audio']);
        assertFalse($data['features']['chat.calls.video']);
        assertSame([], $data['limits']);
        $I->dontSeeResponseContains($account);
        $I->haveHttpHeader('X-Platform-Organization', '01900000-0000-7000-8000-000000000014');
        $I->sendGET($path);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
    }
}
