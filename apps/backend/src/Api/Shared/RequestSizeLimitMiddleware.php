<?php

declare(strict_types=1);

namespace App\Api\Shared;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Http\Status;

final readonly class RequestSizeLimitMiddleware implements MiddlewareInterface
{
    public const int DEFAULT_MAX_BYTES = 5 * 1024 * 1024; // 5MB
    // Matches PHP post_max_size. The file store enforces the individual file cap while reading.
    private const int MULTIPART_MAX_BYTES = 12 * 1024 * 1024;

    /**
     * These endpoints stream a bounded binary body and enforce their own
     * authoritative size limit while reading. Buffering them as JSON here
     * would break large uploads and duplicate the endpoint policy.
     *
     * @var list<string>
     */
    private const STREAMING_PATHS = [
        '/api/storage/files',
        '/api/device-agent/storage/file',
    ];

    public function __construct(
        private ResponseFactory $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->isStreamingUpload($request)) {
            return $handler->handle($request);
        }

        $limit = $this->bodyLimit($request);
        $contentLength = $request->getHeaderLine('Content-Length');
        if ($contentLength !== '' && (int) $contentLength > $limit) {
            return $this->tooLarge();
        }

        $body = $request->getBody();
        $bodySize = $body->getSize();
        if ($bodySize === null) {
            $buffer = '';
            while (!$body->eof() && strlen($buffer) <= $limit) {
                $chunk = $body->read(min(65536, $limit + 1 - strlen($buffer)));
                if ($chunk === '') {
                    break;
                }
                $buffer .= $chunk;
            }
            if (strlen($buffer) > $limit) {
                return $this->tooLarge();
            }
            $request = $request->withBody($this->streamFactory->createStream($buffer));
            $bodySize = strlen($buffer);
        }

        if ($bodySize > $limit) {
            return $this->tooLarge();
        }

        return $handler->handle($request);
    }

    private function bodyLimit(ServerRequestInterface $request): int
    {
        $type = trim(explode(';', $request->getHeaderLine('Content-Type'), 2)[0]);
        if ($request->getMethod() !== 'POST' || strcasecmp($type, 'multipart/form-data') !== 0) {
            return $this->maxBytes;
        }
        $path = $request->getUri()->getPath();
        if ($path === '/api/education/files'
            || (preg_match('~^/api/education/(?:student/)?homework/([^/]+)/files$~D', $path, $matches)
                && Uuid::isValid($matches[1]))) {
            return self::MULTIPART_MAX_BYTES;
        }
        return $this->maxBytes;
    }

    private function isStreamingUpload(ServerRequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();
        if ($request->getMethod() === 'PUT' && in_array($path, self::STREAMING_PATHS, true)) {
            return true;
        }
        return $request->getMethod() === 'POST' && str_starts_with($path, '/api/media/upload/');
    }

    private function tooLarge(): ResponseInterface
    {
        return $this->responseFactory->error(
            ApiMessage::HTTP_PAYLOAD_TOO_LARGE,
            Status::PAYLOAD_TOO_LARGE,
        );
    }
}
