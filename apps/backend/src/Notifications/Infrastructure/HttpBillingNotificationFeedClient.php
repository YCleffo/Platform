<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure;

use App\Notifications\Application\BillingNotificationFeedClient;
use DomainException;

final readonly class HttpBillingNotificationFeedClient implements BillingNotificationFeedClient
{
    public function pull(string $controlPlaneUrl, string $authorization, int $after, int $limit): array
    {
        if ($after < 0 || $limit < 1 || $limit > 100) {
            throw new DomainException('Invalid billing event cursor.');
        }
        $parts = parse_url($controlPlaneUrl);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new DomainException('Invalid Control Plane URL.');
        }
        $url = rtrim($controlPlaneUrl, '/') . '/api/m2m/billing/events?'
            . http_build_query(['after' => (string) $after, 'limit' => (string) $limit], '', '&', PHP_QUERY_RFC3986);
        $handle = curl_init($url);
        if ($handle === false) {
            throw new DomainException('Billing event transport unavailable.');
        }
        $response = '';
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => ['Authorization: ' . $authorization, 'Accept: application/json'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $curl, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > 1000000) {
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            if (curl_exec($handle) === false || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
                throw new DomainException('Control Plane billing event pull failed.');
            }
            $decoded = json_decode($response, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || !isset($decoded['events']) || !is_array($decoded['events'])
                || count($decoded['events']) > 100) {
                throw new DomainException('Invalid billing event response.');
            }
            /** @var array<string, mixed> $decoded */
            return $decoded;
        } catch (\JsonException) {
            throw new DomainException('Invalid billing event response.');
        } finally {
            curl_close($handle);
        }
    }
}
