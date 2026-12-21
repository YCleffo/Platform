<?php

declare(strict_types=1);

namespace App\PlatformRuntime;

use App\Core\Auth\Application\ExternalAuthenticationException;
use App\Core\Auth\Application\ExternalSessionUnavailableException;
use App\Core\Auth\Application\ExternalSessionVerifier;
use App\Core\Auth\Application\VerifiedExternalIdentity;
use App\Environment;

/** Only this adapter knows where the trusted browser identity issuer lives. */
final readonly class WorkspaceIdentityClient implements ExternalSessionVerifier
{
    public function __construct(private string $origin) {}

    /** @return array{VerifiedExternalIdentity,string} */
    public function exchange(string $requestId, string $code, string $expectedUser, bool $native): array
    {
        $body = $this->post('exchange', $native
            ? ['requestId' => $requestId, 'code' => $code, 'platformUserId' => $expectedUser]
            : ['tab' => $requestId, 'code' => $code]);
        if ($body === null || !hash_equals($expectedUser, $body['subject'])) {
            throw new ExternalAuthenticationException();
        }
        $reference = $body['reference'] ?? null;
        if (!is_string($reference) || $reference === '' || strlen($reference) > 160) {
            throw new ExternalSessionUnavailableException();
        }
        return [new VerifiedExternalIdentity('platform', $body['subject']), $reference];
    }

    public function activeSubject(string $reference): ?string
    {
        return $this->post('status', ['reference' => $reference])['subject'] ?? null;
    }

    /** @param array<string,string> $payload
     *  @return array{subject:string,reference?:mixed}|null */
    private function post(string $operation, array $payload): ?array
    {
        $origin = rtrim($this->origin, '/');
        $internal = !Environment::isProd() && in_array($origin, ['http://control-plane:8000', 'http://control-plane-test:8000'], true);
        if (!$internal && preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~D', $origin) !== 1) {
            throw new ExternalSessionUnavailableException('The workspace identity issuer is unavailable.');
        }
        $handle = curl_init($origin . '/api/control/auth/workspace-login/v1/' . $operation);
        if ($handle === false) {
            throw new ExternalSessionUnavailableException('The workspace identity transport is unavailable.');
        }
        $response = '';
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => $operation === 'status' ? 2 : 5,
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $curl, string $chunk) use (&$response): int {
                if (strlen($chunk) + strlen($response) > 4096) {
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (curl_exec($handle) === false) {
            throw new ExternalSessionUnavailableException('The workspace identity issuer was unreachable.');
        }
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($status === 401 || $status === 403) {
            return null;
        }
        $body = json_decode($response, true, 4);
        $subject = is_array($body) ? ($body['subject'] ?? null) : null;
        if ($status !== 200 || !is_array($body) || !is_string($subject)
            || !preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D', $subject)) {
            throw new ExternalSessionUnavailableException('Invalid workspace identity response.');
        }
        return ['subject' => $subject, 'reference' => $body['reference'] ?? null];
    }
}
