<?php

declare(strict_types=1);

namespace App\Core\Organization\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\OffsetPagination;
use App\Api\Shared\Uuid;
use App\Core\Organization\Application\OrganizationPageQuery;
use Yiisoft\Input\Http\InputValidationException;
use Yiisoft\Validator\Result;

final class OrganizationInput
{
    /** @param array<array-key, mixed> $query */
    public static function page(array $query): OrganizationPageQuery
    {
        $pagination = OffsetPagination::fromQuery($query + ['limit' => 25]);
        $result = new Result();
        $search = $query['q'] ?? '';
        $sort = $query['sort'] ?? 'code';
        $direction = $query['direction'] ?? 'asc';
        if (!is_string($search) || !mb_check_encoding($search, 'UTF-8') || mb_strlen($search) > 160
            || preg_match('/[\x00-\x1F\x7F]/', $search)) {
            $result->addError(ApiMessage::VALIDATION_STRING, valuePath: ['q']);
        }
        if (!in_array($sort, OrganizationPageQuery::SORT_KEYS, true)) {
            $result->addError(ApiMessage::VALIDATION_STRING, valuePath: ['sort']);
        }
        if (!in_array($direction, ['asc', 'desc'], true)) {
            $result->addError(ApiMessage::VALIDATION_STRING, valuePath: ['direction']);
        }
        self::check($result);

        return new OrganizationPageQuery(
            $pagination->limit,
            $pagination->offset,
            trim((string) $search),
            (string) $sort,
            $direction === 'desc',
        );
    }

    /** @return array{code: string, name: string} */
    public static function organization(mixed $body): array
    {
        $data = self::body($body, ['code', 'name']);
        $result = new Result();
        $code = $data['code'] ?? null;
        $name = $data['name'] ?? null;
        if (!is_string($code) || preg_match('/^[a-z0-9]+([._-][a-z0-9]+)*$/D', $code) !== 1 || strlen($code) > 120) {
            $result->addError(ApiMessage::VALIDATION_STRING, valuePath: ['code']);
        }
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            $result->addError(ApiMessage::VALIDATION_STRING, valuePath: ['name']);
        }
        self::check($result);
        return ['code' => (string) $code, 'name' => trim((string) $name)];
    }

    public static function member(mixed $body): string
    {
        $data = self::body($body, ['personId']);
        $result = new Result();
        $personId = $data['personId'] ?? null;
        if (!is_string($personId) || !Uuid::isValid($personId)) {
            $result->addError(ApiMessage::VALIDATION_STRING, valuePath: ['personId']);
        }
        self::check($result);
        /** @var string $personId */
        return $personId;
    }

    /** @param list<string> $allowed
     * @return array<string, mixed>
     */
    private static function body(mixed $body, array $allowed): array
    {
        $result = new Result();
        if (!is_array($body) || array_is_list($body)) {
            $result->addError(ApiMessage::VALIDATION_BODY_OBJECT_REQUIRED);
            throw new InputValidationException($result);
        }
        foreach (array_keys($body) as $key) {
            if (!in_array($key, $allowed, true)) {
                $result->addError(ApiMessage::VALIDATION_UNKNOWN_FIELD, valuePath: [(string) $key]);
            }
        }
        self::check($result);
        /** @var array<string, mixed> $body */
        return $body;
    }

    private static function check(Result $result): void
    {
        if (!$result->isValid()) {
            throw new InputValidationException($result);
        }
    }
}
