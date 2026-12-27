<?php

declare(strict_types=1);

namespace App\Core\Account\Application;

/** Narrow account reads for authorized consumers joining their own rows in the same snapshot. */
final readonly class AccountReadProjection
{
    private const string ACTIVE = "a.status = 'active' AND a.archived_at IS NULL AND a.disabled_at IS NULL";

    private const string PEOPLE = 'a.person_id IN (SELECT jsonb_array_elements_text(CAST(:recipientPeople AS jsonb))::uuid)
        AND (CAST(:recipientAccount AS uuid) IS NULL OR a.id = CAST(:recipientAccount AS uuid))';

    /** @param array<non-empty-string,string|null> $params */
    private function __construct(public string $sql, public array $params) {}

    /** Null selects no account. A login lock does not change the account status. */
    public static function activeAccount(?string $accountId): self
    {
        return new self(
            'SELECT a.id, a.person_id FROM core.accounts a
             WHERE a.id = CAST(:activeAccountId AS uuid) AND ' . self::ACTIVE,
            [':activeAccountId' => $accountId],
        );
    }

    /**
     * Status-only mapping for already authorized people. A null account includes all of their active accounts.
     * @param list<string> $personIds
     */
    public static function activeForPeople(array $personIds, ?string $accountId): self
    {
        return new self(
            "SELECT a.id, a.person_id FROM core.accounts a WHERE a.status = 'active' AND " . self::PEOPLE,
            self::peopleParams($personIds, $accountId),
        );
    }

    /**
     * Verified addresses ranked by preference within each person. Consumers must still apply
     * per-account communication preferences before taking the best eligible address.
     * @param list<string> $personIds
     */
    public static function verifiedMemberEmails(string $organizationId, array $personIds, ?string $accountId): self
    {
        return new self(
            "SELECT a.id, a.person_id, a.locale, i.value AS email,
                    row_number() OVER (
                        PARTITION BY a.person_id ORDER BY (i.is_primary IS TRUE) DESC, i.verified_at DESC, a.created_at
                    ) AS email_rank
             FROM core.accounts a
             JOIN core.auth_identifiers i ON i.account_id = a.id
                AND i.identifier_type = 'email' AND i.verified_at IS NOT NULL
             JOIN core.organization_memberships m ON m.person_id = a.person_id
                AND m.organization_id = CAST(:memberOrg AS uuid) AND m.status = 'active' AND m.left_at IS NULL
             WHERE " . self::ACTIVE . ' AND ' . self::PEOPLE,
            [':memberOrg' => $organizationId, ...self::peopleParams($personIds, $accountId)],
        );
    }

    /**
     * @param list<string> $personIds
     * @return array<non-empty-string,string|null>
     */
    private static function peopleParams(array $personIds, ?string $accountId): array
    {
        return [':recipientPeople' => json_encode($personIds, JSON_THROW_ON_ERROR), ':recipientAccount' => $accountId];
    }
}
