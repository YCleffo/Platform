<?php

declare(strict_types=1);

namespace App\DeviceManagement\Infrastructure;

use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Infrastructure\SubjectRetention;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class DeviceRetention extends SubjectRetention
{
    public function __construct(
        ConnectionInterface $db,
        ProcessingPurposeRegistry $purposes,
        RetentionPolicyRegistry $policies,
        private DevicePrivacyReferences $references,
    ) {
        parent::__construct($db, $purposes, $policies);
    }

    public function category(): string
    {
        return 'device';
    }

    public function resourceType(): string
    {
        return 'device.account';
    }

    protected function subjects(int $limit, ?string $subject): array
    {
        return $this->references->subjects($limit, $subject);
    }
}
