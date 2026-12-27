<?php

declare(strict_types=1);

namespace App\Core\Person\Application;

final readonly class CreatePerson
{
    public function __construct(
        private PersonRepository $repository,
        private \Yiisoft\Db\Connection\ConnectionInterface $db,
        private \App\Core\Privacy\Application\PrivacyCollectionNoticeService $notices,
    ) {}

    public function execute(
        CreatePersonCommand $command,
        ?\App\Core\Auth\Application\AuthenticatedIdentity $operator = null,
        ?string $source = null,
    ): PersonView {
        return $this->db->transaction(function () use ($command, $operator, $source): PersonView {
            $person = $this->repository->create($command);
            if ($operator !== null) {
                $this->notices->collected($operator, $person->id, $source ?? 'administrator');
            }
            return $person;
        });
    }
}
