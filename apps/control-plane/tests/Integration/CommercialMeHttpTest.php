<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Account\Application\CreateCommercialAccount;
use ControlPlane\Identity\Application\AuthService;
use ControlPlane\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class CommercialMeHttpTest extends TestCase
{
    public function testNewEndpointsRequireAuthentication(): void
    {
        $this->assertIsolatedEnvironment();
        $kernel = new Kernel('test', false);
        $kernel->boot();
        try {
            $me = $kernel->handle(Request::create('/api/control/me', 'GET'));
            self::assertSame(Response::HTTP_UNAUTHORIZED, $me->getStatusCode());
            self::assertSame('authentication_required', $this->errorCode($me));

            $accounts = $kernel->handle(Request::create('/api/control/accounts', 'GET'));
            self::assertSame(Response::HTTP_UNAUTHORIZED, $accounts->getStatusCode());
            self::assertSame('authentication_required', $this->errorCode($accounts));

            $preferences = $kernel->handle(Request::create('/api/control/me/interface-preferences', 'GET'));
            self::assertSame(Response::HTTP_UNAUTHORIZED, $preferences->getStatusCode());

            $workspace = $kernel->handle(Request::create('/api/control/me/workspace-login/native', 'POST'));
            self::assertSame(Response::HTTP_UNAUTHORIZED, $workspace->getStatusCode());

            $payment = $kernel->handle(Request::create('/api/control/me/payments/' . Uuid::v7()->toRfc4122() . '/return', 'GET'));
            self::assertSame(Response::HTTP_UNAUTHORIZED, $payment->getStatusCode());

            $resume = $kernel->handle(Request::create(sprintf('/api/control/accounts/%s/payments/%s/attempts/%s/resume', Uuid::v7(), Uuid::v7(), Uuid::v7()), 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}'));
            self::assertSame(Response::HTTP_UNAUTHORIZED, $resume->getStatusCode());
        } finally {
            $kernel->shutdown();
        }
    }

    public function testMeAndAccountListingReflectOnlyTheAuthenticatedUser(): void
    {
        $this->assertIsolatedEnvironment();
        $kernel = new Kernel('test', false);
        $kernel->boot();
        try {
            $container = $kernel->getContainer();
            $auth = $container->get(AuthService::class);
            $accounts = $container->get(CreateCommercialAccount::class);
            if (!$auth instanceof AuthService || !$accounts instanceof CreateCommercialAccount) {
                self::fail('Commercial application services must be available in the container.');
            }
            $correlation = Uuid::v7()->toRfc4122();
            $email = 'me-' . bin2hex(random_bytes(8)) . '@example.test';
            $registered = $auth->register($email, 'correct horse battery staple', '192.0.2.9', $correlation);
            $auth->verifyEmail($registered['verification_token'], 'correct horse battery staple', $correlation);
            $login = $kernel->handle(Request::create(
                '/api/control/auth/login', 'POST', [], [], [],
                ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '192.0.2.9'],
                json_encode(['email' => $email, 'password' => 'correct horse battery staple'], JSON_THROW_ON_ERROR),
            ));
            self::assertSame(Response::HTTP_OK, $login->getStatusCode());
            $session = json_decode((string) $login->getContent(), true, 8, JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('access_token', $session);

            $ownAccount = $accounts->create($registered['user_id'], 'academy-' . bin2hex(random_bytes(4)), 'Academy Me', null, 'http-me-' . bin2hex(random_bytes(4)), $correlation);

            $me = $kernel->handle(Request::create('/api/control/me', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $session['access_token']]));
            self::assertSame(Response::HTTP_OK, $me->getStatusCode());
            $meBody = json_decode((string) $me->getContent(), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame($registered['user_id'], $meBody['id']);
            self::assertSame($email, $meBody['email']);
            self::assertFalse($meBody['operator_access']);
            self::assertArrayNotHasKey('password_hash', $meBody);
            self::assertArrayNotHasKey('email_normalized', $meBody);

            $resume = $kernel->handle(Request::create(
                sprintf('/api/control/accounts/%s/payments/%s/attempts/%s/resume', $ownAccount, Uuid::v7(), Uuid::v7()),
                'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $session['access_token'], 'CONTENT_TYPE' => 'application/json'], '{}',
            ));
            self::assertSame(Response::HTTP_FORBIDDEN, $resume->getStatusCode());
            self::assertSame('mfa_enrollment_required', $this->errorCode($resume));

            $requestId = Uuid::v4()->toRfc4122();
            $issue = static fn (array $headers, array $cookies = []): Response => $kernel->handle(Request::create(
                '/api/control/me/workspace-login/native', 'POST', [], $cookies, [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $session['access_token'], 'CONTENT_TYPE' => 'application/json'] + $headers,
                json_encode(['request_id' => $requestId], JSON_THROW_ON_ERROR),
            ));
            // Authenticated access denials use the same response as a missing resource.
            foreach ([
                $issue(['HTTP_X_PLATFORM_BROWSER_TAB' => $requestId]),
                $issue(['HTTP_X_PLATFORM_COMMERCIAL_SESSION' => '1']),
                $issue([], ['browser' => 'unrelated']),
            ] as $denied) {
                self::assertSame(Response::HTTP_NOT_FOUND, $denied->getStatusCode());
                self::assertSame('resource_not_found', $this->errorCode($denied));
                self::assertSame([], $denied->headers->getCookies());
            }
            $proof = $issue([]);
            self::assertSame(200, $proof->getStatusCode());
            self::assertTrue($proof->headers->hasCacheControlDirective('no-store'));
            self::assertSame([], $proof->headers->getCookies());
            $body = json_decode((string) $proof->getContent(), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame(['code', 'user_id', 'expires_in'], array_keys($body));
            self::assertSame($registered['user_id'], $body['user_id']);
            self::assertSame(60, $body['expires_in']);
            self::assertSame(43, strlen($body['code']));

            $list = $kernel->handle(Request::create('/api/control/accounts', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $session['access_token']]));
            self::assertSame(Response::HTTP_OK, $list->getStatusCode());
            $listBody = json_decode((string) $list->getContent(), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame([$ownAccount], array_column($listBody['items'], 'id'));
            self::assertSame(1, $listBody['total']);

            $path = '/api/control/me/interface-preferences';
            $headers = ['HTTP_AUTHORIZATION' => 'Bearer ' . $session['access_token'], 'CONTENT_TYPE' => 'application/json'];
            $unknown = $kernel->handle(Request::create(
                '/api/control/me/payments/' . Uuid::v7()->toRfc4122() . '/return?status=succeeded', 'GET', [], [], [], $headers,
            ));
            self::assertSame(Response::HTTP_NOT_FOUND, $unknown->getStatusCode());
            self::assertSame('resource_not_found', $this->errorCode($unknown));
            $key = 'shell.operator.sidebar.collapsed';
            $put = fn (string $body): Response => $kernel->handle(Request::create($path, 'PUT', [], [], [], $headers, $body));
            self::assertSame(422, $put('{"key":"missing.value"}')->getStatusCode());
            self::assertSame(200, $put(json_encode(['key' => $key, 'value' => true], JSON_THROW_ON_ERROR))->getStatusCode());
            $read = $kernel->handle(Request::create($path, 'GET', [], [], [], $headers));
            self::assertSame(200, $read->getStatusCode());
            self::assertTrue(json_decode((string) $read->getContent(), true, 8, JSON_THROW_ON_ERROR)['preferences'][$key]);
            self::assertTrue($read->headers->hasCacheControlDirective('no-store'));

            $logout = static fn (): Response => $kernel->handle(Request::create(
                '/api/control/auth/logout', 'POST', [], [], [], $headers,
            ));
            $closed = $logout();
            self::assertSame(Response::HTTP_NO_CONTENT, $closed->getStatusCode());
            self::assertSame([], $closed->headers->getCookies());
            self::assertSame(Response::HTTP_UNAUTHORIZED, $logout()->getStatusCode());
            self::assertSame(Response::HTTP_UNAUTHORIZED, $issue([])->getStatusCode());
        } finally {
            $kernel->shutdown();
        }
    }

    public function testBearerLogoutRejectsMissingCredentialsWhileBrowserLogoutStillClearsCookies(): void
    {
        $this->assertIsolatedEnvironment();
        $kernel = new Kernel('test', false);
        $kernel->boot();
        try {
            $browser = ['HTTP_X_PLATFORM_COMMERCIAL_SESSION' => '1', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
            foreach ([[], $browser, ['HTTP_AUTHORIZATION' => 'Bearer '], ['HTTP_AUTHORIZATION' => 'Bearer invalid']] as $headers) {
                $denied = $kernel->handle(Request::create('/api/control/auth/logout', 'POST', [], [], [], $headers));
                self::assertSame(Response::HTTP_UNAUTHORIZED, $denied->getStatusCode());
                self::assertSame([], $denied->headers->getCookies());
            }
            $cleared = $kernel->handle(Request::create('/api/control/auth/browser/logout', 'POST', [], [], [], $browser));
            self::assertSame(Response::HTTP_NO_CONTENT, $cleared->getStatusCode());
            self::assertNotEmpty($cleared->headers->getCookies());
            foreach ($cleared->headers->getCookies() as $cookie) {
                self::assertTrue($cookie->isCleared());
            }
        } finally {
            $kernel->shutdown();
        }
    }

    private function errorCode(Response $response): string
    {
        $content = $response->getContent();

        return json_decode((string) $content, true, 8, JSON_THROW_ON_ERROR)['error']['code'];
    }

    private function assertIsolatedEnvironment(): void
    {
        $url = getenv('CONTROL_DATABASE_URL');
        $parts = is_string($url) ? parse_url($url) : false;
        if (getenv('APP_ENV') !== 'test' || getenv('CONTROL_TEST_ISOLATED') !== '1'
            || !is_array($parts) || ($parts['host'] ?? '') !== 'control-postgres-test'
            || ($parts['path'] ?? '') !== '/platform_commercial_test') {
            throw new \RuntimeException('Commercial HTTP tests require the isolated Commercial test database.');
        }
    }
}
