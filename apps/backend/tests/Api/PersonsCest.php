<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use Codeception\Util\HttpCode;

final readonly class PersonsCest
{
    public function _before(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
        $I->amAuthenticatedSuperadmin();
    }

    public function _after(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
    }

    public function collectionReceiptsAreBoundToTheSubjectAndPresentedVersion(ApiTester $I): void
    {
        $path = '/api/auth/me/privacy/collection-notices';
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/core/persons', ['givenName' => 'Subject', 'familyName' => 'Test']);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $person = $this->response($I)['data']['id'];
        $db = ApiTester::getDb();
        $id = $db->createCommand(
            'SELECT id::text FROM core.privacy_collection_notices WHERE subject_person_id=:person',
            [':person' => $person],
        )->queryScalar();
        \PHPUnit\Framework\assertIsString($id);
        $I->sendGET($path);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->dontSeeResponseContains($id);
        $ack = $path . '/' . $id . '/acknowledge';
        $document = ['version' => 'test-notice-v1', 'sha256' => hash('sha256', 'Synthetic notice fixture.')];
        $I->sendPOST($ack, $document);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $account = (string) $db->createCommand(
            "INSERT INTO core.accounts (person_id, account_type, status) VALUES (:person, 'human', 'active') RETURNING id::text",
            [':person' => $person],
        )->queryScalar();
        $I->amAuthenticatedAccount($account);
        $I->sendGET($path);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['id' => $id, 'source' => 'administrator', 'text' => 'Synthetic notice fixture.']);
        $I->sendPOST($ack, ['version' => 'stale'] + $document);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
        $I->sendPOST($ack, $document);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendGET($path);
        $I->seeResponseContainsJson(['items' => []]);
    }

    public function repeatedUpdatesKeepOnePendingNoticeForTheSameDocumentAndSource(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/core/persons', ['givenName' => 'Subject', 'familyName' => 'Test']);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $person = $this->response($I)['data']['id'];
        $db = ApiTester::getDb();
        $ids = static fn(): array => $db->createCommand(
            "SELECT id::text FROM core.privacy_collection_notices WHERE subject_person_id=:person
             AND source_code='administrator_update' AND notice_issued_at IS NULL ORDER BY id",
            [':person' => $person],
        )->queryColumn();
        $change = static function (string $name) use ($I, $person): void {
            $I->sendPATCH('/api/core/persons/' . $person, ['displayName' => $name]);
            $I->seeResponseCodeIs(HttpCode::OK);
        };
        $change('First');
        $initial = $ids();
        \PHPUnit\Framework\assertCount(1, $initial);
        $change('Second');
        \PHPUnit\Framework\assertSame($initial, $ids());
        $db->createCommand(
            "UPDATE core.privacy_collection_notices SET document_version='older' WHERE id=:id",
            [':id' => $initial[0]],
        )->execute();
        $change('Third');
        \PHPUnit\Framework\assertCount(2, $ids());
        $I->amAuthenticatedSuperadmin();
        $change('Fourth');
        \PHPUnit\Framework\assertCount(3, $ids());
    }

    public function listIsPaginated(ApiTester $I): void
    {
        $I->sendGET('/api/core/persons?limit=1&offset=0');

        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseIsJson();
        $I->seeResponseContainsJson([
            'status' => 'success',
            'data' => [
                'pagination' => [
                    'limit' => 1,
                    'offset' => 0,
                ],
            ],
        ]);
    }

    public function personLifecycleAndContacts(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/core/persons', [
            'givenName' => 'Integration',
            'familyName' => 'Person',
            'middleName' => null,
            'displayName' => 'Integration Person',
            'birthDate' => '2004-11-18',
        ]);

        $I->seeResponseCodeIs(HttpCode::CREATED);
        $created = $this->response($I);
        $id = (string) $created['data']['id'];

        foreach ([
            ['givenName' => ''],
            ['familyName' => ''],
            ['givenName' => '  '],
            ['familyName' => "\t"],
            ['givenName' => "\u{00a0}"],
            ['personalNamePending' => true],
            ['publicName' => 'Other'],
        ] as $invalid) {
            $I->sendPOST('/api/core/persons', $invalid + ['givenName' => 'First', 'familyName' => 'Last']);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
            $I->sendPATCH('/api/core/persons/' . $id, $invalid);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        }

        $I->sendGET('/api/core/persons/' . $id);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson([
            'data' => [
                'id' => $id,
                'givenName' => 'Integration',
            ],
        ]);

        $I->sendPATCH('/api/core/persons/' . $id, [
            'displayName' => 'Updated Integration Person',
        ]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson([
            'data' => [
                'displayName' => 'Updated Integration Person',
            ],
        ]);

        foreach (['   ', "bad\0label", "bad\nlabel", str_repeat('a', 81)] as $label) {
            $I->sendPOST('/api/core/persons/' . $id . '/contacts', [
                'contactType' => 'email',
                'value' => 'integration@example.test',
                'label' => $label,
            ]);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
            $I->seeResponseContainsJson(['error' => ['code' => 'validation.failed']]);
        }

        $I->sendPOST('/api/core/persons/' . $id . '/contacts', [
            'contactType' => 'email',
            'value' => ' integration@example.test ',
            'label' => 'test',
            'isPrimary' => true,
        ]);
        $I->seeResponseCodeIs(HttpCode::CREATED);
        $I->seeResponseContainsJson([
            'data' => [
                'personId' => $id,
                'normalizedValue' => 'integration@example.test',
                'isPrimary' => true,
            ],
        ]);

        $I->sendGET('/api/core/persons/' . $id . '/contacts');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson([
            'data' => [[
                'personId' => $id,
                'contactType' => 'email',
            ]],
        ]);

        \PHPUnit\Framework\assertSame(3, (int) ApiTester::getDb()->createCommand(
            'SELECT count(*) FROM core.privacy_collection_notices WHERE subject_person_id = :id',
            [':id' => $id],
        )->queryScalar());
        $I->sendPOST('/api/core/persons/' . $id . '/archive');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson([
            'data' => [
                'id' => $id,
                'status' => 'archived',
            ],
        ]);

        $I->sendPATCH('/api/core/persons/' . $id, ['displayName' => 'Too late']);
        $I->seeResponseCodeIs(HttpCode::NOT_FOUND);
    }

    public function validationAndMalformedUuidAreSafe(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/core/persons', [
            'givenName' => ' ',
            'birthDate' => '2024-02-31',
        ]);

        $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        $I->seeResponseContainsJson([
            'error' => ['code' => 'validation.failed'],
        ]);

        $I->sendGET('/api/core/persons/not-a-uuid');
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);
        $I->seeResponseContainsJson([
            'error' => ['code' => 'person.invalid_id'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function response(ApiTester $I): array
    {
        /** @var array<string, mixed> */
        return json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
    }
}
