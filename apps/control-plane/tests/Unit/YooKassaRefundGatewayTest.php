<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Unit;

use ControlPlane\Privacy\ControlProviderEgressPolicy;

use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\RefundProviderRequest;
use ControlPlane\Payment\Provider\YooKassa\EnvPaymentProviderSecretResolver;
use ControlPlane\Payment\Provider\YooKassa\YooKassaApi;
use ControlPlane\Payment\Provider\YooKassa\YooKassaRefundGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class YooKassaRefundGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('CONTROL_TEST_REFUND_SECRET=refund-secret');
    }

    protected function tearDown(): void
    {
        putenv('CONTROL_TEST_REFUND_SECRET');
    }

    public function testUsesStableIdempotenceAndStrictlyParsesAuthoritativeRefund(): void
    {
        $localId = '01999d9f-46be-7780-9820-a60123456789';
        $dispatches = 0;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($localId, &$dispatches): MockResponse {
            self::assertSame(1, $dispatches);
            self::assertSame('POST', $method);
            self::assertSame('https://api.yookassa.ru/v3/refunds', $url);
            self::assertContains('Idempotence-Key: stable-refund-key', $options['normalized_headers']['idempotence-key']);
            $body = json_decode((string) $options['body'], true, 16, JSON_THROW_ON_ERROR);
            self::assertSame('provider-payment', $body['payment_id']);
            self::assertSame(['value' => '10.00', 'currency' => 'RUB'], $body['amount']);

            return new MockResponse(json_encode(['id' => 'provider-refund', 'payment_id' => 'provider-payment', 'status' => 'succeeded', 'amount' => ['value' => '10.00', 'currency' => 'RUB'], 'description' => 'Refund ' . $localId, 'created_at' => '2026-09-27T10:00:00Z'], JSON_THROW_ON_ERROR));
        });
        $gateway = new YooKassaRefundGateway(new YooKassaApi($client, new EnvPaymentProviderSecretResolver(),
            new ControlProviderEgressPolicy(['yookassa' => [
                'status' => 'allowed', 'country' => 'RU', 'purposes' => ['refund'],
                'data_categories' => ['payment_reference', 'billing_contact'],
                'evidence_reference' => 'test-provider', 'notification_status' => 'not_required',
            ]])));
        $refund = $gateway->createRefund(new ProviderAccount('account', 'yookassa', 'shop', 'env:CONTROL_TEST_REFUND_SECRET'),
            new RefundProviderRequest('stable-refund-key', 'provider-payment', 1000, 'RUB', $localId),
            static function () use (&$dispatches): void { ++$dispatches; });

        self::assertSame('succeeded', $refund->status);
        self::assertSame($localId, $refund->localRefundId);
        self::assertSame(1000, $refund->amountMinor);
    }

    /** @return iterable<string,array{string,int,2?:int}> */
    public static function inconclusiveLists(): iterable
    {
        yield 'partial response' => ['{"type":"list","items":[]}', 206];
        yield 'object instead of list' => ['{"type":"list","items":{}}', 200];
        yield 'foreign payment' => ['{"type":"list","items":[{"id":"external","payment_id":"other"}]}', 200];
        yield 'invalid identifier' => ['{"type":"list","items":[{"id":"","payment_id":"payment"}]}', 200];
        yield 'invalid description' => ['{"type":"list","items":[{"id":"external","payment_id":"payment","description":42}]}', 200];
        yield 'empty cursor' => ['{"type":"list","items":[],"next_cursor":""}', 200];
        yield 'cursor cycle' => ['{"type":"list","items":[],"next_cursor":"repeated"}', 200, 2];
        yield 'page limit' => ['{"type":"list","items":[],"next_cursor":"page-{n}"}', 200, 10];
    }

    #[DataProvider('inconclusiveLists')]
    public function testInconclusiveSearchCannotCertifyMissingMarker(string $body, int $status, int $pages = 1): void
    {
        $account = new ProviderAccount('account', 'yookassa', 'shop', 'env:CONTROL_TEST_REFUND_SECRET');
        $request = new RefundProviderRequest('key', 'payment', 1000, 'RUB', '01999d9f-46be-7780-9820-a60123456789');
        $index = 0;
        $client = new MockHttpClient(static function () use ($body, $status, &$index): MockResponse {
            return new MockResponse(str_replace('{n}', (string) ++$index, $body), ['http_code' => $status]);
        });
        $gateway = new YooKassaRefundGateway(new YooKassaApi($client, new EnvPaymentProviderSecretResolver(),
            new ControlProviderEgressPolicy(['yookassa' => [
                'status' => 'allowed', 'country' => 'RU', 'purposes' => ['refund'],
                'data_categories' => ['payment_reference', 'billing_contact'], 'evidence_reference' => 'fixture',
            ]])));
        try {
            $gateway->findRefund($account, $request);
            self::fail('An incomplete lookup must not report that no marker was found.');
        } catch (\DomainException|\InvalidArgumentException) {
            self::assertSame($pages, $client->getRequestsCount());
        }
    }

    public function testRefundLookupRequiresUniqueLocalMarkerAcrossAllPages(): void
    {
        $id = '01999d9f-46be-7780-9820-a60123456789';
        $account = new ProviderAccount('account', 'yookassa', 'shop', 'env:CONTROL_TEST_REFUND_SECRET');
        $request = new RefundProviderRequest('key', 'payment', 1000, 'RUB', $id);
        $item = ['id' => 'first', 'payment_id' => 'payment', 'description' => 'Refund ' . $id];
        $client = new MockHttpClient(static function (string $method, string $url) use ($item): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('/v3/refunds', parse_url($url, PHP_URL_PATH));
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame('payment', $query['payment_id']);
            if (!isset($query['cursor'])) {
                return new MockResponse(json_encode(['type' => 'list', 'items' => [$item], 'next_cursor' => 'more'], JSON_THROW_ON_ERROR));
            }
            self::assertSame('more', $query['cursor']);
            return new MockResponse(json_encode(['type' => 'list', 'items' => [['id' => 'second'] + $item]], JSON_THROW_ON_ERROR));
        });
        $gateway = new YooKassaRefundGateway(new YooKassaApi($client, new EnvPaymentProviderSecretResolver(),
            new ControlProviderEgressPolicy(['yookassa' => [
                'status' => 'allowed', 'country' => 'RU', 'purposes' => ['refund'],
                'data_categories' => ['payment_reference', 'billing_contact'], 'evidence_reference' => 'fixture',
            ]])));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Several provider refunds');
        $gateway->findRefund($account, $request);
    }

    public function testClosureSearchIncludesEvenUnmarkedRefundsFromLaterPages(): void
    {
        $item = ['id' => 'unmarked', 'payment_id' => 'payment', 'status' => 'pending', 'amount' => ['value' => '10.00', 'currency' => 'RUB']];
        $client = new MockHttpClient([
            new MockResponse('{"type":"list","items":[],"next_cursor":"next"}'),
            new MockResponse(json_encode(['type' => 'list', 'items' => [$item]], JSON_THROW_ON_ERROR)),
        ]);
        $gateway = new YooKassaRefundGateway(new YooKassaApi($client, new EnvPaymentProviderSecretResolver(),
            new ControlProviderEgressPolicy(['yookassa' => [
                'status' => 'allowed', 'country' => 'RU', 'purposes' => ['refund'],
                'data_categories' => ['payment_reference', 'billing_contact'], 'evidence_reference' => 'fixture',
            ]])));
        $refunds = $gateway->listRefunds(new ProviderAccount('account', 'yookassa', 'shop', 'env:CONTROL_TEST_REFUND_SECRET'), 'payment');
        self::assertCount(1, $refunds);
        self::assertSame('unmarked', $refunds[0]->id);
        self::assertSame(1000, $refunds[0]->amountMinor);
        self::assertNull($refunds[0]->localRefundId);
        self::assertSame(2, $client->getRequestsCount());
    }
}
