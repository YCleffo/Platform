<?php

declare(strict_types=1);

namespace App\Core\Account\Application;

use App\Core\Time\Application\ClockInterface;

final readonly class GetAccount
{
    public function __construct(
        private AccountRepository $repository,
        private AccountSecurityRepository $security,
        private ClockInterface $clock,
    ) {}

    public function activePersonId(string $accountId): ?string
    {
        $state = $this->security->findSecurityState($accountId);
        return $state !== null && $state->allowsHumanAuthentication($this->clock->now()) ? $state->personId : null;
    }

    /** @psalm-assert-if-true non-empty-string $personId */
    public function matchesActivePerson(string $accountId, ?string $personId): bool
    {
        return $personId !== null && $personId !== '' && $this->activePersonId($accountId) === $personId;
    }

    public function execute(string $id): ?AccountView
    {
        return $this->repository->findById($id);
    }
}
