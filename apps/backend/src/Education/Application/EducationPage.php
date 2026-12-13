<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Activity\Application\ActivityPayload;

/**
 * Shared response shaping for Education collections, people projections and activity payloads.
 *
 * @psalm-type NamedPerson = array{name:string, ...<string,mixed>}
 */
final class EducationPage
{
    /**
     * Normalize named columns and timestamps consistently for family projections.
     *
     * @param list<array<array-key,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function familyRows(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            $item = [];
            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    $item[$key] = str_ends_with($key, 'At') && is_string($value)
                        ? (new \DateTimeImmutable($value))->format(DATE_ATOM)
                        : $value;
                }
            }
            $items[] = $item;
        }
        return $items;
    }

    /**
     * @template TItem of array<string,mixed>
     * @param list<TItem> $items
     * @return array{items:list<TItem>,limit:50,offset:int,nextOffset:?int}
     */
    public static function page(array $items, int $offset): array
    {
        return [
            'items' => array_slice($items, 0, 50),
            'limit' => 50,
            'offset' => $offset,
            'nextOffset' => count($items) > 50 ? $offset + 50 : null,
        ];
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array{items:list<array<string,mixed>>,limit:50,offset:int,nextOffset:?int}
     */
    public static function resourcePage(EducationAccess $access, Scope $scope, array $items, int $offset, string $type): array
    {
        $page = self::page($items, $offset);
        $page['items'] = array_values(array_filter(
            array_slice($items, 0, 50),
            fn(array $row): bool => $access->resourceAllowed($scope->personId, $type, (string) $row['id']),
        ));
        return $page;
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return list<NamedPerson>
     */
    public static function namedPeople(EducationAccess $access, Scope $scope, array $items): array
    {
        $visible = [];
        foreach ($items as $item) {
            $personId = (string) $item['personId'];
            if (!$access->member($personId, $scope->organizationId)) {
                continue;
            }
            if (isset($item['id']) && !$access->resourceAllowed($personId, 'student', (string) $item['id'])) {
                continue;
            }
            $name = $access->personName($personId);
            if ($name !== null) {
                $visible[] = [...$item, 'name' => $name];
            }
        }
        return $visible;
    }

    /**
     * @param array<array-key,mixed> $query
     * @param callable(int):list<array<string,mixed>> $load
     * @return array{items:list<NamedPerson>,limit:50,offset:int,nextOffset:?int}
     */
    public static function studentsPage(
        EducationAccess $access,
        Scope $scope,
        int $offset,
        array $query,
        callable $load,
    ): array {
        $search = self::optionalText($query['q'] ?? null, 160);
        $scan = $search === null ? $offset : 0;
        $remaining = $offset;
        $rows = [];
        do {
            $page = self::page($load($scan), $scan);
            $page['items'] = self::namedPeople($access, $scope, $page['items']);
            if ($search === null) {
                return $page;
            }

            // Search offsets count only visible matches. The extra match determines nextOffset.
            foreach ($page['items'] as $student) {
                if (mb_stripos($student['name'], $search) === false && stripos((string) $student['id'], $search) === false) {
                    continue;
                }
                if ($remaining > 0) {
                    $remaining--;
                    continue;
                }
                $rows[] = $student;
                if (count($rows) > $page['limit']) {
                    break 2;
                }
            }
            $scan = $page['nextOffset'];
        } while ($scan !== null);

        return self::page($rows, $offset);
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $fields
     * @return array<string,mixed>
     */
    public static function jsonFields(array $row, array $fields): array
    {
        foreach ($fields as $field) {
            if (is_string($row[$field] ?? null)) {
                $row[$field] = json_decode((string) $row[$field], true) ?? $row[$field];
            }
        }
        return $row;
    }

    public static function optionalText(mixed $value, int $maximum): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = Input::text($value, $maximum, false);
        return $text === '' ? null : $text;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function activityAssignmentPayload(array $row): array
    {
        $row = self::jsonFields($row, ['config', 'completion']);
        $activityCode = $row['activityCode'] ?? null;
        if (is_string($activityCode)) {
            $row['config'] = ActivityPayload::assoc($row['config'] ?? null);
        }
        // These settings are JSON objects even when they have no properties.
        foreach (['config', 'completion'] as $field) {
            if (($row[$field] ?? null) === []) {
                $row[$field] = (object) [];
            }
        }
        return $row;
    }
}
