<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class HttpErrorResponsesTest extends TestCase
{
    public function testLanguageChangesOnlyThePublicMessageAcrossErrorHandlers(): void
    {
        $kernel = new Kernel('test', false);
        try {
            foreach ([
                ['GET', '/api/control/unknown', '', 404, 'resource_not_found'],
                ['DELETE', '/api/control/catalog/plans', '', 405, 'method_not_allowed'],
                ['GET', '/api/control/accounts', '', 401, 'authentication_required'],
                ['POST', '/api/m2m/deployment/status', '{}', 401, 'authentication_required'],
                ['GET', '/api/m2m/entitlements/latest', '', 401, 'authentication_required'],
                ['GET', '/api/m2m/billing/events', '', 401, 'authentication_required'],
                ['GET', '/api/m2m/billing/recipient', '', 401, 'authentication_required'],
                ['POST', '/api/m2m/billing/recipient/status', '{}', 401, 'authentication_required'],
                ['POST', '/api/m2m/billing/recipient/confirm', '{}', 401, 'authentication_required'],
                ['POST', '/api/m2m/billing/recipient/revoke', '{}', 401, 'authentication_required'],
                ['POST', '/api/m2m/usage', '{}', 401, 'authentication_required'],
                ['POST', '/api/control/auth/register', '{', 400, 'invalid_json'],
                ['POST', '/api/control/auth/verify', '{}', 422, 'validation_failed'],
                ['POST', '/api/control/auth/register', str_repeat('x', 65537), 413, 'request_too_large'],
            ] as [$method, $path, $content, $status, $code]) {
                foreach (['en' => 'ru;q=0, fr', 'ru' => 'en-US;q=0.1, ru-RU;q=0.9'] as $locale => $header) {
                    $request = Request::create($path, $method, server: ['HTTP_ACCEPT_LANGUAGE' => $header], content: $content);
                    $response = $kernel->handle($request);
                    self::assertSame($status, $response->getStatusCode(), $path);
                    self::assertSame($locale, $response->headers->get('Content-Language'));
                    self::assertContains('Accept-Language', $response->getVary());
                    self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
                    $body = json_decode((string) $response->getContent(), true, 8, JSON_THROW_ON_ERROR);
                    self::assertSame($code, $body['error']['code']);
                    self::assertMatchesRegularExpression($locale === 'ru' ? '/[А-Яа-я]/u' : '/^[A-Za-z]/', $body['error']['message']);
                }
            }
        } finally {
            $kernel->shutdown();
        }
    }

    #[DataProvider('routingErrors')]
    public function testRoutingErrorsKeepTheirHttpStatus(string $method, string $path, int $status, string $code): void
    {
        $kernel = new Kernel('test', false);
        $request = Request::create($path, $method);
        try {
            $response = $kernel->handle($request);
            self::assertSame($status, $response->getStatusCode());
            self::assertSame('application/json', $response->headers->get('Content-Type'));
            $body = json_decode((string) $response->getContent(), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame($code, $body['error']['code']);
            self::assertStringNotContainsString('No route found', (string) $response->getContent());
            if ($status === 405) {
                self::assertSame('GET', $response->headers->get('Allow'));
            }
            if (str_starts_with($path, '/api/control/')) {
                self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            }
        } finally {
            $kernel->shutdown();
        }
    }

    /** @return iterable<string, array{string, string, int, string}> */
    public static function routingErrors(): iterable
    {
        yield 'unknown API route' => ['GET', '/api/unknown', 404, 'resource_not_found'];
        yield 'unknown protected route' => ['GET', '/api/control/accounts/missing/unknown', 404, 'resource_not_found'];
        yield 'unsupported catalog method' => ['DELETE', '/api/control/catalog/plans', 405, 'method_not_allowed'];
    }
}
