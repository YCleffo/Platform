<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Shared;

use App\Core\Auth\Api\BrowserRefreshCookie;
use HttpSoft\Message\Response;
use HttpSoft\Message\ServerRequest;
use PHPUnit\Framework\TestCase;

final class BrowserRefreshCookieTest extends TestCase
{
    public function testRequiresTheSameOriginAndMatchingTabForTheCookie(): void
    {
        $tab = '11111111-1111-4111-8111-111111111111';
        $request = (new ServerRequest(method: 'POST', uri: '/api/auth/refresh'))
            ->withHeader('Sec-Fetch-Site', 'same-origin')
            ->withHeader('X-Platform-Browser-Tab', $tab)
            ->withCookieParams(['__Secure-platform-core-' . $tab => 'test-credential']);

        self::assertSame('test-credential', BrowserRefreshCookie::read($request));
        self::assertNull(BrowserRefreshCookie::read($request->withHeader('Sec-Fetch-Site', 'same-site')));
        self::assertNull(BrowserRefreshCookie::read($request->withoutHeader('Sec-Fetch-Site')));
        self::assertNull(BrowserRefreshCookie::read($request->withHeader(
            'X-Platform-Browser-Tab',
            '22222222-2222-4222-8222-222222222222',
        )));

        $clear = BrowserRefreshCookie::clear($request, new Response());
        self::assertSame('no-store', $clear->getHeaderLine('Cache-Control'));
        self::assertStringContainsString(
            'Path=/api/auth/refresh; Secure; HttpOnly; SameSite=Strict',
            $clear->getHeaderLine('Set-Cookie'),
        );
        self::assertStringNotContainsString('test-credential', $clear->getHeaderLine('Set-Cookie'));
    }
}
