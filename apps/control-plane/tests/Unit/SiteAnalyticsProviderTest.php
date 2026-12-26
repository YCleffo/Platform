<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Unit;

use ControlPlane\Analytics\Site\GoogleAnalytics;
use ControlPlane\Analytics\Site\ReportTransport;
use ControlPlane\Analytics\Site\YandexMetrica;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SiteAnalyticsProviderTest extends TestCase
{
    public function testYandexReportsUseReadOnlyTokenAndDistinctUserTotal(): void
    {
        $client = new MockHttpClient(static function (string $method, string $url, array $opts): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('api-metrika.yandex.net', parse_url($url, PHP_URL_HOST));
            self::assertContains('Authorization: OAuth fixture-token-123', $opts['normalized_headers']['authorization']);
            self::assertStringNotContainsString('fixture-token', $url);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame('123456', $query['ids']);
            self::assertSame('2026-12-01', $query['date1']);
            self::assertSame('2026-12-07', $query['date2']);
            self::assertSame('ym:s:visits,ym:s:users,ym:s:pageviews', $query['metrics']);
            $names = match ($query['dimensions']) {
                'ym:s:date' => ['2026-12-01', '2026-12-02'],
                'ym:s:lastSignTrafficSource' => ['organic'],
                'ym:s:startURLPath' => ['/plans?contact=private', '/cabinet/session', '/plans/basic'],
                default => self::fail('Unexpected Metrica dimension.'),
            };
            $rows = array_map(static fn (string $value): array => ['dimensions' => [['name' => $value]], 'metrics' => [3, 2, 6]], $names);
            return new MockResponse(json_encode(['totals' => [6, 2, 12], 'data' => $rows], JSON_THROW_ON_ERROR));
        });
        $report = (new YandexMetrica(new ReportTransport($client)))->report('123456', null, 'fixture-token-123', '2026-12-01', '2026-12-07');
        self::assertSame(3, $client->getRequestsCount());
        self::assertSame(['visits' => 6, 'users' => 2, 'pageviews' => 12], $report['totals']);
        self::assertCount(2, $report['timeline']);
        self::assertSame('organic', $report['sources'][0]['label']);
        self::assertSame(['/plans', '/plans/basic'], array_column($report['pages'], 'label'));
        self::assertStringNotContainsString('private', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function testGoogleReportAuthenticatesWithServiceAccountAndNormalizesDimensions(): void
    {
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($private);
        self::assertTrue(openssl_pkey_export($private, $pem));
        $account = json_encode(['type' => 'service_account', 'client_email' => 'fixture@test.iam.gserviceaccount.com', 'private_key' => $pem], JSON_THROW_ON_ERROR);
        $client = new MockHttpClient(static function (string $method, string $url, array $opts): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame(0, $opts['max_redirects']);
            if ($url === 'https://oauth2.googleapis.com/token') {
                parse_str($opts['body'], $body);
                self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $body['grant_type']);
                self::assertIsString($body['assertion']);
                $parts = explode('.', $body['assertion']);
                self::assertCount(3, $parts);
                $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true, 8, JSON_THROW_ON_ERROR);
                self::assertSame('https://www.googleapis.com/auth/analytics.readonly', $claims['scope']);
                self::assertSame(300, $claims['exp'] - $claims['iat']);
                self::assertSame($url, $claims['aud']);
                return new MockResponse('{"access_token":"synthetic-token","token_type":"Bearer"}');
            }
            self::assertSame('https://analyticsdata.googleapis.com/v1beta/properties/1234:runReport', $url);
            self::assertContains('Authorization: Bearer synthetic-token', $opts['normalized_headers']['authorization']);
            $body = json_decode($opts['body'], true, 8, JSON_THROW_ON_ERROR);
            self::assertSame(['sessions', 'totalUsers', 'screenPageViews'], array_column($body['metrics'], 'name'));
            self::assertSame(['TOTAL'], $body['metricAggregations']);
            $label = match ($body['dimensions'][0]['name']) {
                'date' => '20261201', 'sessionDefaultChannelGroup' => 'Direct', 'pagePath' => '/plans',
                default => self::fail('Unexpected GA4 dimension.'),
            };
            $metrics = [['value' => '5'], ['value' => '2'], ['value' => '9']];
            return new MockResponse(json_encode(['rows' => [['dimensionValues' => [['value' => $label]], 'metricValues' => $metrics]], 'totals' => [['metricValues' => $metrics]]], JSON_THROW_ON_ERROR));
        });
        $report = (new GoogleAnalytics(new ReportTransport($client)))->report('G-1234567', '1234', $account, '2026-12-01', '2026-12-07');
        self::assertSame(4, $client->getRequestsCount());
        self::assertSame('2026-12-01', $report['timeline'][0]['label']);
        self::assertSame('Direct', $report['sources'][0]['label']);
        self::assertSame('/plans', $report['pages'][0]['label']);
        self::assertSame(['visits' => 5, 'users' => 2, 'pageviews' => 9], $report['totals']);
    }

    /** @return iterable<string, array{int, string, int}> */
    public static function errors(): iterable
    {
        yield 'bad credentials' => [403, '{"message":"secret"}', 403];
        yield 'quota' => [429, '{"message":"secret"}', 503];
        yield 'redirect' => [302, '{}', 503];
        yield 'malformed' => [200, '{"data":[],"totals":[-1,2,3]}', 503];
        yield 'invalid JSON' => [200, 'secret', 503];
    }

    #[DataProvider('errors')]
    public function testReportFailsClosedWithoutReturningProviderErrors(int $status, string $body, int $expected): void
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $status]));
        $adapter = new YandexMetrica(new ReportTransport($client));
        try {
            $adapter->report('123', null, 'fixture-token-123', '2026-12-01', '2026-12-07');
            self::fail('Invalid provider response.');
        } catch (HttpException $error) {
            self::assertSame($expected, $error->getStatusCode());
            self::assertStringNotContainsString('secret', $error->getMessage());
        }
    }

    public function testCounterIdsCannotSupplyAnEndpointOrScript(): void
    {
        $client = new MockHttpClient();
        $transport = new ReportTransport($client);
        foreach ([
            fn () => (new YandexMetrica($transport))->validate('123&other=1', null),
            fn () => (new GoogleAnalytics($transport))->validate('G-1234567', '123/../456'),
            fn () => (new GoogleAnalytics($transport))->validate('https://example.test/script', '12'),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('Invalid counter was accepted.');
            } catch (\InvalidArgumentException) {
                self::assertSame(0, $client->getRequestsCount());
            }
        }
    }
}
