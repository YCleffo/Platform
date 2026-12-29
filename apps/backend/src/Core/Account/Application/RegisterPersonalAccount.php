<?php

declare(strict_types=1);

namespace App\Core\Account\Application;

use App\Core\Client\Domain\ClientContext;
use App\Core\Internationalization\Application\TranslationService;
use App\Core\Organization\Application\OrganizationService;
use App\Core\Person\Application\CreatePerson;
use App\Core\Person\Application\CreatePersonCommand;
use App\Core\Rbac\Application\RoleRepository;
use RuntimeException;

/** Called only in the transaction that creates the verified identity binding. */
final readonly class RegisterPersonalAccount
{
    public function __construct(
        private CreatePerson $persons,
        private CreateAccount $accounts,
        private RoleRepository $roles,
        private OrganizationService $organizations,
        private TranslationService $translations,
    ) {}

    public function create(ClientContext $context): string
    {
        $person = $this->persons->execute(new CreatePersonCommand(
            givenName: '',
            familyName: '',
            middleName: null,
            displayName: null,
            birthDate: null,
            personalNamePending: true,
        ));
        $account = $this->accounts->execute(new CreateAccountCommand(
            accountType: 'human',
            personId: $person->id,
            label: null,
            externallyVerified: true,
        ));
        if ($account === null || !$this->roles->assignInitialMemberRole($account->id)) {
            throw new RuntimeException('Cannot initialize a personal account.');
        }
        $organization = $this->organizations->create(
            'personal-' . bin2hex(random_bytes(16)),
            $this->translations->translate('account.personal_workspace', $context->locale),
            $account->id,
        );
        if ($organization === null || $this->organizations->addMember($organization->id, $person->id, $account->id) === null) {
            throw new RuntimeException('Cannot initialize a personal workspace.');
        }
        return $account->id;
    }
}
