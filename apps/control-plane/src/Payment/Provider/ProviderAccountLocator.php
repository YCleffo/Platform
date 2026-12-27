<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

use Doctrine\DBAL\Connection;

final readonly class ProviderAccountLocator
{
    public function __construct(private Connection $connection)
    {
    }

    public function active(string $provider): ProviderAccount
    {
        $rows = $this->connection->fetchAllAssociative("SELECT * FROM commercial.payment_provider_accounts WHERE provider_code = ? AND status = 'active' ORDER BY id LIMIT 2", [$provider]);
        if ($rows === []) {
            throw new \DomainException('Payment provider is not configured.');
        }
        if (count($rows) !== 1) {
            throw new \DomainException('Payment provider configuration is ambiguous.');
        }

        return self::fromRow($rows[0]);
    }

    public function byId(string $id): ProviderAccount
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM commercial.payment_provider_accounts WHERE id = ?', [$id]);
        if ($row === false) {
            throw new \DomainException('Payment provider account is unavailable.');
        }

        return self::fromRow($row);
    }

    /** @return list<array{provider:string, currency:string, methods:list<array{code:string,can_save:bool}>, publication_id:?string, test:bool}> */
    public function checkoutOptions(PaymentProviderRegistry $providers): array
    {
        $options = [];
        foreach ($providers->codes() as $code) {
            try {
                $account = $this->active($code);
                foreach ($providers->provider($code)->currencies() as $currency) {
                    $methods = [];
                    foreach ($providers->checkoutMethods($account, $currency) as $method => $canSave) {
                        $methods[] = ['code' => $method, 'can_save' => $canSave];
                    }
                    if ($methods !== []) {
                        $options[] = ['provider' => $code, 'currency' => $currency, 'methods' => $methods, 'publication_id' => $account->publicationId, 'test' => $account->testMode === true];
                    }
                }
            } catch (\DomainException) {
                // Ambiguous or unconfigured shops cannot offer a checkout.
                continue;
            }
        }

        return $options;
    }

    public function forNotification(string $provider, bool $refund, string $objectId): ProviderAccount
    {
        $source = $refund ? 'commercial.refunds' : 'commercial.payment_attempts';
        $reference = $refund ? 's.provider_refund_id' : 'COALESCE(s.provider_payment_id, s.observed_provider_payment_id)';
        $rows = $this->connection->fetchAllAssociative("SELECT a.* FROM commercial.payment_provider_accounts a
            JOIN $source s ON s.provider_account_id = a.id
            WHERE a.provider_code = ? AND $reference = ? LIMIT 2", [$provider, $objectId]);
        if (count($rows) > 1) {
            throw new \DomainException('Ambiguous provider object reference.');
        }

        return $rows === [] ? $this->active($provider) : self::fromRow($rows[0]);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): ProviderAccount
    {
        $id = $row['provider_account_id'] ?? $row['id'] ?? null;
        if (!is_string($id) || !is_string($row['provider_code'] ?? null)
            || !is_string($row['external_account_id'] ?? null) || !is_string($row['secret_ref'] ?? null)) {
            throw new \LogicException('Payment provider account configuration is incomplete.');
        }

        $vatCode = $row['receipt_vat_code'] ?? null;
        $methods = $row['enabled_methods'] ?? null;
        if (is_string($methods)) {
            $methods = json_decode($methods, true, 4, JSON_THROW_ON_ERROR);
        }
        if ($methods !== null && (!is_array($methods) || !array_is_list($methods) || array_filter($methods, 'is_string') !== $methods)) {
            throw new \LogicException('Invalid payment provider methods.');
        }

        return new ProviderAccount(
            $id,
            $row['provider_code'],
            $row['external_account_id'],
            $row['secret_ref'],
            is_string($row['receipt_mode'] ?? null) ? $row['receipt_mode'] : 'disabled',
            $vatCode === null ? null : (int) $vatCode,
            is_string($row['receipt_payment_subject'] ?? null) ? $row['receipt_payment_subject'] : null,
            is_string($row['receipt_payment_mode'] ?? null) ? $row['receipt_payment_mode'] : null,
            $methods,
            isset($row['tax_system_code']) ? (int) $row['tax_system_code'] : null,
            isset($row['legal_publication_id']) ? (string) $row['legal_publication_id'] : null,
            isset($row['test_mode']) ? (bool) $row['test_mode'] : null,
        );
    }
}
