<?php

declare(strict_types=1);

namespace App\Core\AccountSettings\Application;

use App\Core\Client\Domain\ClientContext;
use App\Core\Privacy\Application\PrivacyResourceUsePolicy;
use App\Core\Security\Application\SecurityAction;
use App\Core\Security\Application\SecurityAuditCommand;
use App\Core\Security\Application\SecurityAuditService;
use Yiisoft\Db\Connection\ConnectionInterface;
use DomainException;
use RuntimeException;

final readonly class AccountSettingsService
{
    public function __construct(
        private AccountSettingsRepository $repository,
        private SettingsSchemaRegistry $registry,
        private SecurityAuditService $audit,
        private ConnectionInterface $db,
        private PrivacyResourceUsePolicy $privacy,
        /** @var list<AccountSettingsObserver> */
        private array $observers = [],
    ) {}

    public function get(string $accountId): AccountSettings
    {
        $this->assertAllowed($accountId);
        $stored = $this->repository->find($accountId);
        /** @var array<string, mixed> $storedSettings */
        $storedSettings = $stored?->settings ?? [];
        return new AccountSettings(
            $this->registry->effective($storedSettings, $stored?->schemaVersion ?? $this->registry->schemaVersion()),
            $this->registry->schemaVersion(),
        );
    }

    /**
     * People who turned a boolean setting on. A setting that is restricted or cannot be read counts as off.
     *
     * @param list<string> $personIds
     * @return list<string>
     */
    public function peopleWithEnabled(string $path, array $personIds): array
    {
        $accounts = [];
        foreach ($this->repository->findForPeople($personIds) as $personId => $stored) {
            try {
                $settings = $this->registry->effective($stored->settings, $stored->schemaVersion);
            } catch (RuntimeException) {
                continue;
            }
            if ((SettingsSchemaRegistry::flatten($settings)[$path] ?? null) === true) {
                $accounts[$stored->accountId] = $personId;
            }
        }
        return array_values($this->privacy->allowedResources($accounts, 'core.account_settings', 'preferences'));
    }

    /** @param array<string, mixed> $patch */
    public function patch(string $accountId, array $patch, ClientContext $context): AccountSettings
    {
        $this->assertAllowed($accountId);
        $patch = $this->registry->validatePatch($patch);
        /** @var list<string> $changedPaths */
        $changedPaths = [];
        $updated = $this->db->transaction(function () use ($accountId, $patch, $context, &$changedPaths): AccountSettings {
            $stored = $this->repository->findForUpdate($accountId);
            /** @var array<string, mixed> $storedSettings */
            $storedSettings = $stored?->settings ?? [];
            $before = $this->registry->upgradeStored(
                $storedSettings,
                $stored?->schemaVersion ?? $this->registry->schemaVersion(),
            );
            $after = $this->registry->applyPatch($before, $patch);
            if ($after !== $before || ($stored !== null && $stored->schemaVersion !== $this->registry->schemaVersion())) {
                $this->repository->save($accountId, $after, $this->registry->schemaVersion());
                $changedPaths = self::auditChangedPaths($before, $after);
                $this->audit->record(new SecurityAuditCommand(
                    action: SecurityAction::ACCOUNT_SETTINGS_UPDATED,
                    actorAccountId: $accountId,
                    resourceType: 'core.account_settings',
                    resourceId: $accountId,
                    requestId: $context->requestId,
                    ipAddress: $context->ipAddress,
                    userAgent: $context->userAgent,
                    metadata: ['changedPaths' => $changedPaths],
                ));
            }
            return new AccountSettings(
                $this->registry->effective($after),
                $this->registry->schemaVersion(),
            );
        });
        if ($changedPaths !== []) {
            foreach ($this->observers as $observer) {
                $observer->accountSettingsChanged($accountId, $changedPaths);
            }
        }
        return $updated;
    }

    private function assertAllowed(string $accountId): void
    {
        $subject = $this->db->createCommand(<<<'SQL'
            SELECT person_id::text FROM core.accounts
            WHERE id = CAST(:id AS uuid) AND account_type = 'human'
            SQL, [':id' => $accountId])->queryScalar();
        if (is_string($subject) && !$this->privacy->allowed(
            $subject,
            'core.account_settings',
            $accountId,
            'preferences',
        )) {
            throw new DomainException('Account settings processing is restricted.');
        }
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<string>
     */
    private static function auditChangedPaths(array $before, array $after): array
    {
        $beforeFlat = SettingsSchemaRegistry::flatten($before);
        $afterFlat = SettingsSchemaRegistry::flatten($after);
        $paths = [];
        foreach (array_unique([...array_keys($beforeFlat), ...array_keys($afterFlat)]) as $path) {
            $old = $beforeFlat[$path] ?? null;
            $new = $afterFlat[$path] ?? null;
            if ($old !== $new) {
                $paths[] = $path;
            }
        }
        return $paths;
    }
}
