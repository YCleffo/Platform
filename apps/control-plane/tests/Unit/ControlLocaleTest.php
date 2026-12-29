<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Unit;

use ControlPlane\Infrastructure\Http\ApiRequest;
use ControlPlane\Shared\Domain\ControlLocale;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ControlLocaleTest extends TestCase
{
    public function testLanguageIsNormalizedBeforeQueuingAndRendering(): void
    {
        foreach (['ru', 'RU_ru', 'ru-KZ', ' ru-Cyrl-RU ', 'ru-643'] as $tag) {
            self::assertSame('ru', ControlLocale::normalize($tag));
        }
        foreach ([null, ['ru'], 'rubbish', 'ru-12345', 'ru, en', 'en-GB', 'fr-FR'] as $tag) {
            self::assertSame('en', ControlLocale::normalize($tag));
        }
    }

    public function testExplicitPreferenceThenAcceptedLanguagesThenEnglish(): void
    {
        $request = Request::create('/');
        self::assertSame('en', ApiRequest::locale($request));
        $request->headers->set('Accept-Language', 'es, en-US;q=0.1, ru-RU;q=0.9');
        self::assertSame('ru', ApiRequest::locale($request));
        self::assertSame('en', ApiRequest::locale($request, 'en'));
        $request->headers->set('Accept-Language', 'ru;q=0, es');
        self::assertSame('en', ApiRequest::locale($request));
        self::assertSame('ru', ApiRequest::locale($request, 'RU'));
    }
}
