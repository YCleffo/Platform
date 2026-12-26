<?php

declare(strict_types=1);

namespace ControlPlane\Fiscalization\Application;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Billing\Domain\Money;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class GetReceipt
{
    public function __construct(private Connection $connection, private AccountAuthorization $authorization)
    {
    }

    /** @return array<string, mixed> */
    public function get(string $userId, string $accountId, string $paymentId): array
    {
        return $this->forSource($userId, $accountId, $paymentId, 'payment');
    }

    /** @return array<string, mixed> */
    public function forRefund(string $userId, string $accountId, string $refundId): array
    {
        return $this->forSource($userId, $accountId, $refundId, 'refund');
    }

    /** @return array<string, mixed> */
    private function forSource(string $userId, string $accountId, string $sourceId, string $type): array
    {
        if (!Uuid::isValid($userId) || !Uuid::isValid($accountId) || !Uuid::isValid($sourceId)) {
            throw new \InvalidArgumentException('Invalid public identifier.');
        }
        $this->authorization->requirePermission($userId, $accountId, 'account.read');
        $receipt = $this->connection->fetchAssociative(<<<'SQL'
SELECT id, payment_id, refund_id, receipt_type AS type, status, external_receipt_id, amount_minor, currency, created_at, completed_at
FROM commercial.receipts
WHERE commercial_account_id = ? AND receipt_type = ? AND (CASE WHEN receipt_type = 'payment' THEN payment_id ELSE refund_id END) = ?
SQL, [$accountId, $type, $sourceId]);
        if ($receipt === false) {
            throw new \DomainException('Receipt was not found.');
        }
        $items = $this->connection->fetchAllAssociative('SELECT description, quantity, unit_amount_minor, total_minor, currency, vat_code, payment_subject, payment_mode FROM commercial.receipt_items WHERE receipt_id = ? ORDER BY created_at, id', [$receipt['id']]);
        foreach ($items as &$item) {
            $item['quantity'] = (int) $item['quantity'];
            $item['unit_amount_minor'] = Money::nonNegativeBigInt($item['unit_amount_minor']);
            $item['total_minor'] = Money::nonNegativeBigInt($item['total_minor']);
            $item['vat_code'] = (int) $item['vat_code'];
        }
        unset($item);
        $receipt['amount_minor'] = Money::nonNegativeBigInt($receipt['amount_minor']);
        $receipt['created_at'] = (new \DateTimeImmutable($receipt['created_at']))->format(DATE_ATOM);
        $receipt['completed_at'] = $receipt['completed_at'] === null ? null : (new \DateTimeImmutable($receipt['completed_at']))->format(DATE_ATOM);
        $receipt['fiscal'] = $this->fiscalData($receipt['id'], $type, $receipt['amount_minor'], $receipt['currency']);
        $merchant = $this->connection->fetchAssociative(<<<'SQL'
SELECT publication.seller, shop.test_mode FROM commercial.payment_attempts a
JOIN commercial.payment_provider_accounts shop ON shop.id = a.provider_account_id
LEFT JOIN commercial.saved_payment_methods m ON m.id = a.renewal_method_id
LEFT JOIN commercial.checkout_acceptances c ON c.payment_attempt_id = COALESCE(m.created_from_payment_attempt_id, a.id)
LEFT JOIN commercial.legal_publications publication ON publication.id = c.publication_id
WHERE a.payment_id = ? AND a.status = 'succeeded'
SQL, [$receipt['payment_id']]);
        $receipt['seller'] = isset($merchant['seller']) ? json_decode($merchant['seller'], true, 8, JSON_THROW_ON_ERROR) : null;
        $receipt['test'] = isset($merchant['test_mode']) ? (bool) $merchant['test_mode'] : null;
        $receipt['items'] = $items;

        return $receipt;
    }

    /** @return array<string, mixed>|null */
    private function fiscalData(string $receiptId, string $type, int $amountMinor, string $currency): ?array
    {
        $data = $this->connection->fetchAssociative('SELECT registered_at, offset_minutes, storage_number, document_number, attribute, cashbox_receipt_id, tax_system_code FROM commercial.receipt_fiscal_data WHERE receipt_id = ?', [$receiptId]);
        if ($data === false) {
            return null;
        }
        $registered = null;
        if ($data['registered_at'] !== null) {
            $minutes = (int) $data['offset_minutes'];
            $offset = sprintf('%s%02d:%02d', $minutes < 0 ? '-' : '+', intdiv(abs($minutes), 60), abs($minutes) % 60);
            $registered = (new \DateTimeImmutable($data['registered_at']))->setTimezone(new \DateTimeZone($offset));
        }
        unset($data['offset_minutes']);
        $data['registered_at'] = $registered?->format(DATE_ATOM);
        $data['tax_system_code'] = $data['tax_system_code'] === null ? null : (int) $data['tax_system_code'];
        $data['qr'] = null;
        if ($currency === 'RUB' && $registered !== null && $data['storage_number'] !== null && $data['document_number'] !== null && $data['attribute'] !== null) {
            $data['qr'] = sprintf('t=%s&s=%d.%02d&fn=%s&i=%s&fp=%s&n=%d',
                $registered->format('Ymd\THi'), intdiv($amountMinor, 100), $amountMinor % 100,
                $data['storage_number'], $data['document_number'], $data['attribute'], $type === 'payment' ? 1 : 2);
        }

        return $data;
    }
}
