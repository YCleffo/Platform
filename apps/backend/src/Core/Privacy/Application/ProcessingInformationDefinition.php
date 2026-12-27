<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Privacy\Domain\MachineCode;
use InvalidArgumentException;

final readonly class ProcessingInformationDefinition
{
    /**
     * @param list<string> $methodCodes
     * @param list<string> $sourceCodes
     * @param list<string> $complianceMethodCodes
     */
    public function __construct(
        public string $purposeCode,
        public array $methodCodes,
        public array $sourceCodes,
        public string $rightsProcedureReference,
        public array $complianceMethodCodes,
        public string $rightsProcedureText = '',
        public array $complianceMethodDescriptions = [],
        public array $collectionNotices = [],
    ) {
        MachineCode::assert($purposeCode);
        foreach ([...$methodCodes, ...$sourceCodes, ...$complianceMethodCodes] as $code) {
            MachineCode::assert($code);
        }
        if ($methodCodes === [] || $sourceCodes === [] || $complianceMethodCodes === []
            || trim($rightsProcedureReference) === '') {
            throw new InvalidArgumentException('Incomplete processing information definition.');
        }
        foreach ($collectionNotices as $source => $notice) {
            if (!is_string($source) || !in_array($source, $sourceCodes, true) || !is_array($notice)
                || array_diff(array_keys($notice), ['categories', 'version', 'text', 'exemption']) !== []
                || !is_array($notice['categories'] ?? null) || !array_is_list($notice['categories']) || $notice['categories'] === []) {
                throw new InvalidArgumentException('Invalid collection source or categories.');
            }
            foreach ($notice['categories'] as $category) {
                if (!is_string($category)) {
                    throw new InvalidArgumentException('Invalid collection category.');
                }
                MachineCode::assert($category);
            }
            if (isset($notice['exemption'])) {
                if (!is_string($notice['exemption']) || isset($notice['version']) || isset($notice['text'])) {
                    throw new InvalidArgumentException('Ambiguous collection exemption.');
                }
                MachineCode::assert($notice['exemption']);
            } elseif (!is_string($notice['version'] ?? null) || trim($notice['version']) === '' || strlen($notice['version']) > 120
                || !is_string($notice['text'] ?? null) || trim($notice['text']) === '') {
                throw new InvalidArgumentException('Missing approved collection notice.');
            }
        }
        foreach ($complianceMethodDescriptions as $code => $description) {
            MachineCode::assert((string) $code);
            if (!is_string($description) || trim($description) === '') {
                throw new InvalidArgumentException('Invalid compliance method description.');
            }
        }
    }
}
