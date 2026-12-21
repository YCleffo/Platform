<?php

declare(strict_types=1);

namespace App\Core\Auth\Api;

use App\Api\Shared\ResponseFactory;
use App\Api\Shared\Uuid;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class BrowserRefreshCookie
{
    private const string PATH = '/api/auth/refresh';

    public static function accepts(ServerRequestInterface $request): bool
    {
        return self::name($request) !== null;
    }

    private static function name(ServerRequestInterface $request): ?string
    {
        $tab = $request->getHeaderLine('X-Platform-Browser-Tab');
        if ($request->getHeaderLine('Sec-Fetch-Site') !== 'same-origin'
            || !Uuid::isCanonicalV4($tab)
        ) {
            return null;
        }
        return '__Secure-platform-core-' . $tab;
    }

    public static function read(ServerRequestInterface $request): ?string
    {
        $name = self::name($request);
        $value = $name === null ? null : ($request->getCookieParams()[$name] ?? null);
        return is_string($value) && strlen($value) <= 256 ? $value : null;
    }

    /** @param array<string,mixed> $data */
    public static function success(
        ServerRequestInterface $request,
        ResponseFactory $responses,
        array $data,
    ): ResponseInterface {
        $response = $responses->success($data)->withHeader('Cache-Control', 'no-store');
        $name = self::name($request);
        $token = $data['refreshToken'] ?? null;
        $expires = $data['sessionExpiresAt'] ?? null;
        if ($name === null || !is_string($token) || $token === '' || !is_string($expires)) {
            return $response;
        }
        return self::set($response, $name, $token, new DateTimeImmutable($expires));
    }

    public static function clear(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response = $response->withHeader('Cache-Control', 'no-store');
        $name = self::name($request);
        return $name === null ? $response : self::set($response, $name, '', new DateTimeImmutable('@0'));
    }

    private static function set(
        ResponseInterface $response,
        string $name,
        string $value,
        DateTimeImmutable $expires,
    ): ResponseInterface {
        $date = $expires->setTimezone(new DateTimeZone('GMT'))->format('D, d M Y H:i:s \G\M\T');
        return $response->withAddedHeader('Set-Cookie', $name . '=' . rawurlencode($value)
            . '; Expires=' . $date . '; Path=' . self::PATH . '; Secure; HttpOnly; SameSite=Strict');
    }
}
