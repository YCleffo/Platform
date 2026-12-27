<?php

declare(strict_types=1);

namespace App\Core\Person\Application;

final readonly class UpdatePerson
{
    public function __construct(
        private PersonRepository $repository,
        private \Yiisoft\Db\Connection\ConnectionInterface $db,
        private \App\Core\Privacy\Application\PrivacyCollectionNoticeService $notices,
    ) {}

    public function execute(
        UpdatePersonCommand $command,
        ?\App\Core\Auth\Application\AuthenticatedIdentity $operator = null,
    ): ?PersonView {
        return $this->db->transaction(function () use ($command, $operator): ?PersonView {
            $person = $this->repository->update($command);
            if ($person !== null && $operator !== null) {
                $this->notices->collected($operator, $person->id, 'administrator_update');
            }
            return $person;
        });
    }
}
