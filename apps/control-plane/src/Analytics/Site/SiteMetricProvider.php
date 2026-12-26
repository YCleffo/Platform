<?php

declare(strict_types=1);

namespace ControlPlane\Analytics\Site;

interface SiteMetricProvider
{
    public function code(): string;

    public function validate(string $counter, ?string $property): void;

    /** @return array{totals:array<string, int>, timeline:list<array<string, mixed>>, sources:list<array<string, mixed>>, pages:list<array<string, mixed>>} */
    public function report(string $counter, ?string $property, #[\SensitiveParameter] string $credential, string $from, string $until): array;
}
