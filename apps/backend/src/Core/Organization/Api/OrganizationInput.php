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
    /**
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $preferences
     */
    public static function page(array $query, array $preferences = []): OrganizationPageQuery
    {
        $savedPage = $preferences['collections.admin.organizations.pagination'] ?? null;
        $savedSort = $preferences['collections.admin.organizations.sort'] ?? null;
        $limit = is_array($savedPage) ? ($savedPage['size'] ?? null) : null;
        $offset = is_array($savedPage) ? ($savedPage['offset'] ?? null) : null;
        $key = is_array($savedSort) ? ($savedSort['key'] ?? null) : null;
        $order = is_array($savedSort) ? ($savedSort['direction'] ?? null) : null;
        $hasSavedSort = in_array($key, OrganizationPageQuery::SORT_KEYS, true)
            && in_array($order, ['asc', 'desc'], true);
        $pagination = OffsetPagination::fromQuery($query + [
            'limit' => in_array($limit, [10, 25, 50, 100], true) ? $limit : 25,
            'offset' => is_int($offset) && $offset > 0 && $offset <= 9_007_199_254_740_991 ? $offset : 0,
        ], withSearch: true);
        $result = new Result();
        $sort = $query['sort'] ?? ($hasSavedSort ? $key : 'code');
        $direction = $query['direction'] ?? (!isset($query['sort']) && $hasSavedSort ? $order : 'asc');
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
            $pagination->search,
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
