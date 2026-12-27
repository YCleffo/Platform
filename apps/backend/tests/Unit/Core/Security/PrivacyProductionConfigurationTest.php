<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Security;

use App\Core\Privacy\Infrastructure\PrivacyDeploymentConfigLoader;
use Codeception\Attribute\DataProvider as CodeceptionDataProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

final class PrivacyProductionConfigurationTest extends TestCase
{
    public function testValidConfigurationLoads(): void
    {
        $fixture = dirname(__DIR__, 3) . '/Fixtures/privacy/synthetic-production-policy.json';
        self::assertFileExists($fixture);
        $loaded = (new PrivacyDeploymentConfigLoader())->load($fixture);
        self::assertSame('synthetic.identity', $loaded['processingPurposeDefinitions'][0]->code);
    }

    #[DataProvider('invalidConfigurations'), CodeceptionDataProvider('invalidConfigurations')]
    public function testInvalidConfigurationIsRejected(string $path, callable $mutate): void
    {
        $configuration = $this->configuration();
        $mutate($configuration);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($path);
        $this->load($configuration);
    }

    public static function invalidConfigurations(): iterable
    {
        yield 'missing required field' => ['processingPurposeDefinitions', static function (array &$c): void {
            unset($c['processingPurposeDefinitions'][0]['description']);
        }];
        yield 'duplicate purpose' => ['duplicate code', static function (array &$c): void {
            $c['processingPurposeDefinitions'][] = $c['processingPurposeDefinitions'][0];
        }];
        yield 'unknown category' => ['dataCategories', static function (array &$c): void {
            $c['processingPurposeDefinitions'][0]['dataCategories'] = ['unknown.category'];
        }];
        yield 'consent scope outside purpose' => ['processingPurposeDefinitions[0]', static function (array &$c): void {
            $c['processingPurposeDefinitions'][0]['consentRequiredCategories'] = ['outside'];
        }];
        yield 'unknown subject category' => ['subjectCategories', static function (array &$c): void {
            $c['processingPurposeDefinitions'][0]['subjectCategories'] = ['unknown.subject'];
        }];
        yield 'missing legal basis' => ['legalBasisCode', static function (array &$c): void {
            $c['processingPurposeDefinitions'][0]['legalBasisCode'] = '';
        }];
        yield 'invalid retention' => ['retentionPolicyDefinitions[0]', static function (array &$c): void {
            $c['retentionPolicyDefinitions'][0]['action'] = 'not-an-action';
        }];
        yield 'invalid processor' => ['privacyProcessorDefinitions[0]', static function (array &$c): void {
            $c['privacyProcessorDefinitions'][] = ['code' => 'processor', 'nameReference' => '', 'role' => 'processor_by_instruction',
                'purposes' => ['production.purpose'], 'dataCategories' => ['contact'], 'country' => 'RUS',
                'contractReference' => 'contract', 'securityRequirementsConfirmed' => true, 'localizationCompatible' => true,
                'activeFrom' => '2026-01-01T00:00:00Z'];
        }];
        yield 'invalid cross-border' => ['privacyTransferDefinitions[0]', static function (array &$c): void {
            $c['privacyTransferDefinitions'][] = ['providerCode' => 'unknown', 'country' => 'USA', 'purposeCode' => 'production.purpose',
                'dataCategories' => ['contact'], 'notificationStatus' => 'notified', 'allowed' => true,
                'evidenceReference' => 'evidence', 'activeFrom' => '2026-01-01T00:00:00Z'];
        }];
        yield 'invalid distribution' => ['privacyDistributionConsentDefinitions[0]', static function (array &$c): void {
            $c['privacyDistributionConsentDefinitions'][] = ['purposeCode' => 'production.purpose', 'documentVersion' => 'v1',
                'documentSha256' => 'bad', 'allowedCategories' => ['contact'], 'allowedFields' => ['display_name']];
        }];
        yield 'unresolved placeholder' => ['unresolved template placeholder', static function (array &$c): void {
            $c['privacyOperatorIdentity']['name'] = '<operator-name>';
        }];
        yield 'missing business-calendar coverage' => ['Invalid business calendar field', static function (array &$c): void {
            unset($c['privacyBusinessCalendar']['coverageUntil']);
        }];
    }

    public function testMissingProductionConfigFailsClosed(): void
    {
        $this->expectExceptionMessage('PRIVACY_CONFIG_FILE is missing or unreadable');
        (new PrivacyDeploymentConfigLoader())->load('');
    }

    public function testReadinessRejectsMissingInventoryPoliciesEvenWithCompleteCoreIdentityRules(): void
    {
        $fixture = dirname(__DIR__, 3) . '/Fixtures/privacy/synthetic-production-policy.json';
        $configuration = json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
        foreach ($configuration['processingPurposeDefinitions'] as &$purpose) {
            $purpose['dataCategories'] = array_values(array_intersect($purpose['dataCategories'], ['identity', 'preferences']));
            $purpose['consentRequiredCategories'] = $purpose['dataCategories'];
        }
        unset($purpose);
        $path = tempnam(sys_get_temp_dir(), 'policy-gap-');
        try {
            file_put_contents($path, json_encode($configuration, JSON_THROW_ON_ERROR));
            foreach (['0', '1'] as $education) {
                $process = $this->readiness('prod', $path, ['EDUCATION_ENABLED' => $education]);
                $output = $process->getOutput();
                self::assertSame(1, $process->getExitCode(), $process->getErrorOutput() . $output);
                foreach (['chat.account', 'storage.space', 'media.account', 'workspace.account', 'activity.mafia', 'activity.attempts'] as $type) {
                    self::assertStringContainsString('missingContributor: ' . $type . ':retention_policy', $output);
                }
                self::assertSame($education === '1', str_contains($output, 'education.workspace:retention_policy'));
                self::assertStringNotContainsString('core.person:retention_policy', $output);
            }
        } finally {
            unlink($path);
        }
    }

    public function testProductionReadinessRequiresAnExplicitConsentScopeAndReviewableDocument(): void
    {
        $configuration = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/privacy/synthetic-production-policy.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($configuration['processingPurposeDefinitions'][0]['consentRequiredCategories']);
        $path = tempnam(sys_get_temp_dir(), 'privacy-scope-');
        try {
            file_put_contents($path, json_encode($configuration, JSON_THROW_ON_ERROR));
            $missing = $this->readiness('prod', $path);
            self::assertNotSame(0, $missing->getExitCode());
            self::assertStringContainsString('missing: consent_scope.synthetic.identity' . PHP_EOL, $missing->getOutput());
            $configuration['processingPurposeDefinitions'][0]['consentRequiredCategories'] = ['identity'];
            unset($configuration['consentDefinitions'][0]['documentText'], $configuration['consentDefinitions'][0]['documentTitle']);
            file_put_contents($path, json_encode($configuration, JSON_THROW_ON_ERROR));
            $document = $this->readiness('prod', $path);
            self::assertNotSame(0, $document->getExitCode());
            self::assertStringContainsString('missing: consent_document.synthetic.identity' . PHP_EOL, $document->getOutput());
        } finally {
            unlink($path);
        }
    }

    public function testProductionConsoleReadinessPassesWithSyntheticDeploymentPolicy(): void
    {
        $process = $this->readiness('prod', dirname(__DIR__, 3) . '/Fixtures/privacy/synthetic-production-policy.json');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertStringContainsString('technical readiness PASS', $process->getOutput());
    }

    #[DataProvider('installationEnvironments'), CodeceptionDataProvider('installationEnvironments')]
    public function testReadinessNamesEveryCollectionSourceWithoutAnApprovedNotice(string $environment): void
    {
        $configuration = $this->configuration();
        $path = tempnam(sys_get_temp_dir(), 'privacy-notices-');
        try {
            file_put_contents($path, json_encode($configuration, JSON_THROW_ON_ERROR));
            $output = $this->readiness($environment, $path, ['EDUCATION_ENABLED' => '1'])->getOutput();
            foreach (['administrator', 'administrator_contact', 'administrator_update', 'administrator_invitation', 'teacher'] as $source) {
                self::assertStringContainsString('missing: collection_notices.' . $source . PHP_EOL, $output);
            }

            $configuration['privacyProcessingInformationDefinitions'][0]['sourceCodes'] = ['subject', 'administrator'];
            $configuration['privacyProcessingInformationDefinitions'][0]['collectionNotices'] = [
                'administrator' => ['categories' => ['contact'], 'version' => 'v1', 'text' => 'Synthetic notice.'],
            ];
            file_put_contents($path, json_encode($configuration, JSON_THROW_ON_ERROR));
            $output = $this->readiness($environment, $path, ['EDUCATION_ENABLED' => '0'])->getOutput();
            self::assertStringNotContainsString('collection_notices.administrator' . PHP_EOL, $output);
            self::assertStringContainsString('missing: collection_notices.administrator_contact' . PHP_EOL, $output);
            self::assertStringNotContainsString('collection_notices.teacher', $output);
        } finally {
            unlink($path);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function installationEnvironments(): iterable
    {
        yield 'production' => ['prod'];
        yield 'local installation with a mounted policy' => ['dev'];
    }

    /** @param array<string, string> $overrides */
    private function readiness(string $environment, string $policy, array $overrides = []): Process
    {
        $process = new Process(['php', 'yii', 'privacy/compliance/check'], dirname(__DIR__, 4), [
            ...getenv(),
            'APP_ENV' => $environment,
            'PRIVACY_CONFIG_FILE' => $policy,
            'S3_PUBLIC_ENDPOINT' => 'https://s3.platform.test',
            'S3_ACCESS_KEY_ID' => 'synthetic-s3-access',
            'S3_SECRET_ACCESS_KEY' => 'synthetic-s3-secret',
            'REALTIME_ALLOWED_ORIGINS' => 'https://platform.test',
            'REDIS_PASSWORD' => 'synthetic-redis-password',
            'TRUSTED_PROXIES' => '127.0.0.1/32',
            'AUTH_PUBLIC_BASE_URL' => 'https://platform.test',
            ...$overrides,
        ]);
        $process->run();
        return $process;
    }

    /** @return array<string, mixed> */
    private function configuration(): array
    {
        return [
            'consentDefinitions' => [['code' => 'production.consent', 'currentDocumentVersion' => 'v1',
                'currentDocumentSha256Hex' => str_repeat('a', 64), 'withdrawable' => true, 'purposeCode' => 'production.purpose']],
            'privacyDistributionConsentDefinitions' => [],
            'processingPurposeDefinitions' => [['code' => 'production.purpose', 'legalBasisCode' => 'consent',
                'requiresConsent' => true, 'representativeAllowed' => false, 'dataCategories' => ['contact'],
                'subjectCategories' => ['person'], 'retentionPolicyCode' => 'production.retention', 'processingRole' => 'operator',
                'description' => 'Production contact processing']],
            'dataCategoryDefinitions' => [['code' => 'contact']],
            'subjectCategoryDefinitions' => [['code' => 'person']],
            'retentionPolicyDefinitions' => [['code' => 'production.retention', 'trigger' => 'purpose_completed',
                'duration' => 30, 'action' => 'delete', 'durationUnit' => 'calendar_days']],
            'privacyProcessingRoleDefinitions' => [['purposeCode' => 'production.purpose', 'platformRole' => 'operator',
                'operatorReference' => 'operator.ref', 'instructionReference' => null, 'dataCategories' => ['contact'],
                'permittedOperations' => ['collect'], 'securityRequirementsConfirmed' => true,
                'incidentNotificationObligation' => true, 'deletionOrReturnObligation' => 'delete']],
            'privacyProcessingInformationDefinitions' => [['purposeCode' => 'production.purpose', 'methodCodes' => ['automated'],
                'sourceCodes' => ['subject'], 'rightsProcedureReference' => 'rights.ref', 'complianceMethodCodes' => ['access_control']]],
            'privacyProcessorDefinitions' => [], 'privacyRecipientDefinitions' => [], 'privacyTransferDefinitions' => [],
            'privacyBusinessCalendar' => ['coverageFrom' => '2026-01-01', 'coverageUntil' => '2026-12-31', 'weekends' => [6, 7],
                'nonWorkingDates' => [], 'workingOverrideDates' => [], 'sourceReference' => 'calendar.ref', 'verifiedAt' => '2026-09-01T00:00:00Z'],
            'privacyOperatorIdentity' => ['name' => 'Operator', 'address' => 'Address'],
            'privacyOperatorNotification' => ['required' => true, 'registeredPurposes' => []],
            'privacySecurityReferences' => [], 'privacyDataResidency' => [], 'privacyDestructionEvidence' => [],
            'privacyLegalEvidence' => [], 'privacyIncidentDeadlines' => [], 'privacyCleanup' => [],
        ];
    }

    /** @param array<string, mixed> $configuration */
    private function load(array $configuration): array
    {
        $path = tempnam(sys_get_temp_dir(), 'privacy-production-');
        file_put_contents($path, json_encode($configuration, JSON_THROW_ON_ERROR));
        try {
            return (new PrivacyDeploymentConfigLoader())->load($path);
        } finally {
            unlink($path);
        }
    }
}
