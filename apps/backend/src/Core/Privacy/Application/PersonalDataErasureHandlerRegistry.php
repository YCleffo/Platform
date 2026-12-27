<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Privacy\Domain\MachineCode;
use DomainException;

final readonly class PersonalDataErasureHandlerRegistry
{
    /** @var array<string, PersonalDataErasureHandler> */
    private array $handlers;
    /** @var array<string,array<string,true>> */
    private array $prerequisites;
    /** @var array<string,int> */
    private array $order;

    /** @param iterable<PersonalDataErasureHandler> $handlers */
    public function __construct(iterable $handlers = [])
    {
        $byCode = $references = [];
        foreach ($handlers as $handler) {
            MachineCode::assert($handler->code());
            MachineCode::assert($handler->resourceType());
            if (isset($byCode[$handler->code()])) {
                throw new DomainException('Duplicate erasure handler code.');
            }
            $byCode[$handler->code()] = $handler;
            if ($handler instanceof ReleasesErasureReferences) {
                foreach ($handler->referencedResourceTypes() as $target) {
                    MachineCode::assert($target);
                    $references[$target][$handler->resourceType()] = true;
                }
            }
        }
        $this->handlers = $byCode;
        $this->prerequisites = $references;
        $order = [];
        while ($references !== []) {
            $before = count($references);
            foreach ($references as $target => $sources) {
                if (array_intersect_key($sources, $references) !== []) {
                    continue;
                }
                $order[$target] = 1 + max([0, ...array_values(array_intersect_key($order, $sources))]);
                unset($references[$target]);
            }
            if (count($references) === $before) {
                throw new DomainException('Cyclic erasure resource dependency.');
            }
        }
        $this->order = $order;
    }

    public function forAction(string $resourceType, string $action): ?PersonalDataErasureHandler
    {
        $found = null;
        foreach ($this->handlers as $handler) {
            if ($handler->resourceType() === $resourceType && $handler->supportsAction($action)) {
                if ($found !== null) {
                    throw new DomainException('Ambiguous erasure handler ownership.');
                }
                $found = $handler;
            }
        }
        return $found;
    }

    /** @return array<string,int> */
    public function executionOrder(): array
    {
        return $this->order;
    }

    /** @return list<string> */
    public function prerequisites(string $resourceType): array
    {
        return array_keys($this->prerequisites[$resourceType] ?? []);
    }

    public function available(): bool
    {
        return $this->handlers !== [];
    }

    /** @return list<string> */
    public function blockers(string $subjectPersonId): array
    {
        $codes = [];
        foreach ($this->handlers as $handler) {
            if ($handler instanceof ErasurePreflight) {
                foreach ($handler->erasureBlockers($subjectPersonId) as $code) {
                    MachineCode::assert($code);
                    $codes[] = $code;
                }
            }
        }
        sort($codes, SORT_STRING);
        return array_values(array_unique($codes));
    }
}
