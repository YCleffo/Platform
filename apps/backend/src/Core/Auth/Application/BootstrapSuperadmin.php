<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

use App\Core\Account\Application\CreateAccount;
use App\Core\Account\Application\CreateAccountCommand;
use App\Core\Audit\Application\AuditService;
use App\Core\Audit\Application\WriteAuditEventCommand;
use App\Core\Internationalization\Application\SupportedLocales;
use App\Core\Person\Application\CreatePerson;
use App\Core\Person\Application\CreatePersonCommand;
use App\Core\Time\Domain\TimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class BootstrapSuperadmin
{
    public function __construct(
        private ConnectionInterface $db,
        private CreatePerson $persons,
        private CreateAccount $accounts,
        private AuthIdentifierNormalizer $normalizer,
        private PasswordHasherInterface $passwords,
        private SupportedLocales $supportedLocales,
        private AuditService $audit,
        private PasswordCredentialRepository $credentials,
    ) {}

    public function execute(
        string $email,
        string $givenName,
        string $familyName,
        string $requestedLocale,
        string $timezone,
        #[\SensitiveParameter]
        string $password,
    ): string {
        if (!PasswordPolicy::accepts($password)) {
            throw new \LengthException('Invalid password length.');
        }
        $normalizedEmail = $this->normalizer->normalize('email', $email);
        $locale = $this->supportedLocales->match($requestedLocale)?->tag ?? throw new \InvalidArgumentException('Invalid locale.');
        $timezone = (new TimeZone($timezone))->identifier;
        $hash = $this->passwords->hash($password);
        $algorithm = (string) (password_get_info($hash)['algoName'] ?? 'argon2id');

        return $this->db->transaction(function () use (
            $email,
            $normalizedEmail,
            $givenName,
            $familyName,
            $locale,
            $timezone,
            $hash,
            $algorithm,
        ): string {
            $roleId = $this->db->createCommand(
                "SELECT id::text FROM core.roles WHERE code = 'core.superadmin' FOR UPDATE",
            )->queryScalar();
            if (!is_string($roleId)) {
                throw new \RuntimeException('The core.superadmin role is missing.');
            }
            $exists = $this->db->createCommand(
                <<<'SQL'
                SELECT EXISTS (
                    SELECT 1
                    FROM core.account_roles ar
                    INNER JOIN core.accounts a ON a.id = ar.account_id
                    WHERE ar.role_id = CAST(:role_id AS uuid)
                      AND (ar.expires_at IS NULL OR ar.expires_at > now())
                      AND a.status = 'active'
                      AND a.disabled_at IS NULL
                      AND a.archived_at IS NULL
                )
                SQL,
                [':role_id' => $roleId],
            )->queryScalar();
            if ($exists === true || $exists === 't' || $exists === 1) {
                throw new \DomainException('An active super administrator already exists.');
            }

            $person = $this->persons->execute(new CreatePersonCommand($givenName, $familyName, null, null, null));
            $account = $this->accounts->execute(new CreateAccountCommand(
                accountType: 'human',
                personId: $person->id,
                label: trim($givenName . ' ' . $familyName),
                externallyVerified: true,
            ));
            $accountId = $account?->id ?? throw new \RuntimeException('Account creation failed.');
            $this->db->createCommand(
                <<<'SQL'
                UPDATE core.accounts SET locale=:locale, timezone=:timezone, approved_at=now()
                WHERE id=CAST(:account_id AS uuid)
                SQL,
                [':account_id' => $accountId, ':locale' => $locale, ':timezone' => $timezone],
            )->execute();
            $this->db->createCommand(
                <<<'SQL'
                INSERT INTO core.auth_identifiers (
                    account_id, identifier_type, value, normalized_value,
                    is_primary, can_login, can_recover, verified_at
                )
                VALUES (
                    CAST(:account_id AS uuid), 'email', :value, :normalized,
                    true, true, true, now()
                )
                SQL,
                [':account_id' => $accountId, ':value' => $email, ':normalized' => $normalizedEmail],
            )->execute();
            $this->credentials->saveHash($accountId, $hash, $algorithm);
            $this->db->createCommand(
                <<<'SQL'
                INSERT INTO core.account_roles (account_id, role_id)
                VALUES (CAST(:account_id AS uuid), CAST(:role_id AS uuid))
                SQL,
                [':account_id' => $accountId, ':role_id' => $roleId],
            )->execute();
            $this->audit->record(new WriteAuditEventCommand(
                actorType: 'system',
                actorAccountId: null,
                action: 'core.bootstrap.superadmin_created',
                resourceType: 'core.account',
                resourceId: $accountId,
                metadata: ['identifierType' => 'email'],
            ));

            return $accountId;
        });
    }
}
