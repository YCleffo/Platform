<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use Codeception\Util\HttpCode;

use function PHPUnit\Framework\assertArrayNotHasKey;
use function PHPUnit\Framework\assertNotSame;
use function PHPUnit\Framework\assertSame;

final readonly class OwnPersonProfileCest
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

    public function personalDetailsAreScopedToTheSessionAndJobTitleIsProtected(ApiTester $I): void
    {
        $I->sendGET('/api/auth/me/profile');
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);

        $I->amAuthenticatedRole('core.admin');
        $I->sendGET('/api/auth/me/profile');
        $I->seeResponseCodeIs(HttpCode::OK);
        $profile = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $personId = $profile['data']['person']['id'];
        $avatar = $this->avatar();
        $I->sendPATCH('/api/auth/me/profile', [
            'givenName' => 'Updated',
            'birthDate' => '1985-03-14',
            'avatarBase64' => $avatar,
        ]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson([
            'data' => [
                'person' => ['id' => $personId, 'givenName' => 'Updated', 'birthDate' => '1985-03-14'],
                'avatarBase64' => $avatar,
            ],
        ]);
        $I->sendGET('/api/auth/me/profile');
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['avatarBase64' => $avatar]]);
        $I->sendPATCH('/api/auth/me/profile', ['avatarBase64' => null]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['avatarBase64' => null]]);
        foreach ([
            ['id' => $personId, 'givenName' => 'Other'],
            ['jobTitle' => 'Owner'],
            ['avatarBase64' => base64_encode('not a JPEG')],
        ] as $invalid) {
            $I->sendPATCH('/api/auth/me/profile', $invalid);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        }

        $I->sendPATCH('/api/core/persons/' . $personId, ['jobTitle' => 'Owner']);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);

        $I->amAuthenticatedSuperadmin();
        $I->sendPATCH('/api/core/persons/' . $personId, ['jobTitle' => 'Department lead']);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['jobTitle' => 'Department lead']]);
    }

    public function personalRegistrationCanSetAnAvatarAndFillNamesIndependently(ApiTester $I): void
    {
        $actor = $I->amAuthenticatedRole('core.member');
        $db = ApiTester::getDb();
        $person = (string) $db->createCommand(<<<'SQL'
            UPDATE core.persons SET given_name = '', family_name = '', personal_name_pending = true
            WHERE id = (SELECT person_id FROM core.accounts WHERE id = CAST(:account AS uuid))
            RETURNING id::text
            SQL, [':account' => $actor['accountId']])->queryScalar();
        assertNotSame('', $person);
        $url = '/api/auth/me/profile';
        $I->sendGET($url);
        $I->seeResponseCodeIs(HttpCode::OK);
        $profile = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR)['data']['person'];
        assertSame('', $profile['givenName']);
        assertSame('', $profile['familyName']);
        assertArrayNotHasKey('personalNamePending', $profile);
        assertArrayNotHasKey('publicName', $profile);
        foreach ([
            ['givenName' => ''], ['familyName' => null], ['personalNamePending' => false],
            ['displayName' => "\u{00a0}"], ['displayName' => "\u{200b}"],
        ] as $invalid) {
            $I->sendPATCH($url, $invalid);
            $I->seeResponseCodeIs(HttpCode::UNPROCESSABLE_ENTITY);
        }
        $avatar = $this->avatar();
        $I->sendPATCH($url, ['avatarBase64' => $avatar, 'displayName' => 'Profile']);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => [
            'person' => ['givenName' => '', 'familyName' => '', 'displayName' => 'Profile'],
            'avatarBase64' => $avatar,
        ]]);
        $I->sendPATCH($url, ['givenName' => 'First', 'displayName' => null]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => ['person' => ['givenName' => 'First', 'familyName' => '']]]);
        assertSame('First', $db->createCommand(
            'SELECT public_name FROM core.persons WHERE id = CAST(:id AS uuid) AND personal_name_pending',
            [':id' => $person],
        )->queryScalar());
        $I->sendPATCH($url, ['familyName' => 'Last']);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeResponseContainsJson(['data' => [
            'person' => ['givenName' => 'First', 'familyName' => 'Last'],
            'avatarBase64' => $avatar,
        ]]);
        assertSame('First Last', $db->createCommand(
            'SELECT public_name FROM core.persons WHERE id = CAST(:id AS uuid) AND NOT personal_name_pending',
            [':id' => $person],
        )->queryScalar());
    }

    private function avatar(): string
    {
        // A synthetic 2 by 2 pixel JPEG.
        return '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQ'
            . 'ERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkUDQsNFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQU'
            . 'FBQUFBQUFBQUFBQUFBT/wAARCAACAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAA'
            . 'AgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6'
            . 'Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXG'
            . 'x8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREA'
            . 'AgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5'
            . 'OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPE'
            . 'xcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD8qqKKKAP/2Q==';
    }
}
