<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\PlatformRuntime\RuntimeSecretResolver;
use App\PlatformRuntime\HttpDeploymentStatusReporter;
use PHPUnit\Framework\TestCase;

final class RuntimeSecretResolverTest extends TestCase
{
    public function testEnvReferenceResolvesCredentialAndMissingFailsClosed(): void
    {
        $secret = '00000000-0000-4000-8000-000000000001.' . str_repeat('a', 43);
        putenv('TEST_RUNTIME_SECRET=' . $secret);
        try {
            self::assertSame($secret, (new RuntimeSecretResolver())
                ->deploymentCredential('env:TEST_RUNTIME_SECRET'));
        } finally {
            putenv('TEST_RUNTIME_SECRET');
        }
        $this->expectException(\DomainException::class);
        (new RuntimeSecretResolver())->deploymentCredential('env:TEST_RUNTIME_SECRET');
    }

    public function testCredentialHasAnUnversionedIdAndExactlyOneSecret(): void
    {
        $resolver = new RuntimeSecretResolver();
        $id = 'ABCDEF01-1111-0000-CCCC-1234567890AB';
        $credential = $id . '.' . str_repeat('_', 43);
        try {
            putenv('TEST_RUNTIME_CREDENTIAL=' . $credential);
            self::assertSame($credential, $resolver->deploymentCredential('env:TEST_RUNTIME_CREDENTIAL'));
            foreach ([$credential . "\n", $credential . '.x', substr($credential, 1), $credential . '_'] as $bad) {
                putenv('TEST_RUNTIME_CREDENTIAL=' . $bad);
                try {
                    $resolver->deploymentCredential('env:TEST_RUNTIME_CREDENTIAL');
                    self::fail('Malformed deployment credential accepted.');
                } catch (\DomainException $error) {
                    self::assertSame('Deployment credential is unavailable.', $error->getMessage());
                }
            }
        } finally {
            putenv('TEST_RUNTIME_CREDENTIAL');
        }
    }

    public function testRawSecretReferenceIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        (new RuntimeSecretResolver())->deploymentCredential('inline:secret');
    }

    public function testWorkerReadinessFailureReachesTheTransportGuard(): void
    {
        $reporter = new HttpDeploymentStatusReporter(new RuntimeSecretResolver(), 'invalid-url', 'env:TEST_RUNTIME_SECRET');
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Invalid Control Plane URL.');
        $reporter->failed('runtime.background_workers_not_ready');
    }

    public function testStatusReporterAcceptsOnlyPredefinedMachineCodes(): void
    {
        $reporter = new HttpDeploymentStatusReporter(
            new RuntimeSecretResolver(),
            'https://control.example',
            'env:TEST_RUNTIME_SECRET',
        );
        $this->expectException(\DomainException::class);
        $reporter->failed('Stack trace: secret');
    }
}
