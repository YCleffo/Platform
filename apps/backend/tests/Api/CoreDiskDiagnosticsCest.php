<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Api\CoreDiskDiagnosticsAction;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Tests\Support\ApiTester;
use Codeception\Util\HttpCode;
use HttpSoft\Message\ServerRequest;
use Yiisoft\Aliases\Aliases;
use Yiisoft\DataResponse\DataStream\DataStream;

use function PHPUnit\Framework\assertArrayNotHasKey;
use function PHPUnit\Framework\assertGreaterThan;
use function PHPUnit\Framework\assertGreaterThanOrEqual;
use function PHPUnit\Framework\assertInstanceOf;
use function PHPUnit\Framework\assertIsInt;
use function PHPUnit\Framework\assertLessThanOrEqual;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertStringNotContainsString;

final class CoreDiskDiagnosticsCest
{
    private const string PATH = '/api/core/diagnostics/disk';

    /** @var list<string> */
    private array $accounts = [];

    public function _after(ApiTester $I): void
    {
        $db = $I::getDb();
        foreach ($this->accounts as $accountId) {
            $person = $db->createCommand(
                'DELETE FROM core.accounts WHERE id = CAST(:id AS uuid) RETURNING person_id::text',
                [':id' => $accountId],
            )->queryScalar();
            if (is_string($person)) {
                $db->createCommand('DELETE FROM core.persons WHERE id = CAST(:id AS uuid)', [':id' => $person])->execute();
            }
        }
        $this->accounts = [];
    }

    public function servesOnlySuperadminsAndDoesNotExposeCapacityInPublicHealth(ApiTester $I): void
    {
        $I->sendGET(self::PATH);
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
        $I->seeHttpHeader('Cache-Control', 'no-store');
        $I->dontSeeResponseContains('freeBytes');

        $this->accounts[] = $I->amAuthenticatedRole('core.admin')['accountId'];
        $I->sendGET(self::PATH);
        $I->seeResponseCodeIs(HttpCode::FORBIDDEN);
        $I->seeHttpHeader('Cache-Control', 'no-store');
        $I->dontSeeResponseContains('totalBytes');

        $admin = $I->amAuthenticatedSuperadmin()['accountId'];
        $this->accounts[] = $admin;
        $I->sendGET(self::PATH);
        $I->seeResponseCodeIs(HttpCode::OK);
        $I->seeHttpHeader('Cache-Control', 'no-store');
        $payload = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        assertSame('success', $payload['status']);
        $capacity = $payload['data'];
        assertSame(['freeBytes', 'totalBytes'], array_keys($capacity));
        assertIsInt($capacity['freeBytes']);
        assertIsInt($capacity['totalBytes']);
        assertGreaterThanOrEqual(0, $capacity['freeBytes']);
        assertGreaterThan(0, $capacity['totalBytes']);
        assertLessThanOrEqual($capacity['totalBytes'], $capacity['freeBytes']);

        $I->invalidateAuthentication($admin, 'revoked');
        $I->sendGET(self::PATH);
        $I->seeResponseCodeIs(HttpCode::UNAUTHORIZED);
        $I->seeHttpHeader('Cache-Control', 'no-store');
        $I->dontSeeResponseContains('freeBytes');

        $I->resetClientState();
        foreach (['/health', '/health/live', '/health/ready', '/health/storage'] as $path) {
            $I->sendGET($path);
            $I->seeResponseIsJson();
            $I->dontSeeResponseContains('freeBytes');
            $I->dontSeeResponseContains('totalBytes');
        }
    }

    public function unavailableFilesystemDoesNotExposeItsPath(): void
    {
        $path = __DIR__ . '/missing-disk-fixture';
        $identity = new AuthenticatedIdentity('test', null, 'test', ['core.superadmin'], [], 'en', null);
        $request = (new ServerRequest())->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $identity);
        $responses = ApiTester::getTestContainer()->get(ResponseFactory::class);
        $response = (new CoreDiskDiagnosticsAction())($request, $responses, new Aliases(['@runtime' => $path]));

        assertSame(HttpCode::SERVICE_UNAVAILABLE, $response->getStatusCode());
        $body = $response->getBody();
        assertInstanceOf(DataStream::class, $body);
        $data = $body->getData();
        assertStringNotContainsString($path, json_encode($data, JSON_THROW_ON_ERROR));
        assertArrayNotHasKey('data', $data);
    }
}
