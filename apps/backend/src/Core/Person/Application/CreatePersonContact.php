<?php

declare(strict_types=1);

namespace App\Core\Person\Application;

use App\Core\Privacy\Application\PrivacyResourceUsePolicy;
use DomainException;

final readonly class CreatePersonContact
{
    public function __construct(
        private PersonRepository $persons,
        private PersonContactRepository $contacts,
        private ContactNormalizer $normalizer,
        private PrivacyResourceUsePolicy $privacy,
        private \Yiisoft\Db\Connection\ConnectionInterface $db,
        private \App\Core\Privacy\Application\PrivacyCollectionNoticeService $notices,
    ) {}

    public function execute(
        CreatePersonContactCommand $command,
        ?\App\Core\Auth\Application\AuthenticatedIdentity $operator = null,
    ): ?PersonContactView {
        $person = $this->persons->findById($command->personId);
        if ($person === null || $person->status === 'archived') {
            return null;
        }
        if (!$this->privacy->allowed(
            $command->personId,
            'core.person_contact',
            $command->personId,
            'identity',
        )) {
            throw new DomainException('Person contact processing is restricted.');
        }

        return $this->db->transaction(function () use ($command, $operator): PersonContactView {
            $contact = $this->contacts->create(
                $command,
                $this->normalizer->normalize($command->contactType, $command->value),
            );
            if ($operator !== null) {
                $this->notices->collected($operator, $command->personId, 'administrator_contact');
            }
            return $contact;
        });
    }
}
