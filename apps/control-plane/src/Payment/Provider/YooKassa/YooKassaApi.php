<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider\YooKassa;

use ControlPlane\Billing\Domain\Money;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\PaymentProviderSecretResolver;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Privacy\ControlProviderEgressPolicy;
use ControlPlane\Shared\Domain\IdentifierPolicy;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class YooKassaApi
{
    private const API_BASE = 'https://api.yookassa.ru/v3/';

    public function __construct(
        private HttpClientInterface $httpClient,
        private PaymentProviderSecretResolver $secrets,
        private ControlProviderEgressPolicy $egress,
    ) {
    }

    /**
     * @template T
     * @param callable(array<string, mixed>): T $parse
     * @param array<string, mixed> $payload
     * @param (\Closure(): void)|null $beforeDispatch
     * @return T
     */
    public function create(ProviderAccount $account, string $resource, string $key, array $payload, callable $parse,
        ?\Closure $beforeDispatch = null): mixed
    {
        return $this->request($account, $resource, 'POST', $resource, [
            'headers' => ['Idempotence-Key' => IdentifierPolicy::opaqueKey($key)],
            'json' => $payload,
        ], $parse, beforeDispatch: $beforeDispatch);
    }

    /**
     * @template T
     * @param callable(array<string, mixed>): T $parse
     * @return T
     */
    public function get(ProviderAccount $account, string $resource, string $id, callable $parse): mixed
    {
        return $this->request($account, $resource, 'GET', $resource . '/' . rawurlencode(IdentifierPolicy::opaqueKey($id)), [], $parse);
    }

    /**
     * @template T
     * @param array<string,string|int> $query
     * @param callable(array<string,mixed>):T $parse
     * @return T
     */
    public function paymentList(ProviderAccount $account, array $query, callable $parse): mixed
    {
        return $this->request($account, 'payment_list', 'GET', 'payments', ['query' => $query], $parse);
    }

    /** @return array<string,mixed> */
    public function refundList(ProviderAccount $account, string $paymentId, ?string $cursor): array
    {
        $query = ['payment_id' => IdentifierPolicy::opaqueKey($paymentId), 'limit' => 100];
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }
        return $this->request($account, 'refund_list', 'GET', 'refunds', ['query' => $query], static fn (array $page): array => $page);
    }

    /** @return array<string, mixed> */
    public function shop(ProviderAccount $account, #[\SensitiveParameter] ?string $candidateKey): array
    {
        $this->egress->assertAllowed('yookassa', 'refund', ['payment_reference', 'billing_contact']);
        $this->egress->assertAllowed('yookassa', 'fiscal_receipt', ['billing_contact', 'fiscal_details']);
        return $this->request($account, 'me', 'GET', 'me', [], static fn (array $data): array => $data, $candidateKey);
    }

    /**
     * @template T
     * @param array<string, mixed> $options
     * @param callable(array<string, mixed>): T $parse
     * @param (\Closure(): void)|null $beforeDispatch
     * @return T
     */
    private function request(
        ProviderAccount $account,
        string $resource,
        string $method,
        string $path,
        array $options,
        callable $parse,
        #[\SensitiveParameter] ?string $candidateKey = null,
        ?\Closure $beforeDispatch = null,
    ): mixed {
        if ($account->providerCode !== 'yookassa') {
            throw new \DomainException('Unsupported YooKassa account.');
        }
        [$purpose, $categories, $prefix] = match ($resource) {
            'me', 'payments', 'payment_list' => ['payment', ['payment_reference', 'billing_contact'], ''],
            'refunds', 'refund_list' => ['refund', ['payment_reference', 'billing_contact'], 'refund_'],
            'receipts' => ['fiscal_receipt', ['billing_contact', 'fiscal_details'], 'receipt_'],
            default => throw new \LogicException('Unsupported YooKassa resource.'),
        };
        $this->egress->assertAllowed('yookassa', $purpose, $categories);
        $options['auth_basic'] = [IdentifierPolicy::opaqueKey($account->externalAccountId), $candidateKey ?? $this->secrets->resolve($account)];
        $options['timeout'] = 10.0;
        $options['max_duration'] = 15.0;
        $options['max_redirects'] = 0;
        $options['extra'] = ['trace_content' => false];
        // Local authorization and dispatch failures must never look like lost provider responses.
        if ($beforeDispatch !== null) $beforeDispatch();
        try {
            $response = $this->httpClient->request($method, self::API_BASE . $path, $options);
            $status = $response->getStatusCode();
            if ($status >= 400 && $status < 500 && !in_array($status, [408, 409, 425, 429], true)) {
                throw PaymentProviderException::definitive(match ($status) {
                    401, 403 => 'provider_authentication_failed',
                    400, 422 => 'invalid_' . ($prefix ?: 'provider_') . 'request',
                    default => $prefix . 'provider_rejected',
                });
            }
            if ($status < 200 || $status >= 300) {
                throw PaymentProviderException::uncertain($prefix . 'provider_unavailable');
            }
            // Associative decoding would make an empty JSON object indistinguishable from an empty list.
            $data = json_decode($response->getContent(false), $resource !== 'refund_list', 32, JSON_THROW_ON_ERROR);
            if ($resource === 'refund_list') {
                if ($status !== 200 || !$data instanceof \stdClass || !is_array($data->items ?? null)) {
                    throw new \DomainException('Incomplete provider refund list.');
                }
                $data = get_object_vars($data);
                $data['items'] = array_map(static function (mixed $item): array {
                    if (!$item instanceof \stdClass) {
                        throw new \DomainException('Invalid provider refund item.');
                    }
                    $fields = get_object_vars($item);
                    if (($fields['amount'] ?? null) instanceof \stdClass) {
                        $fields['amount'] = get_object_vars($fields['amount']);
                    }
                    return $fields;
                }, $data['items']);
            }
            if (!is_array($data) || array_is_list($data)) {
                throw new \UnexpectedValueException('Expected an object.');
            }

            if ($account->testMode !== null && $resource === 'payments' && ($data['test'] ?? null) !== $account->testMode) {
                throw new \UnexpectedValueException('Payment environment mismatch.');
            }
            if ($account->testMode !== null && $resource === 'payment_list') {
                foreach ($data['items'] ?? [] as $item) {
                    if (($item['test'] ?? null) !== $account->testMode) {
                        throw new \UnexpectedValueException('Payment list environment mismatch.');
                    }
                }
            }
            return $parse($data);
        } catch (PaymentProviderException $exception) {
            throw $exception;
        } catch (TransportExceptionInterface) {
            throw PaymentProviderException::uncertain($prefix . 'provider_unavailable');
        } catch (\Throwable $failure) {
            if ($resource === 'refund_list' && $failure instanceof \DomainException) {
                throw $failure;
            }
            throw PaymentProviderException::uncertain('invalid_' . $prefix . 'provider_response');
        }
    }

    public static function formatMinor(int $amount): string
    {
        return intdiv($amount, 100) . '.' . str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function parseMinor(mixed $value): int
    {
        if (!is_string($value) || preg_match('/\A(0|[1-9][0-9]*)\.([0-9]{2})\z/D', $value, $matches) !== 1) {
            throw new \UnexpectedValueException('Invalid provider amount.');
        }
        $major = Money::nonNegativeBigInt($matches[1]);
        if ($major > intdiv(PHP_INT_MAX - (int) $matches[2], 100)) {
            throw new \UnexpectedValueException('Provider amount is too large.');
        }

        return $major * 100 + (int) $matches[2];
    }
}
