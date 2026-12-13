<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure;

use App\Notifications\Application\BillingNotificationFeedClient;
use App\Notifications\Application\BillingNotificationBinding;
use DomainException;

final readonly class HttpBillingNotificationFeedClient implements BillingNotificationFeedClient
{
    public function pull(string $controlPlaneUrl, string $authorization, int $after, int $limit): array
    {
        if ($after < 0 || $limit < 1 || $limit > 100) {
            throw new DomainException('Invalid billing event cursor.');
        }
        $query = http_build_query(['after' => (string) $after, 'limit' => (string) $limit, 'recipient_contract' => '1'], '', '&', PHP_QUERY_RFC3986);
        $decoded = $this->request($controlPlaneUrl, '/events?' . $query, $authorization);
        if (!isset($decoded['events']) || !is_array($decoded['events']) || count($decoded['events']) > 100
            || !array_key_exists('recipient', $decoded)) {
            throw new DomainException('Invalid billing event response.');
        }
        return $decoded;
    }

    public function recipient(string $controlPlaneUrl, string $authorization): ?BillingNotificationBinding
    {
        $decoded = $this->request($controlPlaneUrl, '/recipient', $authorization);
        if (!array_key_exists('recipient', $decoded)) {
            throw new DomainException('Invalid billing recipient response.');
        }
        return BillingNotificationBinding::fromFeed($decoded['recipient']);
    }

    public function proposal(string $controlPlaneUrl, string $authorization, array $identity): ?array
    {
        $decoded = $this->request($controlPlaneUrl, '/recipient/status', $authorization, $identity);
        $proposal = $decoded['proposal'] ?? null;
        if (array_key_exists('proposal', $decoded) && $proposal === null) {
            return null;
        }
        $bindingId = is_array($proposal) ? ($proposal['binding_id'] ?? null) : null;
        $confirmed = is_array($proposal) ? ($proposal['confirmed'] ?? null) : null;
        if (!is_string($bindingId) || !BillingNotificationBinding::isUuid($bindingId) || !is_bool($confirmed)) {
            throw new DomainException('Invalid billing recipient proposal.');
        }
        return ['binding_id' => $bindingId, 'confirmed' => $confirmed];
    }

    public function changeRecipient(string $controlPlaneUrl, string $authorization, array $identity, bool $revoke): bool
    {
        $operation = $revoke ? 'revoke' : 'confirm';
        $decoded = $this->request($controlPlaneUrl, '/recipient/' . $operation, $authorization, $identity);
        return ($decoded[$revoke ? 'revoked' : 'confirmed'] ?? false) === true;
    }

    /** @param array<string, string>|null $data
     * @return array<string, mixed>
     */
    private function request(string $controlPlaneUrl, string $path, string $authorization, ?array $data = null): array
    {
        $parts = parse_url($controlPlaneUrl);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new DomainException('Invalid Control Plane URL.');
        }
        $url = rtrim($controlPlaneUrl, '/') . '/api/m2m/billing' . $path;
        $handle = curl_init($url);
        if ($handle === false) {
            throw new DomainException('Billing event transport unavailable.');
        }
        $response = '';
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => ['Authorization: ' . $authorization, 'Accept: application/json', 'Content-Type: application/json'],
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
        if ($data !== null) {
            curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($data, JSON_THROW_ON_ERROR)]);
        }
        try {
            if (curl_exec($handle) === false) {
                throw new DomainException('Control Plane billing event pull failed.');
            }
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($status === 404 && $data !== null) {
                return [];
            }
            if ($status !== 200) {
                throw new DomainException('Control Plane billing event pull failed.');
            }
            $decoded = json_decode($response, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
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
