<?php

declare(strict_types=1);

namespace ControlPlane\Identity\Application;

use ControlPlane\Billing\Authorization\FinancialOperator;
use ControlPlane\Catalog\Authorization\CatalogOperator;
use ControlPlane\Privacy\ControlPrivacyOperator;
use Doctrine\DBAL\Connection;

/** Read the current operator assignments. Each business action checks its own authorization. */
final readonly class OperatorAccess
{
    public function __construct(
        private Connection $db,
        private ControlPrivacyOperator $privacy,
        private CatalogOperator $catalog,
    ) {}

    /** @return array{privacy:bool,finance:bool,catalog:bool} */
    public function permissions(string $userId): array
    {
        return [
            'privacy' => $this->privacy->isAuthorized($userId),
            'finance' => $this->finance($userId),
            'catalog' => $this->catalog->isAuthorized($userId),
        ];
    }

    public function finance(string $userId): bool
    {
        return FinancialOperator::isAuthorized($this->db, $userId);
    }
}
