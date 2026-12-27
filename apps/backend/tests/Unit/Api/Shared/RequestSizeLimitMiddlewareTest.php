<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Shared;

use App\Api\Shared\RequestSizeLimitMiddleware;
use App\Api\Shared\ResponseFactory;
use App\Core\Internationalization\Application\LocaleNormalizer;
use App\Core\Internationalization\Application\SupportedLocales;
use App\Core\Internationalization\Application\TranslationService;
use HttpSoft\Message\ResponseFactory as PsrResponseFactory;
use HttpSoft\Message\ServerRequest;
use HttpSoft\Message\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\DataResponse\DataStream\DataStream;
use Yiisoft\DataResponse\ResponseFactory\DataResponseFactory;
use Yiisoft\RequestProvider\RequestProvider;
use Yiisoft\Translator\CategorySource;
use Yiisoft\Translator\IntlMessageFormatter;
use Yiisoft\Translator\Message\Php\MessageSource;
use Yiisoft\Translator\Translator;

final class RequestSizeLimitMiddlewareTest extends TestCase
{
    public function testRejectsDeclaredBodyOverLimitBeforeHandler(): void
    {
        $handler = new RecordingHandler();
        $request = (new ServerRequest(method: 'POST', uri: '/api/auth/login'))
            ->withHeader('Content-Length', '6000000');

        $response = $this->middleware()->process($request, $handler);

        $this->assertSame(413, $response->getStatusCode());
        $this->assertFalse($handler->called);
        $this->assertSame('http.payload_too_large', $this->errorCode($response));
    }

    public function testRejectsUnknownLengthBodyOverLimitWithoutLeaking(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('getSize')->willReturn(null);
        $body->method('eof')->willReturnOnConsecutiveCalls(false, false, true);
        $body->method('read')->willReturnOnConsecutiveCalls(
            str_repeat('A', 65536),
            str_repeat('B', RequestSizeLimitMiddleware::DEFAULT_MAX_BYTES),
        );
        $handler = new RecordingHandler();
        $request = (new ServerRequest(method: 'POST', uri: '/api/auth/login'))->withBody($body);

        $response = $this->middleware()->process($request, $handler);

        $this->assertSame(413, $response->getStatusCode());
        $this->assertFalse($handler->called);
        $this->assertSame('http.payload_too_large', $this->errorCode($response));
    }

    public function testBuffersSmallUnknownLengthBodyForTheHandler(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('getSize')->willReturn(null);
        $body->method('eof')->willReturnOnConsecutiveCalls(false, true);
        $body->method('read')->willReturn('{"ok":true}');
        $handler = new RecordingHandler();
        $request = (new ServerRequest(method: 'POST', uri: '/api/auth/login'))->withBody($body);

        $response = $this->middleware()->process($request, $handler);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($handler->called);
        $this->assertSame('{"ok":true}', $handler->request?->getBody()->getContents());
    }

    public function testEducationMultipartAllowlistHasRoomForTenMiBAndMultipartFraming(): void
    {
        $id = '018f0000-0000-7000-8000-000000000001';
        $middleware = $this->middleware();
        foreach (['/api/education/files', "/api/education/homework/$id/files", "/api/education/student/homework/$id/files"] as $uri) {
            $request = (new ServerRequest(method: 'POST', uri: $uri))
                ->withHeader('Content-Length', (string) (10 * 1024 * 1024 + 8192));
            self::assertSame(413, $middleware->process($request, new RecordingHandler())->getStatusCode());
            $request = $request->withHeader('Content-Type', 'multipart/form-data; boundary=example');
            self::assertSame(200, $middleware->process($request, new RecordingHandler())->getStatusCode());
            $oversized = $request->withHeader('Content-Length', (string) (12 * 1024 * 1024 + 1));
            self::assertSame(413, $middleware->process($oversized, new RecordingHandler())->getStatusCode());
            $wrongMethod = $request->withMethod('PUT');
            self::assertSame(413, $middleware->process($wrongMethod, new RecordingHandler())->getStatusCode());
        }
        $unrelated = (new ServerRequest(method: 'POST', uri: '/api/education/students/new'))
            ->withHeader('Content-Type', 'multipart/form-data; boundary=example')
            ->withHeader('Content-Length', '6000000');
        self::assertSame(413, $middleware->process($unrelated, new RecordingHandler())->getStatusCode());
    }

    public function testStreamingUploadsKeepTheirOwnAuthoritativeLimits(): void
    {
        $handler = new RecordingHandler();
        $request = (new ServerRequest(method: 'PUT', uri: '/api/storage/files'))
            ->withHeader('Content-Length', '1073741824');

        $response = $this->middleware()->process($request, $handler);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($handler->called);
        $this->assertSame('1073741824', $handler->request?->getHeaderLine('Content-Length'));
    }

    public function testMediaUploadPathIsNotBufferedAsJson(): void
    {
        $handler = new RecordingHandler();
        $request = (new ServerRequest(
            method: 'POST',
            uri: '/api/media/upload/018f0000-0000-7000-8000-000000000001',
        ))->withHeader('Content-Length', '2147483648');

        $response = $this->middleware()->process($request, $handler);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($handler->called);
    }

    private function middleware(): RequestSizeLimitMiddleware
    {
        return new RequestSizeLimitMiddleware($this->responseFactory(), new StreamFactory());
    }

    private function responseFactory(): ResponseFactory
    {
        $formatter = new IntlMessageFormatter();
        $translator = new Translator(
            locale: 'en-US',
            fallbackLocale: 'en-US',
            defaultMessageFormatter: $formatter,
        );
        $translator->addCategorySources(new CategorySource(
            'app',
            new MessageSource(dirname(__DIR__, 4) . '/resources/messages'),
            $formatter,
        ));

        $locales = new SupportedLocales(new LocaleNormalizer(), ['en-US', 'ru-RU'], 'en-US');
        return new ResponseFactory(
            new DataResponseFactory(new PsrResponseFactory()),
            new TranslationService($translator, $locales),
            $locales,
            new RequestProvider(),
        );
    }

    private function errorCode(ResponseInterface $response): string
    {
        $body = $response->getBody();
        $this->assertInstanceOf(DataStream::class, $body);
        $data = $body->getData();
        $this->assertIsArray($data);
        $this->assertIsArray($data['error']);
        return (string) $data['error']['code'];
    }
}

final class RecordingHandler implements RequestHandlerInterface
{
    public bool $called = false;
    public ?ServerRequestInterface $request = null;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->called = true;
        $this->request = $request;
        return (new PsrResponseFactory())->createResponse(200);
    }
}
