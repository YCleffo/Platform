<?php

declare(strict_types=1);

namespace App\Core\Privacy\Domain;

use InvalidArgumentException;

final readonly class ProcessingPurposeDefinition
{
    /**
     * @param list<string> $dataCategories
     * @param list<string> $subjectCategories
     * @param list<string>|null $consentRequiredCategories Approved scope of resource use, null until reviewed.
     */
    public function __construct(
        public string $code,
        public string $legalBasisCode,
        public bool $requiresConsent,
        public bool $representativeAllowed,
        public array $dataCategories,
        public array $subjectCategories,
        public string $retentionPolicyCode,
        public string $processingRole,
        public bool $distributionAllowed = false,
        public string $crossBorderPolicy = 'none',
        public string $description = '',
        public ?array $consentRequiredCategories = null,
    ) {
        MachineCode::assert($code);
        MachineCode::assert($legalBasisCode);
        MachineCode::assert($retentionPolicyCode);
        MachineCode::assert($processingRole);
        foreach ([...$dataCategories, ...$subjectCategories, ...($consentRequiredCategories ?? [])] as $category) {
            MachineCode::assert($category);
        }
        if ($consentRequiredCategories !== null && (!$requiresConsent
            || !array_is_list($consentRequiredCategories)
            || count($consentRequiredCategories) !== count(array_unique($consentRequiredCategories))
            || array_diff($consentRequiredCategories, $dataCategories) !== [])) {
            throw new InvalidArgumentException('Invalid consent scope for this processing purpose.');
        }
        if ($dataCategories === [] || $subjectCategories === []
            || count($dataCategories) !== count(array_unique($dataCategories))
            || count($subjectCategories) !== count(array_unique($subjectCategories))
            || !in_array($crossBorderPolicy, ['none', 'possible', 'explicitly_allowed'], true)
            || ($requiresConsent !== ($legalBasisCode === 'consent'))
            || !in_array($processingRole, ['operator', 'processor_by_instruction', 'joint_or_external_policy'], true)) {
            throw new InvalidArgumentException('Contradictory processing purpose definition.');
        }
    }
}
