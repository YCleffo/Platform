<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use UnexpectedValueException;

/** Validate values from untyped SQL results and persisted JSON before using them as domain data. */
final class PostgresValue
{
    public static function text(mixed $value): string
    {
        return is_string($value) ? $value : throw new UnexpectedValueException('Expected a text column.');
    }

    /** @return array<string,mixed> */
    public static function row(mixed $value): array
    {
        if (!is_array($value)) {
            throw new UnexpectedValueException('Expected a record.');
        }
        $row = [];
        foreach ($value as $key => $field) {
            if (!is_string($key)) {
                throw new UnexpectedValueException('Expected named fields.');
            }
            $row[$key] = $field;
        }
        return $row;
    }

    /** @return list<array<string,mixed>> */
    public static function rows(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new UnexpectedValueException('Expected a list of records.');
        }
        return array_map(self::row(...), $value);
    }
}
