<?php

declare(strict_types=1);

namespace ControlPlane\Analytics\Site;

use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Legal\LegalPublications;
use ControlPlane\Legal\Seller;
use ControlPlane\Shared\Application\IntegrationSettings;
use ControlPlane\Shared\Security\IntegrationVault;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class SiteAnalyticsSettings
{
    public function __construct(
        private Connection $db,
        private SiteMetrics $metrics,
        private IntegrationSettings $settings,
        private IntegrationVault $vault,
        private LegalPublications $publications,
    ) {
    }

    /** @return list<array<string,mixed>> */
    public function list(ControlUserPrincipal $actor): array
    {
        $this->settings->authorize($actor, 'analytics');
        return array_map($this->read(...), $this->metrics->codes());
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function update(ControlUserPrincipal $actor, string $code, #[\SensitiveParameter] array $input, string $key, string $correlation): array
    {
        $this->settings->update($actor, 'analytics', $code, $key, $input, $correlation, function () use ($actor, $code, $input): string {
            $provider = $this->metrics->provider($code);
            $record = $this->db->fetchAssociative('SELECT * FROM commercial.site_analytics_providers WHERE provider_code=? FOR UPDATE', [$code]);
            $revision = $input['revision'] ?? null;
            if (!is_int($revision) || !is_bool($input['enabled'] ?? null)) {
                throw new \InvalidArgumentException('Invalid analytics configuration.');
            }
            if ($revision !== (int) ($record['revision'] ?? 0)) {
                throw new \DomainException('Analytics settings have changed.');
            }
            if (!$input['enabled']) {
                if ($record === false || array_diff(array_keys($input), ['enabled', 'revision']) !== []) {
                    throw new \InvalidArgumentException('Invalid disable request.');
                }
                $this->db->executeStatement('UPDATE commercial.site_analytics_providers SET enabled=false, revision=revision+1, updated_at=now() WHERE provider_code=?', [$code]);
                return $code;
            }
            $counter = $input['counter_id'] ?? null;
            $property = $input['property_id'] ?? null;
            $secret = $input['report_key'] ?? null;
            $forget = $input['clear_report_key'] ?? false;
            if (array_diff(array_keys($input), ['enabled', 'revision', 'counter_id', 'property_id', 'report_key', 'clear_report_key', 'seller']) !== []
                || !is_string($counter) || ($property !== null && !is_string($property))
                || ($secret !== null && (!is_string($secret) || $secret === '' || strlen($secret) > 8192))
                || !is_bool($forget) || ($forget && $secret !== null) || !is_array($input['seller'] ?? null)) {
                throw new \InvalidArgumentException('Invalid counter configuration.');
            }
            $seller = Seller::from($input['seller']);
            $provider->validate($counter, $property);
            $this->metrics->checkCollection($code);
            $subject = $counter . ':' . $property;
            $ref = $record['report_secret_ref'] ?? null;
            if ($record !== false && $ref !== null && ($forget || $counter !== $record['counter_id'] || $property !== $record['property_id'])) {
                $this->db->executeStatement('DELETE FROM commercial.integration_secrets WHERE id=? AND scope=?', [substr($ref, 6), 'analytics.' . $code]);
                $ref = null;
            }
            if ($secret !== null) {
                $this->metrics->checkReports($code);
                $day = gmdate('Y-m-d');
                $provider->report($counter, $property, $secret, $day, $day);
                $ref = $this->vault->store('analytics.' . $code, $subject, $secret);
            }
            $publication = $this->publications->publish($seller, $actor->id());
            $this->db->executeStatement(<<<'SQL'
INSERT INTO commercial.site_analytics_providers (provider_code, counter_id, property_id, report_secret_ref, publication_id, revision, enabled)
VALUES (?, ?, ?, ?, ?, ?, true)
ON CONFLICT (provider_code) DO UPDATE SET counter_id=EXCLUDED.counter_id, property_id=EXCLUDED.property_id,
 report_secret_ref=EXCLUDED.report_secret_ref, publication_id=EXCLUDED.publication_id, revision=EXCLUDED.revision, enabled=true, updated_at=now()
SQL, [$code, $counter, $property, $ref, $publication, $revision + 1]);
            return $code;
        });

        return $this->read($code);
    }

    /** @return array<string,mixed> */
    public function report(ControlUserPrincipal $actor, string $code, int $days): array
    {
        $this->settings->authorize($actor, 'analytics');
        if (!in_array($days, [7, 30, 90, 365], true)) {
            throw new \InvalidArgumentException('Unsupported statistics period.');
        }
        $provider = $this->metrics->provider($code);
        $this->metrics->checkReports($code);
        $record = $this->db->fetchAssociative('SELECT * FROM commercial.site_analytics_providers WHERE provider_code=? AND enabled', [$code]);
        if ($record === false || !is_string($record['report_secret_ref'])) {
            throw new \DomainException('Statistics reports are unavailable.');
        }
        $secret = $this->vault->resolve($record['report_secret_ref'], 'analytics.' . $code, $record['counter_id'] . ':' . $record['property_id']);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $from = $today->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $until = $today->format('Y-m-d');
        $data = $provider->report($record['counter_id'], $record['property_id'], $secret, $from, $until);
        $this->settings->authorize($actor, 'analytics');
        if ($this->db->fetchOne('SELECT 1 FROM commercial.site_analytics_providers WHERE provider_code = ? AND revision = ? AND enabled', [$code, $record['revision']]) === false) {
            throw new \DomainException('The counter has changed.');
        }

        return ['provider' => $code, 'from' => $from, 'until' => $until, ...$data];
    }

    /** @return list<array<string,mixed>> */
    public function publicCounters(): array
    {
        $counters = [];
        foreach ($this->db->fetchAllAssociative(<<<'SQL'
SELECT p.provider_code AS provider, p.counter_id, p.revision, p.publication_id, l.seller->>'website' AS website
FROM commercial.site_analytics_providers p JOIN commercial.legal_publications l ON l.id=p.publication_id
WHERE p.enabled ORDER BY p.provider_code
SQL) as $row) {
            try {
                $this->metrics->checkCollection($row['provider']);
                $row['revision'] = (int) $row['revision'];
                $counters[] = $row;
            } catch (\DomainException) {
                continue;
            }
        }

        return $counters;
    }

    /** @param array<string,mixed> $data */
    public function consent(array $data): string
    {
        $id = $data['id'] ?? null;
        $code = $data['provider'] ?? null;
        $revision = $data['revision'] ?? null;
        $publication = $data['publication_id'] ?? null;
        if (array_diff(array_keys($data), ['id', 'provider', 'revision', 'publication_id']) !== []
            || !is_string($id) || !Uuid::isValid($id) || !is_string($code) || !is_int($revision) || !is_string($publication) || !Uuid::isValid($publication)) {
            throw new \InvalidArgumentException('Invalid analytics consent.');
        }
        $this->metrics->checkCollection($code);
        return $this->db->transactional(function (Connection $db) use ($id, $code, $revision, $publication): string {
            $hash = hash('sha256', $id);
            $counter = $db->fetchOne('SELECT counter_id FROM commercial.site_analytics_providers WHERE provider_code=? AND revision=? AND publication_id=? AND enabled FOR SHARE', [$code, $revision, $publication]);
            if (!is_string($counter)) {
                throw new \DomainException('Counter configuration has changed.');
            }
            $db->executeStatement("INSERT INTO commercial.site_analytics_consents (consent_hash, provider_code, counter_id, revision, publication_id) VALUES (?, ?, ?, ?, ?) ON CONFLICT (consent_hash) DO NOTHING", [$hash, $code, $counter, $revision, $publication]);
            $expires = $db->fetchOne('SELECT expires_at FROM commercial.site_analytics_consents WHERE consent_hash=? AND provider_code=? AND revision=? AND publication_id=? AND withdrawn_at IS NULL AND expires_at > now()', [$hash, $code, $revision, $publication]);
            if (!is_string($expires)) {
                throw new \DomainException('Analytics consent is invalid or has expired.');
            }
            return (new \DateTimeImmutable($expires))->format(DATE_ATOM);
        });
    }

    public function withdraw(string $id): void
    {
        if (!Uuid::isValid($id)) {
            throw new \InvalidArgumentException('Invalid consent identifier.');
        }
        $this->db->executeStatement('UPDATE commercial.site_analytics_consents SET withdrawn_at=now() WHERE consent_hash=? AND withdrawn_at IS NULL', [hash('sha256', $id)]);
    }

    /** @return array<string,mixed> */
    private function read(string $code): array
    {
        $row = $this->db->fetchAssociative('SELECT p.*, l.seller FROM commercial.site_analytics_providers p JOIN commercial.legal_publications l ON l.id=p.publication_id WHERE p.provider_code=?', [$code]);
        return [
            'provider' => $code, 'revision' => (int) ($row['revision'] ?? 0), 'enabled' => (bool) ($row['enabled'] ?? false),
            'counter_id' => $row['counter_id'] ?? null, 'property_id' => $row['property_id'] ?? null,
            'report_enabled' => isset($row['report_secret_ref']), 'publication_id' => $row['publication_id'] ?? null,
            'seller' => isset($row['seller']) ? json_decode($row['seller'], true, 8, JSON_THROW_ON_ERROR) : ($this->publications->defaultPublication()['seller'] ?? null),
        ];
    }
}
