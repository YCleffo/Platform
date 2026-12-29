<?php

declare(strict_types=1);

namespace ControlPlane\Privacy;

/**
 * @phpstan-type SecuritySection array{sessions: list<array<string, mixed>>, mfa: list<array<string, mixed>>, passkeys: list<array<string, mixed>>}
 * @phpstan-type ExportSection list<array<string, mixed>>|SecuritySection
 */
interface PersonalDataContributor
{
    public function code(): string;

    /** @return ExportSection */
    public function export(string $controlUserId): array;
}
