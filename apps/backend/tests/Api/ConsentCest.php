<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use Codeception\Util\HttpCode;

use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertTrue;

final readonly class ConsentCest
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

    public function selfConsentLifecycleAndAuthorization(ApiTester $I): void
    {
        $I->sendGET('/api/auth/me/consents');
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
        $db = ApiTester::getDb();
        $personId = $db->createCommand("INSERT INTO core.persons (given_name, family_name) VALUES ('Consent', 'Fixture') RETURNING id::text")->queryScalar();
        $accountId = $db->createCommand(
            "INSERT INTO core.accounts (person_id, account_type, status) VALUES (CAST(:person AS uuid), 'human', 'active') RETURNING id::text",
            [':person' => $personId],
        )->queryScalar();
        $I->amAuthenticatedAccount((string) $accountId);
        $I->sendGET('/api/auth/me/consents');
        $I->seeResponseCodeIs(HttpCode::OK);
        $data = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data'];
        assertSame('test.processing', $data['definitions'][0]['code']);

        $unpublished = array_values(array_filter(
            $data['definitions'],
            static fn(array $definition): bool => $definition['code'] === 'test.required',
        ))[0];
        assertSame(null, $unpublished['document']);
        foreach ([[], [
            'document_version' => $unpublished['current_document_version'],
            'document_sha256' => $unpublished['current_document_sha256'],
        ]] as $review) {
            $I->sendPOST('/api/auth/me/consents/test.required', $review);
            $I->seeResponseCodeIs(HttpCode::CONFLICT);
        }
        $I->sendGET('/api/auth/me/consents');
        $I->seeResponseCodeIs(HttpCode::OK);
        assertSame([], json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['consents']);

        $I->sendPOST('/api/auth/me/consents/unknown.type', []);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->sendPOST('/api/auth/me/consents/test.processing', ['account_id' => '00000000-0000-4000-8000-000000000000']);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendPOST('/api/auth/me/consents/test.processing', []);
        $I->seeResponseCodeIs(HttpCode::OK);
        $first = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data'];
        assertTrue($first['current']);
        $I->sendPOST('/api/auth/me/consents/test.processing', [
            'document_version' => 'outdated', 'document_sha256' => str_repeat('a', 64),
        ]);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->sendPOST('/api/auth/me/consents/test.processing', [
            'document_version' => $data['definitions'][0]['current_document_version'],
            'document_sha256' => $data['definitions'][0]['current_document_sha256'],
        ]);
        $I->seeResponseCodeIs(HttpCode::OK);
        assertSame($first['id'], json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['id']);
        $I->sendPOST('/api/auth/me/consents/test.processing', []);
        $I->seeResponseCodeIs(HttpCode::OK);
        assertSame($first['id'], json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['id']);
        $count = ApiTester::getDb()->createCommand('SELECT count(*) FROM core.privacy_consents WHERE subject_person_id = CAST(:id AS uuid)', [':id' => $personId])->queryScalar();
        assertSame(1, (int) $count);

        $I->sendDELETE('/api/auth/me/consents/test.required');
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendDELETE('/api/auth/me/consents/test.processing');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendGET('/api/auth/me/consents');
        $I->seeResponseCodeIs(HttpCode::OK);
        $state = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['consents'][0];
        assertFalse($state['current']);
    }
}
