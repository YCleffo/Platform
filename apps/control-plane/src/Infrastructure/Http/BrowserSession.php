<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class BrowserSession
{
    public const USER_CONTEXT_HEADER = 'X-Platform-Expected-Control-User';
    private const NAME = '__Secure-platform-commercial-session';
    private const PATH = '/api/control';
    private const MFA_NAME = '__Secure-platform-commercial-mfa';
    private const MFA_PATH = '/api/control/auth/browser';
    public const TRANSPORT_HEADER = 'X-Platform-Commercial-Session';

    public static function requested(Request $request): bool
    {
        return $request->headers->get(self::TRANSPORT_HEADER) === '1';
    }

    public static function accepts(Request $request): bool
    {
        return self::requested($request) && $request->headers->get('Sec-Fetch-Site') === 'same-origin';
    }

    public static function credential(Request $request): string
    {
        return self::read($request, self::NAME);
    }

    public static function mfaChallenge(Request $request): string
    {
        return self::read($request, self::MFA_NAME);
    }

    private static function read(Request $request, string $name): string
    {
        $token = self::accepts($request) ? ($request->cookies->all()[$name] ?? '') : '';

        return is_string($token) && strlen($token) <= 200 ? $token : '';
    }

    /** @param array<string,mixed> $data */
    public static function started(array $data): JsonResponse
    {
        if (($data['status'] ?? null) === 'mfa_required') {
            if (!is_string($data['challenge_token'] ?? null) || !is_int($data['expires_in'] ?? null)) {
                throw new \LogicException('The browser MFA challenge could not be issued.');
            }
            $response = new JsonResponse(['status' => 'mfa_required', 'expires_in' => $data['expires_in']], headers: ['Cache-Control' => 'no-store']);
            $response->headers->setCookie(self::cookie(self::MFA_NAME, self::MFA_PATH, $data['challenge_token'], time() + $data['expires_in']));

            return $response;
        }
        if (!is_string($data['access_token'] ?? null) || !is_int($data['session_expires_in'] ?? null)) {
            throw new \LogicException('The browser session could not be issued.');
        }

        $response = new JsonResponse(['status' => 'authenticated'], headers: ['Cache-Control' => 'no-store']);
        $response->headers->setCookie(self::cookie(self::NAME, self::PATH, $data['access_token'], time() + $data['session_expires_in']));
        self::clearChallenge($response);

        return $response;
    }

    public static function clear(Response $response): void
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->setCookie(self::cookie(self::NAME, self::PATH, '', 1));
        self::clearChallenge($response);
    }

    private static function clearChallenge(Response $response): void
    {
        $response->headers->setCookie(self::cookie(self::MFA_NAME, self::MFA_PATH, '', 1));
    }

    private static function cookie(string $name, string $path, string $token, int $expires): Cookie
    {
        return Cookie::create($name, $token, $expires, $path, secure: true, httpOnly: true, sameSite: Cookie::SAMESITE_STRICT);
    }
}
