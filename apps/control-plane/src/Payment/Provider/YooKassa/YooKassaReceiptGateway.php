<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider\YooKassa;

use ControlPlane\Billing\Domain\Money;
use ControlPlane\Payment\Provider\FiscalReceiptItem;
use ControlPlane\Payment\Provider\FiscalReceiptProviderGateway;
use ControlPlane\Payment\Provider\FiscalReceiptRequest;
use ControlPlane\Payment\Provider\FiscalRegistration;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderReceipt;
use ControlPlane\Shared\Domain\IdentifierPolicy;

final readonly class YooKassaReceiptGateway implements FiscalReceiptProviderGateway
{
    public function __construct(private YooKassaApi $api)
    {
    }

    public function createReceipt(ProviderAccount $account, FiscalReceiptRequest $request): ProviderReceipt
    {
        if ($request->currency !== 'RUB' || $request->amountMinor <= 0 || $request->items === [] || count($request->items) > 80
            || !filter_var($request->customerEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('YooKassa receipt requires positive RUB money and items.');
        }
        $total = 0;
        foreach ($request->items as $item) {
            YooKassaFiscalPolicy::validateValues($item->vatCode, $item->paymentSubject, $item->paymentMode);
            if ($item->currency !== $request->currency || $item->quantity <= 0 || $item->unitAmountMinor <= 0
                || trim($item->description) === '' || mb_strlen($item->description) > 128
                || $item->totalMinor !== $item->unitAmountMinor * $item->quantity) {
                throw new \DomainException('YooKassa receipt item money is inconsistent.');
            }
            $total += $item->totalMinor;
        }
        if ($total !== $request->amountMinor) {
            throw new \DomainException('YooKassa receipt total is inconsistent.');
        }
        if (!in_array($request->receiptType, ['payment', 'refund'], true)
            || ($request->receiptType === 'refund' && !is_string($request->providerRefundId))) {
            throw new \DomainException('Unsupported YooKassa receipt type.');
        }
        $payload = [
            'type' => $request->receiptType,
            'send' => true,
            'internet' => true,
            'customer' => array_filter(['email' => $request->customerEmail, 'full_name' => $request->customerName], static fn (mixed $value): bool => $value !== null),
            'items' => array_map(static fn (FiscalReceiptItem $item): array => [
                'description' => $item->description,
                'quantity' => $item->quantity,
                'amount' => ['value' => YooKassaApi::formatMinor($item->unitAmountMinor), 'currency' => $item->currency],
                'vat_code' => $item->vatCode,
                'payment_subject' => $item->paymentSubject,
                'payment_mode' => $item->paymentMode,
            ], $request->items),
            'settlements' => [[
                'type' => 'cashless',
                'amount' => ['value' => YooKassaApi::formatMinor($request->amountMinor), 'currency' => $request->currency],
            ]],
        ];
        if ($account->taxSystemCode !== null) {
            $payload['tax_system_code'] = $account->taxSystemCode;
        }
        if ($request->receiptType === 'payment') {
            $payload['payment_id'] = IdentifierPolicy::opaqueKey($request->providerPaymentId);
        } else {
            $payload['refund_id'] = IdentifierPolicy::opaqueKey((string) $request->providerRefundId);
        }

        return $this->api->create($account, 'receipts', $request->providerRequestKey, $payload, $this->parse(...));
    }

    public function getReceipt(ProviderAccount $account, string $providerReceiptId): ProviderReceipt
    {
        return $this->api->get($account, 'receipts', $providerReceiptId, $this->parse(...));
    }

    /** @param array<string, mixed> $data */
    private function parse(array $data): ProviderReceipt
    {
        if (!is_string($data['id'] ?? null) || !in_array($data['type'] ?? null, ['payment', 'refund'], true)
            || !is_string($data['status'] ?? null)
            || !is_array($data['items'] ?? null) || !array_is_list($data['items']) || $data['items'] === [] || count($data['items']) > 80) {
            throw new \UnexpectedValueException('Invalid provider receipt response.');
        }
        if (!in_array($data['status'], ['pending', 'succeeded', 'canceled'], true)) {
            throw new \UnexpectedValueException('Unsupported provider receipt status.');
        }
        $type = $data['type'];
        if (($type === 'payment' && !is_string($data['payment_id'] ?? null)) || ($type === 'refund' && !is_string($data['refund_id'] ?? null))) {
            throw new \UnexpectedValueException('Invalid provider receipt source reference.');
        }
        $items = [];
        $total = 0;
        foreach ($data['items'] as $item) {
            if (!is_array($item) || !is_string($item['description'] ?? null) || !isset($item['quantity'])
                || !is_array($item['amount'] ?? null) || !isset($item['amount']['value']) || !is_string($item['amount']['currency'] ?? null)
                || !is_int($item['vat_code'] ?? null) || !is_string($item['payment_subject'] ?? null) || !is_string($item['payment_mode'] ?? null)) {
                throw new \UnexpectedValueException('Invalid provider receipt item.');
            }
            $quantity = self::parseQuantity($item['quantity']);
            $unit = YooKassaApi::parseMinor($item['amount']['value']);
            if ($item['amount']['currency'] !== 'RUB' || $unit <= 0 || $unit > intdiv(PHP_INT_MAX - $total, $quantity)) {
                throw new \UnexpectedValueException('Invalid receipt total.');
            }
            $total += $unit * $quantity;
            $items[] = new FiscalReceiptItem($item['description'], $quantity, $unit, $unit * $quantity, 'RUB', $item['vat_code'], $item['payment_subject'], $item['payment_mode']);
        }
        // The Receipt object can omit settlements. When present it must match the item total.
        if (array_key_exists('settlements', $data)) {
            $settlements = $data['settlements'];
            if (!is_array($settlements) || !array_is_list($settlements) || count($settlements) !== 1
                || !is_array($settlements[0]) || ($settlements[0]['type'] ?? null) !== 'cashless'
                || !is_array($settlements[0]['amount'] ?? null) || ($settlements[0]['amount']['currency'] ?? null) !== 'RUB'
                || YooKassaApi::parseMinor($settlements[0]['amount']['value'] ?? null) !== $total) {
                throw new \UnexpectedValueException('Invalid provider receipt settlement.');
            }
        }
        $registration = $data['status'] === 'succeeded' ? self::registration($data) : null;

        return new ProviderReceipt(
            IdentifierPolicy::opaqueKey($data['id']),
            $type,
            $type === 'payment' ? IdentifierPolicy::opaqueKey($data['payment_id']) : '',
            $data['status'],
            $total,
            'RUB',
            $items,
            $registration?->registeredAt?->setTimezone(new \DateTimeZone('UTC')),
            $type === 'refund' ? IdentifierPolicy::opaqueKey($data['refund_id']) : null,
            $registration,
        );
    }

    /** @param array<string, mixed> $data */
    private static function registration(array $data): ?FiscalRegistration
    {
        $date = $data['registered_at'] ?? null;
        $registered = null;
        if ($date !== null) {
            if (!is_string($date) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:[0-5]\d)\z/D', $date)) {
                throw new \UnexpectedValueException('Invalid receipt timestamp.');
            }
            $registered = new \DateTimeImmutable($date);
            if (\DateTimeImmutable::getLastErrors() !== false) {
                throw new \UnexpectedValueException('Invalid receipt date.');
            }
        }
        $storage = $data['fiscal_storage_number'] ?? null;
        $document = $data['fiscal_document_number'] ?? null;
        $attribute = $data['fiscal_attribute'] ?? null;
        $cashbox = $data['fiscal_provider_id'] ?? null;
        $tax = $data['tax_system_code'] ?? null;
        if ($registered === null && $storage === null && $document === null && $attribute === null && $cashbox === null && $tax === null) {
            return null;
        }

        return new FiscalRegistration($registered, $storage, $document, $attribute, $cashbox === null ? null : IdentifierPolicy::opaqueKey($cashbox), $tax);
    }

    private static function parseQuantity(mixed $quantity): int
    {
        if (is_int($quantity) && $quantity > 0) {
            return $quantity;
        }
        if (is_float($quantity) && $quantity >= 1 && $quantity <= 2147483647 && floor($quantity) === $quantity) {
            return (int) $quantity;
        }
        if (is_string($quantity) && preg_match('/\A([1-9][0-9]*)(?:\.0+)?\z/D', $quantity, $matches) === 1) {
            return Money::nonNegativeBigInt($matches[1]);
        }
        throw new \UnexpectedValueException('Invalid provider receipt quantity.');
    }
}
