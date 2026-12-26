<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Analytics\Site\GoogleAnalytics;
use ControlPlane\Analytics\Site\ReportTransport;
use ControlPlane\Analytics\Site\SiteAnalyticsSettings;
use ControlPlane\Analytics\Site\SiteMetrics;
use ControlPlane\Analytics\Site\YandexMetrica;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Legal\LegalPublications;
use ControlPlane\Privacy\ControlPrivacyOperator;
use ControlPlane\Privacy\ControlProviderEgressPolicy;
use ControlPlane\Shared\Application\IntegrationSettings;
use ControlPlane\Shared\Security\IntegrationVault;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class SiteAnalyticsSettingsTest extends DatabaseTestCase
{
    private SiteAnalyticsSettings $settings;
    private ControlUserPrincipal $operator;
    private MockHttpClient $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->integrationOperator('analytics');
        $this->http = new MockHttpClient(static fn (): MockResponse => new MockResponse('{"data":[],"totals":[0,0,0]}'));
        $transport = new ReportTransport($this->http);
        $policy = new ControlProviderEgressPolicy(['yandex_metrica' => [
            'status' => 'allowed', 'country' => 'RU', 'evidence_reference' => 'urn:test:statistics',
            'purposes' => ['site_analytics', 'analytics_report'],
            'data_categories' => ['public_page', 'browser_identifier', 'network_metadata', 'counter_reference'],
        ]]);
        $registry = new SiteMetrics([new YandexMetrica($transport), new GoogleAnalytics($transport)], $policy);
        $this->settings = new SiteAnalyticsSettings($this->connection, $registry,
            new IntegrationSettings($this->connection, $this->authSecurityService(), new ControlPrivacyOperator($this->connection)),
            new IntegrationVault($this->connection, 'test-integration-secret-for-analytics-only'), new LegalPublications($this->connection));
    }

    /** @return array<string,mixed> */
    private function input(): array
    {
        return [
            'enabled' => true, 'revision' => 0, 'counter_id' => '1234567',
            'seller' => ['name' => 'Тестовый оператор', 'inn' => '9876543210', 'ogrn' => '9876543210127',
                'email' => 'analytics@example.test', 'address' => 'Тестовый адрес', 'website' => 'https://platform.example', 'phone' => '+70000000000'],
        ];
    }

    public function testIndependentCountersAndPrivateReadOnlyReports(): void
    {
        $data = $this->input();
        $data['report_key'] = 'fixture-oauth-token';
        $key = $this->uuid();
        $saved = $this->settings->update($this->operator, 'yandex_metrica', $data, $key, $this->uuid());
        self::assertSame($saved, $this->settings->update($this->operator, 'yandex_metrica', $data, $key, $this->uuid()));
        self::assertTrue($saved['report_enabled']);
        self::assertSame(3, $this->http->getRequestsCount());
        $settings = array_column($this->settings->list($this->operator), null, 'provider');
        self::assertEquals($saved['seller'], $settings['google_analytics']['seller']);
        self::assertNull($settings['google_analytics']['publication_id']);
        self::assertFalse($settings['google_analytics']['enabled']);
        $public = $this->settings->publicCounters();
        self::assertCount(1, $public);
        self::assertSame('https://platform.example', $public[0]['website']);
        self::assertArrayNotHasKey('report_key', $public[0]);
        self::assertStringNotContainsString('fixture-oauth-token', json_encode([$public, $saved], JSON_THROW_ON_ERROR));
        $report = $this->settings->report($this->operator, 'yandex_metrica', 7);
        self::assertSame(6, $this->http->getRequestsCount());
        self::assertSame(6, (new \DateTimeImmutable($report['from']))->diff(new \DateTimeImmutable($report['until']))->days);
        self::assertSame(['visits' => 0, 'users' => 0, 'pageviews' => 0], $report['totals']);
        $data = $this->input();
        $data['revision'] = 1;
        $data['clear_report_key'] = true;
        $updated = $this->settings->update($this->operator, 'yandex_metrica', $data, $this->uuid(), $this->uuid());
        self::assertFalse($updated['report_enabled']);
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.integration_secrets WHERE scope='analytics.yandex_metrica'"));
        self::assertCount(1, $this->settings->publicCounters());
        $this->settings->update($this->operator, 'yandex_metrica', ['revision' => 2, 'enabled' => false], $this->uuid(), $this->uuid());
        self::assertSame([], $this->settings->publicCounters());
    }

    public function testConsentIsBoundToRevisionAndCannotBeReactivatedAfterWithdrawal(): void
    {
        $config = $this->settings->update($this->operator, 'yandex_metrica', $this->input(), $this->uuid(), $this->uuid());
        $id = $this->uuid();
        $consent = ['id' => $id, 'revision' => 1, 'provider' => 'yandex_metrica', 'publication_id' => $config['publication_id']];
        $expires = $this->settings->consent($consent);
        self::assertSame($expires, $this->settings->consent($consent));
        self::assertGreaterThan(time(), strtotime($expires));
        self::assertSame(hash('sha256', $id), $this->connection->fetchOne('SELECT consent_hash FROM commercial.site_analytics_consents'));
        $this->settings->withdraw($id);
        $this->settings->withdraw($id);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.site_analytics_consents WHERE withdrawn_at IS NOT NULL'));
        try {
            $this->settings->consent($consent);
            self::fail('Withdrawn consent was reactivated.');
        } catch (\DomainException) {
            self::assertSame(0, $this->http->getRequestsCount());
        }
        $this->settings->update($this->operator, 'yandex_metrica', ['enabled' => false, 'revision' => 1], $this->uuid(), $this->uuid());
        $consent['id'] = $this->uuid();
        $this->expectException(\DomainException::class);
        $this->settings->consent($consent);
    }

    public function testDisallowedCrossBorderAnalyticsNeverReachesProvider(): void
    {
        $data = $this->input();
        $data['counter_id'] = 'G-1234567';
        $data['property_id'] = '987';
        $data['report_key'] = 'fixture-access-token';
        try {
            $this->settings->update($this->operator, 'google_analytics', $data, $this->uuid(), $this->uuid());
            self::fail('Unapproved provider was enabled.');
        } catch (\DomainException) {
            self::assertSame(0, $this->http->getRequestsCount());
            self::assertSame([], $this->settings->publicCounters());
        }
    }

    public function testFinanceGrantDoesNotAuthorizePrivacySettings(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->settings->list($this->integrationOperator('payment'));
    }
}
