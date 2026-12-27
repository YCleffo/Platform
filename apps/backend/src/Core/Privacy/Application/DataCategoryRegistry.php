<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Privacy\Domain\DataCategoryDefinition;
use InvalidArgumentException;

final class DataCategoryRegistry
{
    /** @var array<string, DataCategoryDefinition> */
    private array $definitions = [];

    /**
     * @param list<DataCategoryDefinition> $definitions
     * @param list<DataCategoryDefinition> $additionalDefinitions
     */
    public function __construct(array $definitions = [], array $additionalDefinitions = [])
    {
        if ($definitions === []) {
            foreach (['identity', 'contact', 'authentication', 'security', 'device', 'network', 'approximate_location', 'preferences'] as $code) {
                $this->add(new DataCategoryDefinition($code));
            }
        }
        foreach ($definitions as $definition) {
            $this->add($definition);
        }
        $modules = [];
        foreach ($additionalDefinitions as $definition) {
            $code = $definition->code;
            if (isset($modules[$code])) {
                throw new InvalidArgumentException('Duplicate module data category definition.');
            }
            $modules[$code] = true;
            $configured = $this->definitions[$code] ?? null;
            // A code-only module declaration can be classified by the deployment.
            // Never replace or weaken an explicit classification of the module.
            if ($configured === null) {
                $this->add($definition);
            } elseif ($definition != $configured && $definition != new DataCategoryDefinition($code)) {
                throw new InvalidArgumentException('Conflicting data category classification.');
            }
        }
    }

    private function add(DataCategoryDefinition $definition): void
    {
        if (isset($this->definitions[$definition->code])) {
            throw new InvalidArgumentException('Duplicate data category definition.');
        }
        $this->definitions[$definition->code] = $definition;
    }

    public function get(string $code): ?DataCategoryDefinition
    {
        return $this->definitions[$code] ?? null;
    }
}
