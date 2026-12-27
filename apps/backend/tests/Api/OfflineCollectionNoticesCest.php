<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use Codeception\Util\HttpCode;

use function PHPUnit\Framework\assertSame;

final readonly class OfflineCollectionNoticesCest
{
    public function _before(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
    }

    public function _after(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
    }

    public function offlineDeliveryRequiresAuthorityExactSubjectReviewedTextAndProof(ApiTester $I): void
    {
        $db = ApiTester::getDb();
        $actor = $I->amAuthenticatedSuperadmin();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $create = static function (string $name) use ($I): string {
            $I->sendPOST('/api/core/persons', ['givenName' => $name, 'familyName' => 'Fixture']);
            $I->seeResponseCodeIs(HttpCode::CREATED);
            return json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['id'];
        };
        $person = $create('Offline');
        $other = $create('Other');
        $path = '/api/core/persons/' . $person . '/collection-notices';
        $I->sendGET($path);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeHttpHeader('Cache-Control', 'no-store');
        $notice = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['items'][0];
        assertSame('Synthetic notice fixture.', $notice['text']);
        $issue = $path . '/' . $notice['id'] . '/issue';
        $proof = ['evidenceReference' => 'paper://offline-test-1', 'sha256' => $notice['sha256'], 'version' => $notice['version']];
        $I->sendPOST(str_replace($person, $other, $issue), $proof);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        foreach ([['sha256' => str_repeat('f', 64)], ['version' => 'obsolete']] as $mismatch) {
            $I->sendPOST($issue, $mismatch + $proof);
            $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        }
        foreach ([['evidenceReference' => 'paper://' . str_repeat('x', 447)], ['evidenceReference' => ' '], ['evidenceReference' => 'paper://invalid' . "\n"], ['operator' => $actor['accountId']]] as $invalid) {
            $I->sendPOST($issue, $invalid + $proof);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        }
        $account = (string) $db->createCommand(
            "INSERT INTO core.accounts (person_id, account_type, status) VALUES (:person, 'human', 'active') RETURNING id::text",
            [':person' => $other],
        )->queryScalar();
        $I->amAuthenticatedAccount($account);
        $I->sendGET($path);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->sendPOST($issue, $proof);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        foreach (['core.persons.read', 'core.privacy.requests.manage'] as $onePermission) {
            $I->amAuthenticatedWithPermissions([$onePermission]);
            $I->sendGET($path);
            $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
            $I->sendPOST($issue, $proof);
            $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        }
        $I->haveHttpHeader('Authorization', 'Bearer ' . $actor['token']);
        $I->sendGET(str_replace($person, $other, $path));
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['items' => []]);
        $I->sendGET($path);
        $I->seeResponseContainsJson(['id' => $notice['id']]);
        foreach ([1, 2] as $attempt) {
            $I->sendPOST($issue, $proof);
            $I->seeResponseCodeIs(HttpCode::OK);
            $I->seeResponseContainsJson(['issued' => true]);
        }
        $I->sendPOST($issue, ['evidenceReference' => 'paper://different'] + $proof);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->sendGET($path);
        $I->seeResponseContainsJson(['items' => []]);
        assertSame(1, (int) $db->createCommand(<<<'SQL'
            SELECT count(*) FROM core.audit_events
            WHERE action='privacy.collection_notice.issued' AND actor_account_id=:actor AND resource_id=:notice
              AND to_jsonb(audit_events)::text NOT LIKE '%paper://offline-%'
            SQL, [':actor' => $actor['accountId'], ':notice' => $notice['id']])->queryScalar());
        assertSame('operator:' . $actor['accountId'] . ':paper://offline-test-1', $db->createCommand(
            'SELECT notice_evidence_reference FROM core.privacy_collection_notices WHERE id=:id',
            [':id' => $notice['id']],
        )->queryScalar());
    }
}
