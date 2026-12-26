<?php

declare(strict_types=1);

namespace ControlPlane\Analytics\Site;

use ControlPlane\Privacy\ControlProviderEgressPolicy;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class SiteMetrics
{
    /** @var array<string, SiteMetricProvider> */
    private array $providers = [];

    /** @param iterable<SiteMetricProvider> $providers */
    public function __construct(
        #[AutowireIterator('control.site_metric')] iterable $providers,
        private readonly ControlProviderEgressPolicy $egress,
    ) {
        foreach ($providers as $provider) {
            $code = $provider->code();
            if (isset($this->providers[$code]) || !preg_match('/\A[a-z][a-z0-9_]{0,23}\z/D', $code)) {
                throw new \LogicException('Duplicate or invalid statistics provider.');
            }
            $this->providers[$code] = $provider;
        }
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_keys($this->providers);
    }

    public function provider(string $code): SiteMetricProvider
    {
        return $this->providers[$code] ?? throw new \DomainException('Statistics provider unavailable.');
    }

    public function checkCollection(string $code): void
    {
        $this->provider($code);
        $this->egress->assertAllowed($code, 'site_analytics', ['public_page', 'browser_identifier', 'network_metadata']);
    }

    public function checkReports(string $code): void
    {
        $this->egress->assertAllowed($code, 'analytics_report', ['counter_reference']);
    }
}
