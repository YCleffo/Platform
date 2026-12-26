<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Application;

use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Legal\LegalPublications;
use ControlPlane\Legal\Seller;
use ControlPlane\Payment\Provider\PaymentProviderRegistry;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Shared\Application\IntegrationSettings;
use ControlPlane\Shared\Security\IntegrationVault;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class PaymentProviderSettings
{
    public function __construct(
        private Connection $db,
        private PaymentProviderRegistry $providers,
        private IntegrationSettings $settings,
        private IntegrationVault $vault,
        private LegalPublications $publications,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(ControlUserPrincipal $actor): array
    {
        $this->settings->authorize($actor, 'payment');
        return array_map($this->read(...), $this->providers->codes());
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(ControlUserPrincipal $actor, string $code, #[\SensitiveParameter] array $data, string $key, string $correlation): array
    {
        $this->settings->update($actor, 'payment', $code, $key, $data, $correlation, function () use ($actor, $code, $data): string {
            $provider = $this->providers->provider($code);
            $current = $this->current($code, true);
            $revision = $data['revision'] ?? null;
            if (!is_int($revision)) {
                throw new \InvalidArgumentException('Invalid payment shop settings.');
            }
            if ($revision !== (int) ($current['revision'] ?? 0)) {
                throw new \DomainException('Payment settings have changed.');
            }
            if (($data['action'] ?? null) === 'publish_documents') {
                if (array_diff(array_keys($data), ['action', 'revision', 'seller', 'publication_id']) !== []
                    || !is_array($data['seller'] ?? null) || !array_key_exists('publication_id', $data)) {
                    throw new \InvalidArgumentException('Invalid merchant publication request.');
                }
                if ($current !== null || $data['publication_id'] !== ($this->publications->defaultPublication()['id'] ?? null)) {
                    throw new \DomainException('The shop or merchant publication has changed.');
                }
                return $this->publications->publish(Seller::from($data['seller']), $actor->id());
            }
            if (!is_bool($data['enabled'] ?? null)) {
                throw new \InvalidArgumentException('Invalid payment shop settings.');
            }
            if (!$data['enabled']) {
                if ($current === null || array_diff(array_keys($data), ['revision', 'enabled']) !== []) {
                    throw new \InvalidArgumentException('Invalid disable request.');
                }
                $this->db->executeStatement("UPDATE commercial.payment_provider_accounts SET status = 'disabled', revision = revision + 1, updated_at = now() WHERE id = ?", [$current['id']]);
                return $current['id'];
            }
            $allowed = ['shop_id', 'secret_key', 'enabled', 'test', 'revision', 'vat_code', 'tax_system_code', 'payment_subject', 'seller'];
            $shop = $data['shop_id'] ?? null;
            $secret = $data['secret_key'] ?? null;
            $vat = $data['vat_code'] ?? null;
            $tax = $data['tax_system_code'] ?? null;
            $subject = $data['payment_subject'] ?? null;
            $test = $data['test'] ?? null;
            if (array_diff(array_keys($data), $allowed) !== [] || !is_string($shop) || !preg_match('/\A[a-zA-Z0-9._-]{1,100}\z/D', $shop)
                || !is_int($vat) || !in_array($vat, [1, 2, 3, 5, 7, 8, 9, 10, 11, 12], true)
                || !is_int($tax) || !in_array($tax, [1, 2, 3, 5, 6], true)
                || !in_array($subject, ['service', 'property_right', 'intellectual_activity'], true)
                || !is_bool($test) || !is_array($data['seller'] ?? null)
                || ($secret !== null && (!is_string($secret) || !preg_match('/\A[!-~]{12,512}\z/D', $secret)))) {
                throw new \InvalidArgumentException('Invalid merchant configuration.');
            }
            $seller = Seller::from($data['seller']);
            $rows = $this->db->fetchAllAssociative('SELECT * FROM commercial.payment_provider_accounts WHERE provider_code=? AND external_account_id=? FOR UPDATE', [$code, $shop]);
            if (count($rows) > 1 || ($secret === null && ($current === null || $current['external_account_id'] !== $shop))) {
                throw new \DomainException('A shop key is required.');
            }
            $existing = $rows[0] ?? null;
            $account = new ProviderAccount($existing['id'] ?? '', $code, $shop, $existing['secret_ref'] ?? '', $code, $vat, $subject, 'full_payment', null, $tax);
            $info = $provider->inspect($account, $secret);
            if ($test !== $info->test || ($info->taxpayerNumber !== null && $info->taxpayerNumber !== $seller->profile['inn'])) {
                throw new \DomainException('The shop does not match the selected merchant or environment.');
            }
            $this->assertCompatible($existing, $account, $info->test, $seller);
            $publication = $this->publications->publish($seller, $actor->id());
            $ref = $secret === null ? $account->secretRef : $this->vault->store('payment.' . $code, $shop, $secret);
            $this->db->executeStatement("UPDATE commercial.payment_provider_accounts SET status='disabled', updated_at=now() WHERE provider_code=? AND status='active' AND external_account_id IS DISTINCT FROM ?", [$code, $shop]);
            $id = $existing['id'] ?? \Symfony\Component\Uid\Uuid::v7()->toRfc4122();
            $this->db->executeStatement(<<<'SQL'
INSERT INTO commercial.payment_provider_accounts
 (id, provider_code, external_account_id, secret_ref, receipt_mode, receipt_vat_code, receipt_payment_subject,
 receipt_payment_mode, tax_system_code, enabled_methods, test_mode, fiscal_provider, legal_publication_id, verified_at, revision, status)
VALUES (?, ?, ?, ?, ?, ?, ?, 'full_payment', ?, ?::jsonb, ?, ?, ?, now(), ?, 'active')
ON CONFLICT (id) DO UPDATE SET secret_ref = EXCLUDED.secret_ref, receipt_mode = EXCLUDED.receipt_mode, receipt_vat_code = EXCLUDED.receipt_vat_code,
 receipt_payment_subject = EXCLUDED.receipt_payment_subject, receipt_payment_mode = EXCLUDED.receipt_payment_mode, tax_system_code = EXCLUDED.tax_system_code,
 enabled_methods = EXCLUDED.enabled_methods, test_mode = EXCLUDED.test_mode, fiscal_provider = EXCLUDED.fiscal_provider,
 legal_publication_id = EXCLUDED.legal_publication_id, verified_at = now(), revision = EXCLUDED.revision, status = 'active', updated_at = now()
SQL, [$id, $code, $shop, $ref, $code, $vat, $subject, $tax, json_encode($info->methods, JSON_THROW_ON_ERROR), $test, $info->cashbox, $publication, $revision + 1], [9 => ParameterType::BOOLEAN]);
            return $id;
        });

        return $this->read($code);
    }

    /** @param array<string, mixed>|null $existing */
    private function assertCompatible(?array $existing, ProviderAccount $account, bool $test, Seller $seller): void
    {
        if ($existing === null || $this->db->fetchOne('SELECT 1 FROM commercial.payment_attempts WHERE provider_account_id = ? LIMIT 1', [$existing['id']]) === false) {
            return;
        }
        $original = $this->db->fetchOne("SELECT seller->>'inn' FROM commercial.legal_publications WHERE id = ?", [$existing['legal_publication_id']]);
        if (($existing['test_mode'] !== null && (bool) $existing['test_mode'] !== $test)
            || ($original !== false && $original !== $seller->profile['inn'])
            || (int) $existing['receipt_vat_code'] !== $account->receiptVatCode
            || $existing['receipt_payment_subject'] !== $account->receiptPaymentSubject
            || ($existing['tax_system_code'] !== null && (int) $existing['tax_system_code'] !== $account->taxSystemCode)) {
            throw new \DomainException('The fiscal policy of a used shop is immutable.');
        }
    }

    /** @return array<string, mixed>|null */
    private function current(string $code, bool $lock = false): ?array
    {
        $rows = $this->db->fetchAllAssociative("SELECT * FROM commercial.payment_provider_accounts WHERE provider_code = ? AND (status = 'active' OR verified_at IS NOT NULL) ORDER BY (status = 'active') DESC, revision DESC, updated_at DESC, id LIMIT 2" . ($lock ? ' FOR UPDATE' : ''), [$code]);
        if (isset($rows[1]) && $rows[1]['status'] === 'active') {
            throw new \DomainException('Ambiguous payment shop configuration.');
        }

        return $rows[0] ?? null;
    }

    /** @return array<string, mixed> */
    private function read(string $code): array
    {
        $record = $this->current($code);
        $publication = $record['legal_publication_id'] ?? null;
        $default = $publication === null ? $this->publications->defaultPublication() : null;
        $profile = $publication === null ? null : $this->db->fetchOne('SELECT seller FROM commercial.legal_publications WHERE id = ?', [$publication]);
        return [
            'provider' => $code, 'revision' => (int) ($record['revision'] ?? 0),
            'enabled' => ($record['status'] ?? null) === 'active',
            'shop_id' => $record['external_account_id'] ?? null,
            'has_key' => isset($record['secret_ref']),
            'verified_at' => isset($record['verified_at']) ? (new \DateTimeImmutable($record['verified_at']))->format(DATE_ATOM) : null,
            'test' => isset($record['test_mode']) ? (bool) $record['test_mode'] : null,
            'methods' => isset($record['enabled_methods']) ? json_decode($record['enabled_methods'], true, 4, JSON_THROW_ON_ERROR) : [],
            'vat_code' => isset($record['receipt_vat_code']) ? (int) $record['receipt_vat_code'] : null,
            'tax_system_code' => isset($record['tax_system_code']) ? (int) $record['tax_system_code'] : null,
            'payment_subject' => $record['receipt_payment_subject'] ?? null,
            'fiscal_provider' => $record['fiscal_provider'] ?? null,
            'publication_id' => $publication ?? ($record === null ? ($default['id'] ?? null) : null),
            'seller' => is_string($profile) ? json_decode($profile, true, 8, JSON_THROW_ON_ERROR) : ($default['seller'] ?? null),
        ];
    }
}
