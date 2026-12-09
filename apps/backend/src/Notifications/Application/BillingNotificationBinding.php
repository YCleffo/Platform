<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use DomainException;

final readonly class BillingNotificationBinding
{
    private function __construct(
        public string $id,
        public string $deploymentId,
        public string $installationId,
        public string $organizationId,
        public string $accountId,
        public int $startCursor,
    ) {}

    public static function fromFeed(mixed $value): ?self
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            throw new DomainException('Invalid billing recipient.');
        }
        $ids = [];
        foreach (['binding_id', 'deployment_id', 'installation_id', 'organization_id', 'account_id'] as $key) {
            $id = $value[$key] ?? null;
            if (!is_string($id) || !self::isUuid($id)) {
                throw new DomainException('Invalid billing recipient identifier.');
            }
            $ids[] = $id;
        }
        $cursor = $value['start_cursor'] ?? null;
        if (!is_string($cursor) || preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/D', $cursor) !== 1) {
            throw new DomainException('Invalid billing recipient cursor.');
        }
        return new self($ids[0], $ids[1], $ids[2], $ids[3], $ids[4], (int) $cursor);
    }

    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/D', $value) === 1;
    }
}
