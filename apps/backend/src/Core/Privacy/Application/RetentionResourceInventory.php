<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

/** Enumerate actual resources independently of configured purposes, including missing policies. */
interface RetentionResourceInventory extends RetentionCandidateContributor
{
    public function resourceType(): string;
    public function category(): string;
    /** @return list<string> */
    public function resourceIds(string $subjectPersonId): array;
}
