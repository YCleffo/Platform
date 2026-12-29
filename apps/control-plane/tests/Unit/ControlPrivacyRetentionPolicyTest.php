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

    public function testOperatorNotificationRequiresSubmissionOrDocumentedExemption(): void
    {
        $policy = new ControlPrivacyRetentionPolicy(array_fill_keys(ControlPrivacyRetentionPolicy::categories(), 1));
        $submission = [
            'required' => true, 'status' => 'submitted', 'number' => 'test-1', 'date' => '2026-01-10',
            'evidence_reference' => 'urn:test:filing', 'registered_purposes' => ['billing'],
            'database_location_reference' => 'urn:test:location',
        ];
        self::assertSame('PASS', $this->readiness($policy, notification: $submission)->check()['result']);
        $expected = ['result' => 'FAIL', 'missingRequirements' => ['rkn_notification_evidence']];
        foreach ([[], ['required' => false], ['required' => false, 'exemption_reference' => '  '],
            ['status' => 'draft'] + $submission, ['registered_purposes' => []] + $submission] as $invalid) {
            self::assertSame($expected, $this->readiness($policy, notification: $invalid)->check());
        }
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

    /** @return iterable<string, array{string,array<string,list<string>>}> */
    public static function allowedProviders(): iterable
    {
        yield 'mail' => ['smtp', [
            'control_email_verification' => ['contact_email', 'verification_link'],
            'control_account_invitation' => ['contact_email', 'invitation_link', 'organization_name'],
            'control_password_reset' => ['contact_email', 'reset_link'],
            'control_security_notification' => ['contact_email', 'security_notification'],
            'control_refund_review_notification' => ['contact_email', 'refund_review_notification'],
        ]];
        yield 'billing' => ['yookassa', [
            'payment' => ['payment_reference', 'billing_contact'],
            'refund' => ['payment_reference', 'billing_contact'],
            'fiscal_receipt' => ['billing_contact', 'fiscal_details'],
        ]];
    }

    /** @param array<string,list<string>> $uses */
    #[DataProvider('allowedProviders')]
    public function testEveryEnabledProviderPurposeRequiresItsOwnProcessingRoleAndCategories(
        string $provider,
        array $uses,
    ): void {
        $policy = new ControlPrivacyRetentionPolicy(array_fill_keys(ControlPrivacyRetentionPolicy::categories(), 1));
        $providers = [$provider => [
            'status' => 'allowed', 'country' => 'RU', 'evidence_reference' => 'urn:test:provider',
            'purposes' => array_keys($uses), 'data_categories' => array_values(array_unique(array_merge(...array_values($uses)))),
        ]];
        $roles = array_map($this->role(...), $uses);
        self::assertSame(['result' => 'PASS', 'missingRequirements' => []], $this->readiness($policy, $providers, $roles)->check());
        $incomplete = $providers;
        $incomplete[$provider]['purposes'] = [];
        $gaps = ['provider_decision.' . $provider];
        foreach (array_keys($uses) as $purpose) {
            $gaps[] = 'processing_roles.' . $purpose;
        }
        sort($gaps);
        self::assertSame(['result' => 'FAIL', 'missingRequirements' => $gaps], $this->readiness($policy, $incomplete)->check());

        foreach ($uses as $purpose => $categories) {
            $missing = $roles;
            unset($missing[$purpose]);
            $expected = ['result' => 'FAIL', 'missingRequirements' => ['processing_roles.' . $purpose]];
            self::assertSame($expected, $this->readiness($policy, $providers, $missing)->check());
            foreach (['unexpected', ['invalid' => $categories], [...$categories, []]] as $invalid) {
                $malformed = $roles;
                $malformed[$purpose]['data_categories'] = $invalid;
                self::assertSame($expected, $this->readiness($policy, $providers, $malformed)->check());
            }
            foreach ($categories as $category) {
                $partial = $roles;
                $partial[$purpose] = $this->role(array_values(array_diff($categories, [$category])));
                self::assertSame($expected, $this->readiness($policy, $providers, $partial)->check(), $category);
            }
        }
    }

    /**
     * @param list<string> $categories
     * @return array<string,mixed>
     */
    private function role(array $categories): array
    {
        return [
            'role' => 'operator', 'operator_reference' => 'urn:test:operator',
            'data_categories' => $categories, 'operations' => ['store'],
            'security_confirmed' => true, 'incident_notification' => true, 'deletion_or_return' => 'fixture',
        ];
    }

    /**
     * @param array<string,array<string,mixed>> $providers
     * @param array<string,array<string,mixed>> $roles
     * @param array<string,mixed> $notification
     */
    private function readiness(
        ControlPrivacyRetentionPolicy $policy,
        array $providers = [],
        array $roles = [],
        array $notification = ['required' => false, 'exemption_reference' => 'urn:test:exemption'],
    ): ControlPrivacyReadinessChecker {
        $providers += ['smtp' => ['status' => 'blocked'], 'yookassa' => ['status' => 'blocked']];
        return new ControlPrivacyReadinessChecker(
            $policy,
            new ControlProcessingRoleRegistry($roles + ['fixture' => $this->role(['fixture'])]),
            new ControlProviderEgressPolicy($providers),
            array_fill_keys(['primary_db_country', 'backup_country', 'log_country', 'verified_at', 'verification_reference'], 'fixture'),
            $providers,
            array_fill_keys(['threat_model', 'harm_assessment', 'ispdn_protection_level', 'responsible_person',
                'security_approval', 'backup_recovery', 'vulnerability_updates', 'admin_access_review',
                'secrets_management', 'processor_contracts'], 'urn:test:fixture'),
            erasurePolicyApproved: true,
            identityRetentionDays: 0,
            billingContactRetentionDays: 0,
            operatorNotification: $notification,
        );
    }
}
