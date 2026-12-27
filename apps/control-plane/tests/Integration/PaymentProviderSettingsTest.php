<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Identity\Application\AuthFailure;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Legal\LegalPublications;
use ControlPlane\Payment\Application\PaymentProviderSettings;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\PaymentProviderRegistry;
use ControlPlane\Payment\Provider\ProviderAccountLocator;
use ControlPlane\Payment\Provider\ProviderPayment;
use ControlPlane\Payment\Provider\ProviderPaymentMethod;
use ControlPlane\Payment\Provider\StoredPaymentProviderSecretResolver;
use ControlPlane\Payment\Provider\YooKassa\EnvPaymentProviderSecretResolver;
use ControlPlane\Payment\Provider\YooKassa\YooKassaApi;
use ControlPlane\Payment\Provider\YooKassa\YooKassaGateway;
use ControlPlane\Payment\Provider\YooKassa\YooKassaProvider;
use ControlPlane\Payment\Provider\YooKassa\YooKassaReceiptGateway;
use ControlPlane\Payment\Provider\YooKassa\YooKassaRefundGateway;
use ControlPlane\Privacy\ControlPrivacyOperator;
use ControlPlane\Privacy\ControlProviderEgressPolicy;
use ControlPlane\Shared\Application\IntegrationSettings;
use ControlPlane\Shared\Security\IntegrationVault;
use ControlPlane\Tests\Support\FakePaymentProviderGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class PaymentProviderSettingsTest extends PaymentTestCase
{
    private const KEY = 'test_shop_secret_for_fixture';
    private const ROOT = 'synthetic-application-key-only-for-tests';
    private PaymentProviderSettings $settings;
    private IntegrationVault $vault;
    private ProviderAccountLocator $accounts;
    private StoredPaymentProviderSecretResolver $resolver;
    private PaymentProviderRegistry $providers;
    private ControlUserPrincipal $operator;
    private LegalPublications $publications;
    private MockHttpClient $http;
    /** @var array<string, mixed> */
    private array $me = [
        'account_id' => '100500', 'test' => true, 'status' => 'enabled', 'itn' => '9876543210',
        'payment_methods' => ['bank_card', 'sbp', 'yoo_money'], 'fiscalization' => ['provider' => 'atol', 'enabled' => true],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->integrationOperator('payment');
        $this->accounts = new ProviderAccountLocator($this->connection);
        $this->publications = new LegalPublications($this->connection);
        $this->vault = new IntegrationVault($this->connection, self::ROOT);
        $this->resolver = new StoredPaymentProviderSecretResolver($this->vault, new EnvPaymentProviderSecretResolver());
        $this->http = new MockHttpClient(function (string $method, string $url, array $opts): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://api.yookassa.ru/v3/me', $url);
            self::assertSame(0, $opts['max_redirects']);
            self::assertStringStartsWith('Authorization: Basic ', $opts['normalized_headers']['authorization'][0]);
            if ($opts['normalized_headers']['authorization'][0] === 'Authorization: Basic ' . base64_encode('100500:bad_fixture_credential')) {
                return new MockResponse('{"error":"private merchant information"}', ['http_code' => 401]);
            }
            return new MockResponse(json_encode($this->me, JSON_THROW_ON_ERROR));
        });
        $policy = new ControlProviderEgressPolicy(['yookassa' => [
            'status' => 'allowed', 'country' => 'RU', 'evidence_reference' => 'urn:test:merchant',
            'purposes' => ['payment', 'refund', 'fiscal_receipt'],
            'data_categories' => ['payment_reference', 'billing_contact', 'fiscal_details'],
        ]]);
        $api = new YooKassaApi($this->http, $this->resolver, $policy);
        $provider = new YooKassaProvider($api, new YooKassaGateway($api, 'https://platform.example/payments/return'), new YooKassaRefundGateway($api), new YooKassaReceiptGateway($api));
        $this->providers = new PaymentProviderRegistry([$provider]);
        $settings = new IntegrationSettings($this->connection, $this->authSecurityService(), new ControlPrivacyOperator($this->connection));
        $this->settings = new PaymentProviderSettings($this->connection, $this->providers, $settings, $this->vault, $this->publications);
    }

    /** @return array<string, mixed> */
    private function settingsInput(): array
    {
        return [
            'revision' => 0, 'enabled' => true, 'shop_id' => '100500', 'test' => true, 'secret_key' => self::KEY,
            'vat_code' => 11, 'tax_system_code' => 1, 'payment_subject' => 'service',
            'seller' => ['name' => 'Продавец для теста', 'inn' => '9876543210', 'ogrn' => '9876543210127',
                'address' => 'Тестовый адрес', 'email' => 'merchant@example.test', 'phone' => '+70000000000', 'website' => 'https://platform.example'],
        ];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function save(array $data, ?string $key = null): array
    {
        return $this->settings->update($this->operator, 'yookassa', $data, $key ?? $this->uuid(), $this->uuid());
    }

    public function testMerchantDocumentsCanBePublishedBeforeConnectingTheShop(): void
    {
        // Concurrent settlement fixtures commit their own shops before this test.
        // Compare the entire table within this test transaction, including all pre-existing rows.
        $shops = 'SELECT id, revision, status, updated_at FROM commercial.payment_provider_accounts ORDER BY id';
        $initialShops = $this->connection->fetchAllAssociative($shops);
        $input = $this->settingsInput();
        $draft = ['action' => 'publish_documents', 'revision' => 0, 'publication_id' => null, 'seller' => $input['seller']];
        $key = $this->uuid();
        $result = $this->save($draft, $key);
        self::assertFalse($result['enabled']);
        self::assertFalse($result['has_key']);
        self::assertSame(0, $result['revision']);
        self::assertSame($result, $this->save($draft, $key));
        self::assertSame($result['publication_id'], $this->publications->current()[0]['id']);
        self::assertSame($result, $this->settings->list($this->operator)[0]);
        self::assertSame(0, $this->http->getRequestsCount());
        self::assertSame($initialShops, $this->connection->fetchAllAssociative($shops));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.integration_secrets'));
        try {
            $this->save($draft);
            self::fail('An obsolete version was accepted.');
        } catch (\DomainException) {
            self::assertCount(1, $this->publications->current());
        }
        $draft['publication_id'] = $result['publication_id'];
        $draft['seller']['address'] = 'Новый адрес';
        $updated = $this->save($draft);
        self::assertNotSame($result['publication_id'], $updated['publication_id']);
        self::assertSame('Новый адрес', $updated['seller']['address']);
        self::assertSame($result['seller'], $this->publications->get($result['publication_id'], 'ru')['seller']);
        $input['seller'] = $draft['seller'];
        $connected = $this->save($input);
        self::assertTrue($connected['enabled']);
        self::assertSame($updated['publication_id'], $connected['publication_id']);
        self::assertSame(1, $this->http->getRequestsCount());
        $draft['revision'] = 1;
        $draft['publication_id'] = $updated['publication_id'];
        $this->expectException(\DomainException::class);
        $this->save($draft);
    }

    public function testVerificationPublishesDocumentsAndRotatesOnlyTheStoredKey(): void
    {
        $before = $this->settings->list($this->operator)[0];
        self::assertFalse($before['enabled']);
        self::assertFalse($before['has_key']);
        $key = $this->uuid();
        $saved = $this->save($this->settingsInput(), $key);
        self::assertSame($saved, $this->save($this->settingsInput(), $key));
        self::assertSame(1, $this->http->getRequestsCount());
        self::assertSame(1, $saved['revision']);
        self::assertTrue($saved['enabled']);
        self::assertTrue($saved['has_key']);
        self::assertSame(['bank_card', 'sbp'], $saved['methods']);
        self::assertStringNotContainsString(self::KEY, json_encode($saved, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('vault:', json_encode($saved, JSON_THROW_ON_ERROR));
        $account = $this->accounts->active('yookassa');
        self::assertSame(self::KEY, $this->resolver->resolve($account));
        self::assertSame(1, $account->taxSystemCode);
        self::assertSame($saved['publication_id'], $account->publicationId);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.audit_events WHERE action='payment.settings_updated'"));
        $ciphertext = $this->connection->fetchOne("SELECT ciphertext FROM commercial.integration_secrets WHERE scope='payment.yookassa'");
        self::assertIsString($ciphertext);
        self::assertStringNotContainsString(self::KEY, $ciphertext);
        self::assertStringNotContainsString(self::KEY, (string) base64_decode($ciphertext, true));
        self::assertSame([['code' => 'bank_card', 'can_save' => true], ['code' => 'sbp', 'can_save' => false]], $this->accounts->checkoutOptions($this->providers)[0]['methods']);
        self::assertSame('RUB', $this->accounts->checkoutOptions($this->providers)[0]['currency']);
        foreach (['ru', 'en'] as $locale) {
            $publication = $this->publications->get($saved['publication_id'], $locale);
            self::assertEqualsCanonicalizing(['offer', 'refunds', 'recurring', 'privacy', 'cookies', 'consent'], array_keys($publication['documents']));
            self::assertStringContainsString('merchant@example.test', json_encode($publication, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('{{', json_encode($publication, JSON_THROW_ON_ERROR));
            self::assertArrayNotHasKey('published_by', $publication);
        }
        $data = $this->settingsInput();
        $data['revision'] = 1;
        unset($data['secret_key']);
        self::assertSame(2, $this->save($data)['revision']);
        self::assertSame(self::KEY, $this->resolver->resolve($account));
        $data['revision'] = 2;
        $data['secret_key'] = 'test_fixture_rotated_key';
        self::assertSame($saved['publication_id'], $this->save($data)['publication_id']);
        self::assertSame('test_fixture_rotated_key', $this->resolver->resolve($account));
        self::assertNotSame($ciphertext, $this->connection->fetchOne("SELECT ciphertext FROM commercial.integration_secrets WHERE scope='payment.yookassa'"));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.legal_publications'));
        self::assertFalse($this->save(['revision' => 3, 'enabled' => false])['enabled']);
        self::assertSame([], $this->accounts->checkoutOptions($this->providers));
        self::assertSame('test_fixture_rotated_key', $this->resolver->resolve($this->accounts->byId($account->id)));
    }

    public function testBadKeyDoesNotReplaceVerifiedCredentialsOrPublishNewTerms(): void
    {
        $saved = $this->save($this->settingsInput());
        $data = $this->settingsInput();
        $data['revision'] = 1;
        $data['secret_key'] = 'bad_fixture_credential';
        $data['seller']['name'] = 'Другая редакция';
        try {
            $this->save($data);
            self::fail('Invalid credentials were accepted.');
        } catch (PaymentProviderException $error) {
            self::assertSame('provider_authentication_failed', $error->errorCode);
            self::assertStringNotContainsString('merchant information', $error->getMessage());
        }
        self::assertSame($saved, $this->settings->list($this->operator)[0]);
        self::assertSame(self::KEY, $this->resolver->resolve($this->accounts->active('yookassa')));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.legal_publications'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function mismatchedShop(): iterable
    {
        yield 'shop id' => [['account_id' => '999']];
        yield 'disabled' => [['status' => 'disabled']];
        yield 'live key' => [['test' => false]];
        yield 'taxpayer' => [['itn' => '1111111111']];
        yield 'cash register' => [['fiscalization' => ['enabled' => false, 'provider' => 'atol']]];
        yield 'unsupported method' => [['payment_methods' => ['yoo_money']]];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('mismatchedShop')]
    public function testRejectsShopMismatchBeforeAnyWrites(array $changes): void
    {
        $this->me = array_replace($this->me, $changes);
        try {
            $this->save($this->settingsInput());
            self::fail('Invalid shop was accepted.');
        } catch (\DomainException) {
            self::assertSame([], $this->publications->current());
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.integration_secrets'));
            self::assertFalse($this->settings->list($this->operator)[0]['enabled']);
        }
    }

    public function testDeniedCredentialsAndChangesAreRejectedBeforeEgress(): void
    {
        $data = $this->settingsInput();
        $key = $this->uuid();
        $this->save($data, $key);
        foreach ([[$key, ['secret_key' => 'changed_fixture_key']], [$this->uuid(), ['revision' => 0]]] as [$id, $changes]) {
            try {
                $this->save(array_replace($data, $changes), $id);
                self::fail('Stale settings were accepted.');
            } catch (\DomainException) {
                self::assertSame(1, $this->http->getRequestsCount());
            }
        }
        $this->connection->executeStatement('UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id=?', [$this->operator->id()]);
        $this->expectException(AccessDeniedException::class);
        $this->save($data, $key);
    }

    public function testRevokedSessionCannotReadOrChangeSettings(): void
    {
        $this->connection->executeStatement("UPDATE commercial.control_sessions SET revoked_at=now(), revoke_reason='logout' WHERE id=?", [$this->operator->sessionId()]);
        $this->expectException(AccessDeniedException::class);
        $this->settings->list($this->operator);
    }

    public function testOperatorWithoutRecentMfaCannotConfigure(): void
    {
        $this->operator = new ControlUserPrincipal($this->operator->id(), 'operator@example.test', '!');
        $this->expectException(AuthFailure::class);
        $this->save($this->settingsInput());
    }

    public function testCiphertextIsBoundToTheShopProviderAndKey(): void
    {
        $this->save($this->settingsInput());
        $account = $this->accounts->active('yookassa');
        $other = new IntegrationVault($this->connection, 'different-synthetic-key-for-test-only');
        foreach ([
            fn () => $this->vault->resolve($account->secretRef, 'analytics.yandex', '100500'),
            fn () => $this->vault->resolve($account->secretRef, 'payment.yookassa', 'other'),
            fn () => $other->resolve($account->secretRef, 'payment.yookassa', '100500'),
        ] as $read) {
            try {
                $read();
                self::fail('Secret was available outside its scope.');
            } catch (\DomainException) {
                self::addToAssertionCount(1);
            }
        }
        $this->connection->executeStatement("UPDATE commercial.integration_secrets SET ciphertext = repeat('A', 80) WHERE scope='payment.yookassa'");
        $this->expectException(\DomainException::class);
        $this->resolver->resolve($account);
    }

    public function testCheckoutPinsTermsAndRequiresSeparateRecurringInstruction(): void
    {
        $version = $this->save($this->settingsInput())['publication_id'];
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('merchant-terms');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'terms-payment', $this->uuid());
        $gateway = new FakePaymentProviderGateway();
        $checkout = $this->yooKassaCheckout($gateway);
        foreach ([[null, null], [$version, null], [$this->uuid(), null]] as [$offer, $recurring]) {
            try {
                $checkout->start($owner, $account, $payment['id'], 'yookassa', 'bank_card', true, $this->uuid(), $this->uuid(), $offer, $recurring);
                self::fail('A missing or stale consent was accepted.');
            } catch (\DomainException) {
                self::assertCount(0, $gateway->createCalls);
            }
        }
        $key = $this->uuid();
        $result = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'bank_card', true, $key, $this->uuid(), $version, $version);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.checkout_acceptances WHERE publication_id=? AND control_user_id=? AND recurring_accepted_at IS NOT NULL', [$version, $owner]));
        $this->save(['enabled' => false, 'revision' => 1]);
        $replay = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'bank_card', true, $this->uuid(), $this->uuid(), $version, $version);
        self::assertSame($result['attempt_id'], $replay['attempt_id']);
        self::assertCount(1, $gateway->createCalls);
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement('DELETE FROM commercial.checkout_acceptances WHERE payment_attempt_id=?', [$result['attempt_id']]));
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement("UPDATE commercial.legal_publications SET seller='{}' WHERE id=?", [$version]));
    }

    public function testResumePinsSavingInstructionToItsOriginalMemberAndMerchant(): void
    {
        $version = $this->save($this->settingsInput())['publication_id'];
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('resume-terms');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'resume-terms-pay', $this->uuid());
        $other = $this->user();
        $this->connection->executeStatement("INSERT INTO commercial.commercial_account_memberships (control_user_id, commercial_account_id, role) VALUES (?, ?, 'billing')", [$other, $account]);
        $gateway = new FakePaymentProviderGateway();
        $gateway->createFailure = PaymentProviderException::uncertain();
        $checkout = $this->yooKassaCheckout($gateway);
        try {
            $checkout->start($owner, $account, $payment['id'], 'yookassa', 'bank_card', true, $this->uuid(), $this->uuid(), $version, $version);
            self::fail('Expected a lost provider response.');
        } catch (PaymentProviderException $exception) {
            self::assertTrue($exception->retryable);
        }
        $attempt = $this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0];
        self::assertIsString($attempt['resume_until']);
        foreach ([$other, $owner] as $user) {
            if ($user === $owner) {
                $this->save(['enabled' => false, 'revision' => 1]);
            }
            self::assertNull($this->paymentReader()->get($user, $account, $payment['id'])['attempts'][0]['resume_until']);
            try {
                $checkout->resume($user, $account, $payment['id'], $attempt['id'], $this->uuid());
                self::fail('Another member or a disabled shop cannot resume a card instruction.');
            } catch (\DomainException) {
                self::assertCount(1, $gateway->createCalls);
            }
        }
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.checkout_acceptances WHERE payment_attempt_id=? AND control_user_id=? AND recurring_accepted_at IS NOT NULL', [$attempt['id'], $owner]));
    }

    public function testUnexpectedSavedCardIsIgnoredWithoutOptIn(): void
    {
        $version = $this->save($this->settingsInput())['publication_id'];
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('unexpected-saved-card');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'no-consent', $this->uuid());
        $gateway = new FakePaymentProviderGateway();
        $result = $this->yooKassaCheckout($gateway)->start($owner, $account, $payment['id'], 'yookassa', 'bank_card', false, $this->uuid(), $this->uuid(), $version);
        $provider = $this->accounts->active('yookassa');
        $reference = $this->connection->fetchOne('SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$result['attempt_id']]);
        $this->authoritativeProcessor()->process($provider, new ProviderPayment($reference, 'succeeded', true, 1000, 'RUB',
            ['payment_id' => $payment['id'], 'attempt_id' => $result['attempt_id'], 'invoice_id' => $invoice['id']],
            null, new \DateTimeImmutable(), new ProviderPaymentMethod('unexpected-card', 'bank_card', true)), $this->uuid());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.saved_payment_methods WHERE commercial_account_id=?', [$account]));
        $receipt = (new \ControlPlane\Fiscalization\Application\GetReceipt($this->connection, new \ControlPlane\Account\Authorization\AccountAuthorization($this->connection)))->get($owner, $account, $payment['id']);
        self::assertSame('9876543210', $receipt['seller']['inn']);
        self::assertTrue($receipt['test']);
    }
}
