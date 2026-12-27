<?php

declare(strict_types=1);

namespace App\PlatformRuntime;

use DateTimeImmutable;
use DateTimeZone;

final readonly class PostgresEffectiveRuntimeEntitlements implements EffectiveRuntimeEntitlements
{
    public function __construct(
        private InstallationRepository $installations,
        private EntitlementDocumentRepository $documents,
        private EntitlementSignatureVerifier $verifier,
    ) {}

    public function forInstallation(string $installationId): ?array
    {
        $installation = $this->installations->find($installationId);
        if ($installation === null || $installation['status'] !== 'active') {
            return null;
        }
        $row = $this->documents->latestForInstallation($installationId);
        /** @var array{sequence: int, canonicalDocument: string, signature: string, keyId: string}|null $row */
        if ($row === null || $row['sequence'] !== (int) $installation['current_entitlement_sequence']
            || !$this->verifier->verify($row['canonicalDocument'], $row['signature'], $row['keyId'])) {
            return null;
        }
        try {
            $document = EntitlementDocumentV1::parse($row['canonicalDocument']);
            $document->assertCurrentlyValid(new DateTimeImmutable('now', new DateTimeZone('UTC')));
            if ($document->installationId !== $installationId || $document->sequence !== $row['sequence']
                || $document->deploymentStatus !== 'active') {
                return null;
            }
            $features = get_object_vars($document->features);
            // Without a subscription the Control Plane signs an empty document that has no end date.
            return $features === [] && $document->validUntil === null ? null : $features;
        } catch (\Throwable) {
            return null;
        }
    }
}
