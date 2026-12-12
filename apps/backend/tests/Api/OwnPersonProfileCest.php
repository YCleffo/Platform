<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use Codeception\Util\HttpCode;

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
        // A synthetic 2 by 2 pixel JPEG.
        $avatar = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQ'
            . 'ERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkUDQsNFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQU'
            . 'FBQUFBQUFBQUFBQUFBT/wAARCAACAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAA'
            . 'AgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6'
            . 'Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXG'
            . 'x8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREA'
            . 'AgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5'
            . 'OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPE'
            . 'xcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD8qqKKKAP/2Q==';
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
}
