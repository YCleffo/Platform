<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Shared\Application\HttpError;

/**
 * Shared typed payload normalization helpers for the Universal Activity Engine and its plugins.
 */
final class ActivityPayload
{
    /**
     * @param array<string, mixed> $query
     * @return array{int, int}
     */
    public static function pagination(array $query, int $maximum = 200): array
    {
        $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => PHP_INT_MAX - $maximum]]);
        $limit = filter_var($query['limit'] ?? $maximum, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maximum]]);
        if ($offset === false || $limit === false) {
            throw new HttpError(422, 'invalid_pagination');
        }
        return [$offset, $limit];
    }

    /**
     * A draft contains answers directly. A submitted attempt already has the
     * plugin envelope. Typing always consumes its text and timing at the root.
     *
     * @param array<string, mixed> $answers
     * @return array<string, mixed>
     */
    public static function draftSubmission(string $pluginCode, array $answers): array
    {
        return $pluginCode === 'platform-typing' || is_array($answers['answers'] ?? null)
            ? $answers
            : ['answers' => $answers];
    }

    /** @return array<string, mixed> */
    public static function decodeObject(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        return self::assoc($decoded);
    }

    /** @param array<string, mixed> $value */
    public static function encodeObject(array $value): string
    {
        return $value === [] ? '{}' : json_encode($value, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    public static function assoc(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = $v;
        }
        return $out;
    }

    /** @return list<string> */
    public static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_scalar($item)) {
                $out[] = (string) $item;
            }
        }
        return $out;
    }

    /** @return list<int> */
    public static function intList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_numeric($item)) {
                $out[] = (int) $item;
            }
        }
        return $out;
    }

    public static function normalizeRevealPolicy(mixed $policy): string
    {
        return is_string($policy) && in_array($policy, ['never', 'immediate', 'after_grading', 'deadline'], true)
            ? $policy
            : 'after_grading';
    }

    /**
     * @param array<string, mixed> $clientCfg
     * @return array<string, mixed>
     */
    public static function filterParticipantConfig(ActivityPluginInterface $plugin, array $clientCfg): array
    {
        $allowedKeys = $plugin->safeParticipantConfigKeys();
        if ($allowedKeys === [] || $clientCfg === []) {
            return [];
        }
        $filtered = array_intersect_key($clientCfg, array_flip($allowedKeys));
        $schema = $plugin->configSchema();
        $out = [];
        foreach ($filtered as $k => $v) {
            $rule = $schema[$k] ?? [];
            $type = $rule['type'] ?? null;
            if ($type === 'enum' && isset($rule['values']) && is_array($rule['values'])) {
                if (!in_array($v, $rule['values'], true)) {
                    continue;
                }
                $out[$k] = $v;
            } elseif ($type === 'integer') {
                if (!is_numeric($v)) {
                    continue;
                }
                $intVal = (int) $v;
                if (isset($rule['min']) && $intVal < (int) $rule['min']) {
                    $intVal = (int) $rule['min'];
                }
                if (isset($rule['max']) && $intVal > (int) $rule['max']) {
                    $intVal = (int) $rule['max'];
                }
                $out[$k] = $intVal;
            } elseif ($type === 'boolean') {
                $out[$k] = (bool) $v;
            } elseif ($type === 'string') {
                if (!is_string($v)) {
                    continue;
                }
                $maxLen = isset($rule['maxLength']) ? (int) $rule['maxLength'] : 2000;
                $out[$k] = mb_substr(trim($v), 0, $maxLen, 'UTF-8');
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $overrideCfg
     * @return array<string, mixed>
     */
    public static function filterAssignmentOverrideConfig(ActivityPluginInterface $plugin, array $overrideCfg): array
    {
        if ($overrideCfg === []) {
            return [];
        }
        $schemaKeys = array_keys($plugin->configSchema());
        $blocked = ['questions', 'answerKey', 'answer_key', 'explanations', '_answerKey', '_answerKeys', 'openPractice', 'examOnly'];
        $allowed = array_diff($schemaKeys, $blocked);
        return array_intersect_key($overrideCfg, array_flip($allowed));
    }
}
