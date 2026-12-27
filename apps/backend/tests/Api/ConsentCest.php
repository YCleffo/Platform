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

    public function reviewedConsentAndScopedRepresentation(ApiTester $I): void
    {
        $db = ApiTester::getDb();
        $actor = (string) $db->createCommand("INSERT INTO core.persons (given_name, family_name) VALUES ('Actor', 'Fixture') RETURNING id::text")->queryScalar();
        $subject = (string) $db->createCommand("INSERT INTO core.persons (given_name, family_name) VALUES ('Subject', 'Fixture') RETURNING id::text")->queryScalar();
        $account = (string) $db->createCommand(
            "INSERT INTO core.accounts (person_id, account_type, status) VALUES (:id, 'human', 'active') RETURNING id::text",
            [':id' => $actor],
        )->queryScalar();
        $I->amAuthenticatedAccount($account);
        $I->sendGET('/api/auth/me/consents');
        $definition = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['definitions'][0];
        $review = ['document_version' => $definition['current_document_version'], 'document_sha256' => $definition['current_document_sha256']];
        $own = '/api/v2/auth/me/consents/test.processing';
        $I->sendPOST($own, []);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendPOST($own, [...$review, 'document_version' => 'old']);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->sendPOST($own, $review);
        $I->seeResponseCodeIs(HttpCode::OK);

        $manager = new \App\Core\Auth\Application\AuthenticatedIdentity(
            $account,
            $actor,
            '018f2892-aaaa-7aaa-8aaa-eeeeeeeeeeee',
            ['core.superadmin'],
            [],
            null,
            null,
        );
        $representations = ApiTester::getTestContainer()->get(\App\Core\Privacy\Application\LegalRepresentationService::class);
        $declare = static fn(string $person, array $scopes, string $type = 'legal_guardian'): string => $representations->declare(
            $manager,
            $subject,
            $person,
            $type,
            '2020-01-01T00:00:00Z',
            null,
            'test_proof',
            'fixture:evidence',
            null,
            $scopes,
        );
        $grant = $declare($actor, ['privacy.consent.grant']);
        $path = '/api/auth/me/privacy/representations/' . $grant . '/consents/test.processing';
        $purpose = '?purpose=child-consent';
        $children = static function () use ($I, $purpose): array {
            $I->sendGET('/api/auth/me/privacy/representations' . $purpose);
            $I->seeResponseCodeIs(HttpCode::OK);
            return json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['items'];
        };
        assertSame([], $children());
        $I->sendPOST($path . $purpose, $review);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendPOST($path, $review);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        assertTrue($representations->verify($manager, $grant));
        $listed = $children();
        assertSame([$grant], array_column($listed, 'id'));
        assertSame(['privacy.consent.grant'], $listed[0]['scopes']);
        assertSame(['id', 'subjectPersonId', 'subjectName', 'validUntil', 'scopes'], array_keys($listed[0]));
        $expected = [$grant];
        foreach (['parent', 'adoptive_parent', 'trustee'] as $type) {
            $id = $declare($actor, ['privacy.consent.grant', 'privacy.request.view'], $type);
            assertTrue($representations->verify($manager, $id));
            $expected[] = $id;
        }
        $adult = $declare($actor, ['privacy.consent.grant'], 'power_of_attorney');
        assertTrue($representations->verify($manager, $adult));
        $unrelated = $declare($actor, ['privacy.request.view'], 'parent');
        assertTrue($representations->verify($manager, $unrelated));
        $listed = $children();
        $ids = array_column($listed, 'id');
        sort($ids);
        sort($expected);
        assertSame($expected, $ids);
        foreach ($listed as $entry) {
            assertSame(['privacy.consent.grant'], $entry['scopes']);
        }
        $I->sendPOST(str_replace($grant, $adult, $path) . $purpose, $review);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendPOST($path . $purpose, [...$review, 'document_version' => 'old']);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->sendPOST($path . $purpose, $review);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendPOST($path, []);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendPOST($path, [...$review, 'subjectPersonId' => $actor]);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendPOST($path, $review);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendDELETE($path);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        assertSame(1, (int) $db->createCommand(
            'SELECT count(*) FROM core.privacy_consents WHERE subject_person_id = :subject AND legal_representation_id = :grant AND withdrawn_at IS NULL',
            [':subject' => $subject, ':grant' => $grant],
        )->queryScalar());
        $withdraw = $declare($actor, ['privacy.consent.withdraw']);
        assertTrue($representations->verify($manager, $withdraw));
        assertTrue(in_array($withdraw, array_column($children(), 'id'), true));
        $I->sendDELETE(str_replace($grant, $withdraw, $path));
        $I->seeResponseCodeIs(HttpCode::OK);
        assertTrue($representations->revoke($manager, $grant, 'test.revoked'));
        assertFalse(in_array($grant, array_column($children(), 'id'), true));
        $I->sendPOST($path . $purpose, $review);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendPOST($path, $review);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendPOST(str_replace($grant, $adult, $path), $review);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendDELETE(str_replace($grant, $withdraw, $path) . $purpose);
        $I->seeResponseCodeIs(HttpCode::OK);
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
        $I->sendPOST('/api/auth/me/consents/test.required', []);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendPOST('/api/auth/me/consents/test.required', [
            'document_version' => $unpublished['current_document_version'],
            'document_sha256' => $unpublished['current_document_sha256'],
        ]);
        $I->seeResponseCodeIs(HttpCode::CONFLICT);
        $I->sendGET('/api/auth/me/consents');
        $I->seeResponseCodeIs(HttpCode::OK);
        assertSame([], json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['consents']);

        $review = [
            'document_version' => $data['definitions'][0]['current_document_version'],
            'document_sha256' => $data['definitions'][0]['current_document_sha256'],
        ];
        $I->sendPOST('/api/auth/me/consents/unknown.type', $review);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->sendPOST('/api/auth/me/consents/test.processing', ['account_id' => '00000000-0000-4000-8000-000000000000']);
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        foreach ([[], ['document_version' => $review['document_version']], ['document_sha256' => $review['document_sha256']]] as $invalid) {
            $I->sendPOST('/api/auth/me/consents/test.processing', $invalid);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        }
        assertSame(0, (int) $db->createCommand('SELECT count(*) FROM core.privacy_consents WHERE subject_person_id = :id', [':id' => $personId])->queryScalar());
        $I->sendPOST('/api/auth/me/consents/test.processing', $review);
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
        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->sendPOST('/api/auth/me/consents/test.processing', $review);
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
