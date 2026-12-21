<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Workspace\Domain\WorkspaceAccess;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WorkspacePreferencesService
{
    public function __construct(
        private ConnectionInterface $db,
        private WorkspaceAccess $access,
        private WorkspaceAudit $audit,
    ) {}

    /** @return array{preferences: array<string, mixed>, items: list<array<string, mixed>>} */
    public function getAll(AuthenticatedIdentity $identity, ?string $organizationId): array
    {
        $orgId = $this->authorizedOrganization($identity, $organizationId);

        $rows = $this->db->createCommand(
            'SELECT key, organization_id::text AS "organizationId", value::text AS "valueJson", updated_at::text AS "updatedAt"
             FROM workspace.preferences
             WHERE account_id = CAST(:account AS uuid)
               AND (organization_id = CAST(:org AS uuid) OR organization_id IS NULL)
             ORDER BY (organization_id IS NULL) ASC, key ASC',
            [':account' => $identity->accountId, ':org' => $orgId],
        )->queryAll();

        $preferences = [];
        $items = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $k = (string) $r['key'];
            $decoded = json_decode((string) ($r['valueJson'] ?? 'null'), true);
            if (!array_key_exists($k, $preferences)) {
                $preferences[$k] = $decoded;
            }
            $items[] = [
                'key' => $k,
                'organizationId' => $r['organizationId'],
                'value' => $decoded,
                'updatedAt' => (string) $r['updatedAt'],
            ];
        }

        return ['preferences' => $preferences, 'items' => $items];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function set(AuthenticatedIdentity $identity, ?string $organizationId, array $input): array
    {
        $this->apply($identity, $organizationId, $input);
        return $this->getAll($identity, $organizationId);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function apply(AuthenticatedIdentity $identity, ?string $organizationId, array $input): array
    {
        $orgId = $this->authorizedOrganization($identity, $organizationId);
        if ($orgId === null && ($input['scope'] ?? null) !== 'global') {
            throw new HttpError(400, 'missing_organization_header');
        }

        $rawKey = $input['key'] ?? null;
        $key = is_string($rawKey) ? trim($rawKey) : '';
        if ($key === '' || strlen($key) > 120 || preg_match('/\A[a-zA-Z0-9._-]+\z/', $key) !== 1) {
            throw new HttpError(422, 'invalid_preference_key');
        }
        $scopeOrg = ($input['scope'] ?? 'organization') === 'global' ? null : $orgId;
        $value = $input['value'] ?? null;
        return $this->db->transaction(function () use ($identity, $scopeOrg, $key, $value): array {
            // PostgreSQL returns the exact row displaced by this write, including
            // an insert racing another tab. JSON null differs from no prior row.
            $row = $this->db->createCommand(
                "INSERT INTO workspace.preferences AS preference (account_id, organization_id, key, value, updated_at)
                 VALUES (CAST(:account AS uuid), CAST(:org AS uuid), :key, CAST(:value AS jsonb), clock_timestamp())
                 ON CONFLICT (account_id, organization_id, key) DO UPDATE SET
                    value = EXCLUDED.value,
                    updated_at = GREATEST(clock_timestamp(), preference.updated_at + interval '1 microsecond')
                 RETURNING old.value::text AS \"previousJson\", new.id::text AS \"preferenceId\",
                           new.updated_at::text AS \"updatedAt\"",
                [
                    ':account' => $identity->accountId, ':org' => $scopeOrg, ':key' => $key,
                    ':value' => json_encode($value, JSON_THROW_ON_ERROR),
                ],
            )->queryOne();
            if (!is_array($row)) {
                throw new HttpError(500, 'preference_write_failed');
            }
            $this->recordChange($identity, $scopeOrg);
            return [
                'key' => $key,
                'scopeOrg' => $scopeOrg,
                'value' => $value,
                'previousExisted' => $row['previousJson'] !== null,
                'previousValue' => json_decode((string) ($row['previousJson'] ?? 'null'), true, flags: JSON_THROW_ON_ERROR),
                'preferenceId' => (string) $row['preferenceId'],
                'updatedAt' => (string) $row['updatedAt'],
            ];
        });
    }

    /** @param array<string,mixed> $result */
    public function undo(AuthenticatedIdentity $identity, string $organizationId, array $result): void
    {
        $orgId = $this->authorizedOrganization($identity, $organizationId);
        $scopeOrg = $result['scopeOrg'] ?? null;
        if (!array_key_exists('scopeOrg', $result) || ($scopeOrg !== null && (!is_string($scopeOrg) || $orgId === null || strcasecmp($scopeOrg, $orgId) !== 0))
            || !is_string($result['key'] ?? null) || !is_string($result['preferenceId'] ?? null)
            || !is_string($result['updatedAt'] ?? null) || !is_bool($result['previousExisted'] ?? null)
            || !array_key_exists('value', $result) || !array_key_exists('previousValue', $result)) {
            throw new HttpError(409, 'operation_conflict');
        }

        $params = [
            ':account' => $identity->accountId, ':org' => $scopeOrg, ':key' => $result['key'],
            ':id' => $result['preferenceId'], ':updated' => $result['updatedAt'],
            ':expected' => json_encode($result['value'], JSON_THROW_ON_ERROR),
        ];
        $sql = 'DELETE FROM workspace.preferences';
        if ($result['previousExisted']) {
            $sql = "UPDATE workspace.preferences SET value=CAST(:previous AS jsonb),
                       updated_at=GREATEST(clock_timestamp(), updated_at + interval '1 microsecond')";
            $params[':previous'] = json_encode($result['previousValue'], JSON_THROW_ON_ERROR);
        }
        // The row id protects deletion and recreation. The timestamp also
        // distinguishes a newer write that restored the same value.
        $sql .= ' WHERE id=CAST(:id AS uuid) AND account_id=CAST(:account AS uuid)
                   AND organization_id IS NOT DISTINCT FROM CAST(:org AS uuid) AND key=:key
                   AND updated_at=CAST(:updated AS timestamptz) AND value=CAST(:expected AS jsonb)';
        $this->db->transaction(function () use ($sql, $params, $identity, $scopeOrg): void {
            if ($this->db->createCommand($sql, $params)->execute() !== 1) {
                throw new HttpError(409, 'operation_conflict');
            }
            $this->recordChange($identity, $scopeOrg);
        });
    }

    private function recordChange(AuthenticatedIdentity $identity, ?string $orgId): void
    {
        $this->audit->record(
            action: 'workspace.preference.updated',
            actorAccountId: $identity->accountId,
            resourceType: 'workspace.preference',
            resourceId: $identity->accountId,
            metadata: $orgId === null ? [] : ['organizationId' => $orgId],
        );
    }

    private function authorizedOrganization(AuthenticatedIdentity $identity, ?string $organizationId): ?string
    {
        if ($organizationId === null) {
            if ($identity->personId === null || $identity->personId === '') {
                throw new HttpError(403, 'access_denied');
            }
            return null;
        }
        $this->access->assertAccess($identity, $organizationId);
        return RealtimeService::assertUuid($organizationId, 'organizationId');
    }
}
