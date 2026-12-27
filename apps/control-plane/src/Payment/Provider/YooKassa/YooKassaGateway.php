<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider\YooKassa;

use ControlPlane\Payment\Provider\PaymentProviderGateway;
use ControlPlane\Payment\Provider\PaymentAttemptLookup;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderPayment;
use ControlPlane\Payment\Provider\ProviderPaymentFailure;
use ControlPlane\Payment\Provider\ProviderPaymentRequest;
use ControlPlane\Payment\Provider\ProviderPaymentMethod;
use ControlPlane\Shared\Domain\IdentifierPolicy;

final readonly class YooKassaGateway implements PaymentProviderGateway, PaymentAttemptLookup
{
    public function __construct(private YooKassaApi $api, private string $returnUrl)
    {
        $parts = parse_url($returnUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            throw new \InvalidArgumentException('The YooKassa return URL must be absolute.');
        }
    }

    public function codes(): array
    {
        return ['yookassa'];
    }

    public function checkoutMethods(ProviderAccount $account, string $currency): array
    {
        YooKassaFiscalPolicy::validate($account);
        if ($currency !== 'RUB') {
            return [];
        }
        $supported = ['bank_card' => true, 'sbp' => false];

        return $account->enabledMethods === null ? $supported : array_intersect_key($supported, array_flip($account->enabledMethods));
    }

    public function createPayment(ProviderAccount $account, ProviderPaymentRequest $request): ProviderPayment
    {
        if ($request->currency !== 'RUB') {
            throw new \DomainException('YooKassa checkout supports RUB only.');
        }
        if ($request->amountMinor <= 0) {
            throw new \DomainException('YooKassa checkout requires a positive payment amount.');
        }
        if (!in_array($request->methodType, ['sbp', 'bank_card'], true)) {
            throw new \DomainException('Unsupported YooKassa payment method.');
        }
        if ($request->savePaymentMethod && $request->methodType !== 'bank_card') {
            throw new \DomainException('Only bank cards can be saved.');
        }
        $payload = [
            'amount' => ['value' => YooKassaApi::formatMinor($request->amountMinor), 'currency' => 'RUB'],
            'capture' => true,
            'description' => $request->description,
            'metadata' => [
                'payment_id' => $request->paymentId,
                'attempt_id' => $request->attemptId,
                'invoice_id' => $request->invoiceId,
            ],
        ];
        if ($request->providerPaymentMethodId !== null) {
            $payload['payment_method_id'] = IdentifierPolicy::opaqueKey($request->providerPaymentMethodId);
        } else {
            $payload['payment_method_data'] = ['type' => $request->methodType];
            $payload['confirmation'] = ['type' => 'redirect', 'return_url' => $this->paymentReturnUrl($request->paymentId)];
            if ($request->savePaymentMethod) $payload['save_payment_method'] = true;
        }

        return $this->api->create($account, 'payments', $request->providerRequestKey, $payload, fn (array $data): ProviderPayment => $this->parsePayment($data, true));
    }

    /** Preserve merchant routing parameters and fragments. The identifier grants no access. */
    private function paymentReturnUrl(string $paymentId): string
    {
        [$url, $fragment] = array_pad(explode('#', $this->returnUrl, 2), 2, null);
        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
        $parameters = array_filter(
            explode('&', $query),
            static fn (string $part): bool => $part !== '' && urldecode(explode('=', $part, 2)[0]) !== 'paymentId',
        );
        $parameters[] = 'paymentId=' . rawurlencode($paymentId);
        return $path . '?' . implode('&', $parameters) . ($fragment === null ? '' : '#' . $fragment);
    }

    public function getPayment(ProviderAccount $account, string $providerPaymentId): ProviderPayment
    {
        return $this->api->get($account, 'payments', $providerPaymentId, fn (array $data): ProviderPayment => $this->parsePayment($data, false));
    }

    public function lookupAttempts(ProviderAccount $account, string $attemptId, \DateTimeImmutable $createdAt, ?string $cursor): array
    {
        // The provider dates payments by its own clock. A wider range is safe: attempt_id identifies the match.
        $start = $createdAt->setTimezone(new \DateTimeZone('UTC'));
        $query = [
            'created_at.gte' => $start->modify('-5 minutes')->format('Y-m-d\TH:i:s\Z'),
            'created_at.lte' => $start->modify('+24 hours +5 minutes')->format('Y-m-d\TH:i:s\Z'),
            'limit' => 100,
        ];
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }
        return $this->api->paymentList($account, $query, static function (array $page) use ($attemptId, $cursor): array {
            $items = $page['items'] ?? null;
            $next = $page['next_cursor'] ?? null;
            if (($page['type'] ?? null) !== 'list' || !is_array($items) || !array_is_list($items)
                || ($next !== null && (!is_string($next) || $next === '' || $next === $cursor || strlen($next) > 4096))) {
                throw new \UnexpectedValueException('Invalid provider payment list.');
            }
            $ids = [];
            foreach ($items as $item) {
                if (!is_array($item) || !is_string($item['id'] ?? null)) {
                    throw new \UnexpectedValueException('Invalid provider payment list item.');
                }
                if (($item['metadata']['attempt_id'] ?? null) === $attemptId) {
                    $ids[] = IdentifierPolicy::opaqueKey($item['id']);
                }
            }
            return ['ids' => $ids, 'cursor' => $next];
        });
    }

    /** @return array<string, string> */
    private static function metadata(mixed $metadata): array
    {
        if (!is_array($metadata) || array_is_list($metadata)) {
            throw new \UnexpectedValueException('Invalid provider metadata.');
        }
        $normalized = [];
        foreach ($metadata as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                throw new \UnexpectedValueException('Invalid provider metadata.');
            }
            $normalized[$key] = $value;
        }

        return $normalized;
    }

    private function parsePayment(mixed $data, bool $create): ProviderPayment
    {
        if (!is_array($data) || array_is_list($data) || !is_string($data['id'] ?? null) || !is_string($data['status'] ?? null)
            || !is_bool($data['paid'] ?? null) || !is_array($data['amount'] ?? null)
            || !is_string($data['amount']['currency'] ?? null) || !array_key_exists('value', $data['amount'])
            || !array_key_exists('metadata', $data)) {
            throw new \UnexpectedValueException('Invalid provider payment response.');
        }
        $id = IdentifierPolicy::opaqueKey($data['id']);
        $status = $data['status'];
        if (!in_array($status, ['pending', 'waiting_for_capture', 'succeeded', 'canceled'], true)) {
            throw new \UnexpectedValueException('Unsupported provider payment status.');
        }
        $currency = $data['amount']['currency'];
        if ($currency !== 'RUB') {
            throw new \UnexpectedValueException('Unsupported provider currency.');
        }
        $confirmationUrl = null;
        if (isset($data['confirmation'])) {
            if (!is_array($data['confirmation']) || ($data['confirmation']['type'] ?? null) !== 'redirect'
                || !is_string($data['confirmation']['confirmation_url'] ?? null)) {
                throw new \UnexpectedValueException('Invalid provider confirmation.');
            }
            $confirmationUrl = $data['confirmation']['confirmation_url'];
            $parts = parse_url($confirmationUrl);
            if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || !isset($parts['host'])) {
                throw new \UnexpectedValueException('Invalid provider confirmation URL.');
            }
        }
        if ($create && $status === 'pending' && $confirmationUrl === null && ($data['payment_method'] ?? null) === null) {
            throw new \UnexpectedValueException('Pending provider payment has no confirmation URL.');
        }
        $capturedAt = null;
        if (isset($data['captured_at'])) {
            if (!is_string($data['captured_at']) || preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})\z/D', $data['captured_at']) !== 1) {
                throw new \UnexpectedValueException('Invalid provider settlement timestamp.');
            }
            $capturedAt = (new \DateTimeImmutable($data['captured_at']))->setTimezone(new \DateTimeZone('UTC'));
        }
        if ($status === 'succeeded' && ($data['paid'] !== true || $capturedAt === null)) {
            throw new \UnexpectedValueException('Successful provider payment is incomplete.');
        }

        return new ProviderPayment(
            $id,
            $status,
            $data['paid'],
            YooKassaApi::parseMinor($data['amount']['value']),
            $currency,
            self::metadata($data['metadata']),
            $confirmationUrl,
            $capturedAt,
            self::paymentMethod($data['payment_method'] ?? null),
            $status === 'canceled' ? self::failure($data['cancellation_details'] ?? null) : null,
        );
    }

    private static function failure(mixed $details): ProviderPaymentFailure
    {
        $reason = is_array($details) && is_string($details['reason'] ?? null)
            ? $details['reason'] : 'unknown';

        return match ($reason) {
            'expired_on_confirmation', 'expired_on_capture', 'insufficient_funds', 'general_decline',
            'card_network_offline', 'issuer_unavailable', 'payment_method_limit_exceeded' =>
                new ProviderPaymentFailure(ProviderPaymentFailure::RETRYABLE, $reason),
            'expired_card' => new ProviderPaymentFailure(ProviderPaymentFailure::PAYMENT_METHOD_INVALID, $reason, true),
            'fraud_suspected', 'identification_required', 'permission_revoked' =>
                new ProviderPaymentFailure(ProviderPaymentFailure::NON_RETRYABLE, $reason),
            'invalid_credentials', 'invalid_request' =>
                new ProviderPaymentFailure(ProviderPaymentFailure::OPERATIONAL, $reason),
            default => new ProviderPaymentFailure(ProviderPaymentFailure::UNKNOWN, 'provider_cancelled'),
        };
    }

    private static function paymentMethod(mixed $method): ?ProviderPaymentMethod
    {
        if (!is_array($method) || !is_string($method['id'] ?? null) || !is_string($method['type'] ?? null) || !is_bool($method['saved'] ?? null)) {
            return null;
        }
        $card = is_array($method['card'] ?? null) ? $method['card'] : [];
        $last4 = $card['last4'] ?? null;
        $month = self::cardInteger($card['expiry_month'] ?? null);
        $year = self::cardInteger($card['expiry_year'] ?? null);
        if (($last4 !== null && (!is_string($last4) || preg_match('/\A[0-9]{4}\z/D', $last4) !== 1))
            || ($month !== null && ($month < 1 || $month > 12))
            || ($year !== null && ($year < 2000 || $year > 2200))
            || (($month === null) !== ($year === null))) {
            throw new \UnexpectedValueException('Invalid provider payment method.');
        }

        return new ProviderPaymentMethod(
            IdentifierPolicy::opaqueKey($method['id']),
            $method['type'],
            $method['saved'],
            is_string($method['title'] ?? null) ? $method['title'] : null,
            is_string($card['card_type'] ?? null) ? $card['card_type'] : null,
            $last4,
            $month,
            $year,
            is_string($method['status'] ?? null) ? $method['status'] : null,
        );
    }

    private static function cardInteger(mixed $value): ?int
    {
        if ($value === null) return null;
        if (is_int($value)) return $value;
        if (is_string($value) && preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $value) === 1) return (int) $value;

        throw new \UnexpectedValueException('Invalid provider payment method.');
    }
}
