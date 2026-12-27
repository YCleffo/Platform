<?php

declare(strict_types=1);

namespace App\Core\Settings\Application;

final readonly class FeatureFlag
{
    /** @param array<array-key, mixed> $config */
    public function __construct(
        public string $id,
        public ?string $moduleId,
        public ?string $moduleCode,
        public string $code,
        public bool $enabled,
        public int $rolloutPercent,
        public array $config,
        public ?string $description,
        public ?string $updatedByAccountId,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    /** @param array<array-key, mixed> $config */
    public static function validScopes(array $config): bool
    {
        foreach (['users', 'organizations'] as $scope) {
            if (!array_key_exists($scope, $config)) {
                continue;
            }
            if (!is_array($config[$scope])) {
                return false;
            }
            foreach ($config[$scope] as $id => $allowed) {
                if (!is_string($id) || strtolower($id) !== $id || !\App\Api\Shared\Uuid::isValid($id) || !is_bool($allowed)) {
                    return false;
                }
            }
        }
        return true;
    }

    public function matches(?string $subjectKey, ?string $organizationId): bool
    {
        if (!$this->enabled || !self::validScopes($this->config)) {
            return false;
        }
        foreach (['users' => $subjectKey, 'organizations' => $organizationId] as $scope => $id) {
            $values = $this->config[$scope] ?? null;
            $override = $id === null || !is_array($values) ? null : ($values[strtolower($id)] ?? null);
            if (is_bool($override)) {
                return $override;
            }
        }
        if ($this->rolloutPercent === 100) {
            return true;
        }
        if ($subjectKey === null || $this->rolloutPercent === 0) {
            return false;
        }

        $bucket = (int) hexdec(substr(hash('sha256', $this->code . "\0" . $subjectKey), 0, 8)) % 10_000;
        return $bucket < $this->rolloutPercent * 100;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'moduleCode' => $this->moduleCode,
            'code' => $this->code,
            'enabled' => $this->enabled,
            'rolloutPercent' => $this->rolloutPercent,
            'config' => $this->config,
            'description' => $this->description,
            'updatedByAccountId' => $this->updatedByAccountId,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
