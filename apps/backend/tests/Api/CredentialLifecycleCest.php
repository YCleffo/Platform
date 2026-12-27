<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Tests\Support\ApiTester;
use Codeception\Util\HttpCode;

use function PHPUnit\Framework\assertSame;

final readonly class CredentialLifecycleCest
{
    public function _before(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
    }

    public function _after(ApiTester $I): void
    {
        $I->cleanupCoreTestFixtures();
    }

    public function administratorInvitationCreatesOnePendingNoticeBeforeActivation(ApiTester $I): void
    {
        $account = $I->haveInvitableHumanAccount();
        $actor = $I->amAuthenticatedSuperadmin();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $path = '/api/core/accounts/' . $account['accountId'] . '/invite';
        foreach ([1, 2] as $attempt) {
            $I->sendPOST($path, ['email' => $account['email']]);
            $I->seeResponseCodeIs(HttpCode::ACCEPTED);
            assertSame(1, (int) ApiTester::getDb()->createCommand(<<<'SQL'
                SELECT count(*) FROM core.privacy_collection_notices n
                JOIN core.accounts a ON a.person_id = n.subject_person_id
                WHERE a.id = CAST(:account AS uuid) AND a.status = 'pending_verification'
                  AND n.source_code = 'administrator_invitation' AND n.created_by_account_id = CAST(:operator AS uuid)
                  AND n.document_version = 'test-notice-v1' AND n.notice_required AND n.notice_issued_at IS NULL
                SQL, [':account' => $account['accountId'], ':operator' => $actor['accountId']])->queryScalar());
        }
    }

    public function invitationActivatesHumanAccount(ApiTester $I): void
    {
        $account = $I->haveInvitableHumanAccount();
        $I->amAuthenticatedSuperadmin();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/core/accounts/' . $account['accountId'] . '/invite', [
            'email' => $account['email'],
        ]);
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        $token = $I->grabAuthActionToken($account['email']);
        $this->assertNeutralMail($account['email'], 'auth.email.verification');

        $I->deleteHeader('Authorization');
        $I->sendPOST('/api/auth/activate', [
            'token' => $token,
            'password' => 'Activated Password 123',
        ]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->sendPOST('/api/auth/activate', [
            'token' => $token,
            'password' => 'Activated Password 123',
        ]);
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);

        $I->sendPOST('/api/auth/login', [
            'identifierType' => 'email',
            'identifier' => $account['email'],
            'password' => 'Activated Password 123',
        ]);
        $I->seeResponseCodeIs(HttpCode::OK);
    }

    public function administratorInvitationUsesInvitedAccountLocale(ApiTester $I): void
    {
        $account = $I->haveInvitableHumanAccount('en-US');
        $I->amAuthenticatedSuperadmin('ru-RU');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('X-Client-Locale', 'ru-RU');
        $I->sendPOST('/api/core/accounts/' . $account['accountId'] . '/invite', [
            'email' => $account['email'],
        ]);
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        assertSame('en-US', $I->grabLatestAuthEmailLocale($account['email']));
    }

    public function passwordResetIsNonEnumeratingAndRevokesSessions(ApiTester $I): void
    {
        $account = $I->havePasswordAccount();
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPOST('/api/auth/login', [
            'identifierType' => 'email',
            'identifier' => $account['email'],
            'password' => $account['password'],
        ]);
        $access = (string) $this->response($I)['data']['accessToken'];

        $I->sendPOST('/api/auth/password-reset/request', ['email' => $account['email']]);
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        $knownResponse = $I->grabResponse();
        $token = $I->grabAuthActionToken($account['email']);
        $this->assertNeutralMail($account['email'], 'auth.password.reset');

        $I->sendPOST('/api/auth/password-reset/request', ['email' => 'unknown-' . $account['email']]);
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        assertSame($knownResponse, $I->grabResponse());

        $I->sendPOST('/api/auth/password-reset/confirm', [
            'token' => $token,
            'password' => 'Replacement Password 123',
        ]);
        $I->seeResponseCodeIs(HttpCode::OK);
        $this->assertNeutralMail($account['email'], 'auth.password.changed');
        $I->sendPOST('/api/auth/password-reset/confirm', [
            'token' => $token,
            'password' => 'Replacement Password 123',
        ]);
        $I->seeResponseCodeIs(HttpCode::BAD_REQUEST);

        $I->haveHttpHeader('Authorization', 'Bearer ' . $access);
        $I->sendGET('/api/auth/me');
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
        $I->deleteHeader('Authorization');
        $I->sendPOST('/api/auth/login', [
            'identifierType' => 'email',
            'identifier' => $account['email'],
            'password' => 'Replacement Password 123',
        ]);
        $I->seeResponseCodeIs(HttpCode::OK);
    }

    public function passwordResetEmailUsesCurrentUiLocaleInsteadOfSavedPreference(ApiTester $I): void
    {
        $russianAccount = $I->havePasswordAccount(locale: 'ru-RU');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->haveHttpHeader('X-Client-Locale', 'en-US');
        $I->sendPOST('/api/auth/password-reset/request', ['email' => $russianAccount['email']]);
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        assertSame('en-US', $I->grabLatestAuthEmailLocale($russianAccount['email']));

        $englishAccount = $I->havePasswordAccount(locale: 'en-US');
        $I->haveHttpHeader('X-Client-Locale', 'ru-RU');
        $I->sendPOST('/api/auth/password-reset/request', ['email' => $englishAccount['email']]);
        $I->seeResponseCodeIs(HttpCode::ACCEPTED);
        assertSame('ru-RU', $I->grabLatestAuthEmailLocale($englishAccount['email']));
    }

    private function assertNeutralMail(string $address, string $template): void
    {
        assertSame(1, (int) ApiTester::getDb()->createCommand(<<<'SQL'
            SELECT count(*) FROM core.outbox_events
            WHERE producer_module = 'core.auth' AND payload->>'templateCode' = :template
              AND payload #>> '{recipient,address}' = :address
              AND payload #> '{recipient,name}' = 'null'::jsonb
              AND payload #>> '{variables,displayName}' = ''
            SQL, [':address' => $address, ':template' => $template])->queryScalar());
    }

    /** @return array<string, mixed> */
    private function response(ApiTester $I): array
    {
        /** @var array<string, mixed> */
        return json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
    }
}
