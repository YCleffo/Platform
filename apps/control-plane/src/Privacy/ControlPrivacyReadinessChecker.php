<?php

declare(strict_types=1);

namespace ControlPlane\Privacy;

final readonly class ControlPrivacyReadinessChecker
{
    /**
     * @param array<string, mixed> $residency
     * @param array<string, mixed> $providerDecisions
     * @param array<string, mixed> $securityReferences
     * @param array<string, mixed> $operatorNotification
     */
    public function __construct(private ControlPrivacyRetentionPolicy $retention,
        private ControlProcessingRoleRegistry $roles,
        private ControlProviderEgressPolicy $egress,
        private array $residency, private array $providerDecisions,
        private array $securityReferences, private bool $erasurePolicyApproved,
        private ?int $identityRetentionDays, private ?int $billingContactRetentionDays,
        private array $operatorNotification = [])
    {
    }

    /** @return array{result:string, missingRequirements:list<string>} */
    public function check(): array
    {
        $missing = [];
        foreach ($this->retention->missingCategories() as $category) {
            $missing[] = 'retention.' . $category;
        }
        if (!$this->roles->complete()) {
            $missing[] = 'processing_roles';
        }
        if (!$this->erasurePolicyApproved || $this->identityRetentionDays === null
            || $this->billingContactRetentionDays === null
            || $this->identityRetentionDays < 0 || $this->billingContactRetentionDays < 0) {
            $missing[] = 'erasure_retention_policy';
        }
        foreach (['primary_db_country','backup_country','log_country','verified_at','verification_reference'] as $field) {
            if (!is_string($this->residency[$field] ?? null) || trim($this->residency[$field]) === '') {
                $missing[] = 'residency.' . $field;
            }
        }
        foreach (['smtp','yookassa'] as $provider) {
            $decision = $this->providerDecisions[$provider] ?? null;
            if (!is_array($decision) || !in_array($decision['status'] ?? null, ['allowed','blocked'], true)
                || ($decision['status'] === 'allowed' && (!is_string($decision['country'] ?? null)
                    || trim((string) ($decision['evidence_reference'] ?? '')) === ''))) {
                $missing[] = 'provider_decision.' . $provider;
                continue;
            }
            if ($decision['status'] === 'allowed') {
                $uses = $provider === 'smtp'
                    ? [['control_email_verification', ['contact_email', 'verification_link']],
                       ['control_account_invitation', ['contact_email', 'invitation_link', 'organization_name']],
                       ['control_password_reset', ['contact_email', 'reset_link']],
                       ['control_security_notification', ['contact_email', 'security_notification']]]
                    : [['payment', ['payment_reference','billing_contact']],
                       ['refund', ['payment_reference','billing_contact']],
                       ['fiscal_receipt', ['billing_contact','fiscal_details']]];
                $covered = true;
                foreach ($uses as [$purpose, $categories]) {
                    $approved = $this->roles->forPurpose($purpose)['data_categories'] ?? null;
                    if (!is_array($approved) || !array_is_list($approved)
                        || array_filter($approved, 'is_string') !== $approved
                        || array_diff($categories, $approved) !== []) {
                        $missing[] = 'processing_roles.' . $purpose;
                    }
                    try {
                        $this->egress->assertAllowed($provider, $purpose, $categories);
                    } catch (\DomainException|\TypeError) {
                        $covered = false;
                    }
                }
                if (!$covered) {
                    $missing[] = 'provider_decision.' . $provider;
                }
            }
        }
        foreach (['threat_model','harm_assessment','ispdn_protection_level','responsible_person',
            'security_approval','backup_recovery','vulnerability_updates','admin_access_review',
            'secrets_management','processor_contracts'] as $field) {
            if (!is_string($this->securityReferences[$field] ?? null)
                || trim($this->securityReferences[$field]) === '') {
                $missing[] = 'security.' . $field;
            }
        }
        if (($this->operatorNotification['required'] ?? null) === false) {
            if (trim((string) ($this->operatorNotification['exemption_reference'] ?? '')) === '') {
                $missing[] = 'rkn_notification_evidence';
            }
        } elseif (($this->operatorNotification['required'] ?? null) !== true
            || ($this->operatorNotification['status'] ?? null) !== 'submitted'
            || trim((string) ($this->operatorNotification['number'] ?? '')) === ''
            || trim((string) ($this->operatorNotification['date'] ?? '')) === ''
            || trim((string) ($this->operatorNotification['evidence_reference'] ?? '')) === ''
            || ($this->operatorNotification['registered_purposes'] ?? []) === []
            || trim((string) ($this->operatorNotification['database_location_reference'] ?? '')) === '') {
            $missing[] = 'rkn_notification_evidence';
        }
        sort($missing);
        return ['result' => $missing === [] ? 'PASS' : 'FAIL', 'missingRequirements' => $missing];
    }
}
