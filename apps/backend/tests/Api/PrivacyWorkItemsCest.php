<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;

use function PHPUnit\Framework\assertSame;

final class PrivacyWorkItemsCest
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

    public function directoriesRequireTheirOwnPermissionAndReturnMinimalMetadata(ApiTester $I): void
    {
        foreach (['representation', 'erasure', 'incident', 'distribution'] as $kind) {
            $I->sendGET('/api/core/privacy/work-items/' . $kind);
            $I->seeResponseCodeIs(401);
        }
        $db = ApiTester::getDb();
        $person = (string) $db->createCommand("INSERT INTO core.persons (given_name,family_name) VALUES ('Directory','Subject') RETURNING id::text")->queryScalar();
        $account = (string) $db->createCommand("INSERT INTO core.accounts (person_id,account_type,status) VALUES (CAST(:id AS uuid),'human','active') RETURNING id::text", [':id' => $person])->queryScalar();
        $I->amAuthenticatedAccount($account);
        foreach (['representation', 'erasure', 'incident'] as $kind) {
            $I->sendGET('/api/core/privacy/work-items/' . $kind);
            $I->seeResponseCodeIs(403);
        }
        $I->sendGET('/api/core/privacy/work-items/distribution');
        $I->seeResponseCodeIs(200);
        assertSame([], json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['items']);
        $I->amAuthenticatedSuperadmin();
        foreach (['representation', 'erasure', 'incident', 'distribution'] as $kind) {
            $I->sendGET('/api/core/privacy/work-items/' . $kind . '?limit=10&offset=0');
            $I->seeResponseCodeIs(200);
            $data = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data'];
            foreach ($data['items'] as $row) {
                assertSame(['id', 'name', 'status'], array_keys($row));
            }
        }
    }

    public function erasurePreflightRequiresCurrentOperatorPermissionAndCannotSelectAnotherSubject(ApiTester $I): void
    {
        $db = ApiTester::getDb();
        $id = (string) $db->createCommand(<<<'SQL'
            WITH person AS (
                INSERT INTO core.persons (given_name, family_name) VALUES ('Synthetic', 'Subject') RETURNING id
            ), actor AS (
                INSERT INTO core.accounts (person_id, account_type) SELECT id, 'human' FROM person RETURNING id, person_id
            )
            INSERT INTO core.privacy_erasure_cases
                (subject_person_id, reason_code, status, created_at, updated_at, created_by_account_id)
            SELECT person_id, 'test.private', 'planned', now(), now(), id FROM actor RETURNING id::text
            SQL)->queryScalar();
        $snapshot = static fn() => $db->createCommand(
            'SELECT to_jsonb(c)::text FROM core.privacy_erasure_cases c WHERE id = :id',
            [':id' => $id],
        )->queryScalar();
        $before = $snapshot();
        $path = "/api/core/privacy/erasure-cases/{$id}/preflight";
        $I->sendGET($path);
        $I->seeResponseCodeIs(401);
        $I->amAuthenticatedWithPermissions(['core.privacy.read', 'core.privacy.manage']);
        $I->sendGET($path);
        $I->seeResponseCodeIs(403);
        $operator = $I->amAuthenticatedWithPermissions(['core.privacy.erasure.manage']);
        $I->sendGET($path . '?subjectPersonId=' . $id);
        $I->seeResponseCodeIs(422);
        $I->sendGET($path . '?organizationId=' . $id);
        $I->seeResponseCodeIs(422);
        foreach (['bad-id', $operator['accountId']] as $missing) {
            $I->sendGET("/api/core/privacy/erasure-cases/{$missing}/preflight");
            $I->seeResponseCodeIs(404);
        }
        $I->sendGET($path);
        $I->seeResponseCodeIs(200);
        assertSame(['blockers' => []], json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']);
        assertSame($before, $snapshot());
        $db->createCommand('DELETE FROM core.account_roles WHERE account_id = :id', [':id' => $operator['accountId']])->execute();
        $I->sendGET($path);
        $I->seeResponseCodeIs(403);
    }
}
