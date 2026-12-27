<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Unit;

use ControlPlane\Privacy\ControlPrivacyReadinessChecker;
use ControlPlane\Privacy\ControlPrivacyRetentionPolicy;
use ControlPlane\Privacy\ControlProcessingRoleRegistry;
use ControlPlane\Privacy\ControlProviderEgressPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ControlPrivacyRetentionPolicyTest extends TestCase
{
    public function testReadinessRequiresFinancialDocumentsIndependentlyOfBillingContacts(): void
    {
        $days = array_fill_keys(ControlPrivacyRetentionPolicy::categories(), 1);
        unset($days['financial_documents']);
        $missing = new ControlPrivacyRetentionPolicy($days);
        self::assertSame(['financial_documents'], $missing->missingCategories());
        self::assertSame(['result' => 'FAIL', 'missingRequirements' => ['retention.financial_documents']],
            $this->readiness($missing)->check());

        $configured = new ControlPrivacyRetentionPolicy($days + ['financial_documents' => 2]);
        self::assertSame(2, $configured->days('financial_documents'));
        self::assertSame(['result' => 'PASS', 'missingRequirements' => []], $this->readiness($configured)->check());
        self::assertSame(array_keys($days), ControlPrivacyRetentionPolicy::cleanupCategories());
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidPeriods(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'fraction' => [2.5];
        yield 'string' => ['3'];
        yield 'boolean' => [true];
        yield 'null' => [null];
    }

    #[DataProvider('invalidPeriods')]
    public function testRejectsInvalidFinancialPeriods(mixed $days): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ControlPrivacyRetentionPolicy(['financial_documents' => $days]);
    }

    private function readiness(ControlPrivacyRetentionPolicy $policy): ControlPrivacyReadinessChecker
    {
        $providers = ['smtp' => ['status' => 'blocked'], 'yookassa' => ['status' => 'blocked']];
        return new ControlPrivacyReadinessChecker(
            $policy,
            new ControlProcessingRoleRegistry(['fixture' => [
                'role' => 'operator', 'operator_reference' => 'urn:test:operator',
                'data_categories' => ['fixture'], 'operations' => ['store'],
                'security_confirmed' => true, 'incident_notification' => true, 'deletion_or_return' => 'fixture',
            ]]),
            new ControlProviderEgressPolicy($providers),
            array_fill_keys(['primary_db_country', 'backup_country', 'log_country', 'verified_at', 'verification_reference'], 'fixture'),
            $providers,
            array_fill_keys(['threat_model', 'harm_assessment', 'ispdn_protection_level', 'responsible_person',
                'security_approval', 'backup_recovery', 'vulnerability_updates', 'admin_access_review',
                'secrets_management', 'processor_contracts'], 'urn:test:fixture'),
            erasurePolicyApproved: true,
            identityRetentionDays: 0,
            billingContactRetentionDays: 0,
            operatorNotification: ['required' => false, 'exemption_reference' => 'urn:test:exemption'],
        );
    }
}
