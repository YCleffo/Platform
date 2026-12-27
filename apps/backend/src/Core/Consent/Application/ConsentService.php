<?php

declare(strict_types=1);

namespace App\Core\Consent\Application;

use App\Core\Audit\Application\AuditService;
use App\Core\Audit\Application\WriteAuditEventCommand;
use App\Core\Privacy\Application\RepresentativeAuthorityPolicy;
use App\Core\Privacy\Application\LegalRepresentationService;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Time\Application\ClockInterface;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ConsentService
{
    public function __construct(
        private ConnectionInterface $db,
        private ConsentDefinitionRegistry $definitions,
        private RepresentativeAuthorityPolicy $representations,
        private ProcessingPurposeRegistry $purposes,
        private AuditService $audit,
        private ClockInterface $clock,
    ) {}

    /** Previous API sources recorded the server default even when the request was empty. */
    public static function hasReviewEvidence(string $source): bool
    {
        return !in_array($source, ['self_api', 'representative_service'], true);
    }

    public function list(string $accountId): array
    {
        $personId = $this->personForAccount($accountId);
        $definitions = array_map(
            fn(ConsentDefinition $definition): array => $definition->toArray(
                $this->purposes->get($definition->purposeCode)?->representativeAllowed ?? false,
            ),
            $this->definitions->all(),
        );
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT id::text, consent_code, purpose_code, document_version,
                   encode(document_sha256, 'hex') AS document_sha256,
                   locale, source, granted_at, withdrawn_at
            FROM core.privacy_consents
            WHERE subject_person_id = CAST(:person AS uuid) AND legacy_record = false
            ORDER BY granted_at DESC, id DESC
            SQL, [':person' => $personId])->queryAll();
        $current = [];
        foreach ($rows as $row) {
            $code = (string) $row['consent_code'];
            if (isset($current[$code])) {
                continue;
            }
            $row['current'] = $this->current($row);
            $current[$code] = $row;
        }
        return ['definitions' => $definitions, 'consents' => array_values($current)];
    }

    /**
     * Read the consent rows in the caller's transaction. A replacement or a rollback
     * takes effect together with the evidence, without releasing independent blocks.
     * @param list<string> $subjects
     * @param list<string> $purposes
     * @return array<string,true>
     */
    public function missingReviewedConsent(array $subjects, array $purposes): array
    {
        if ($subjects === [] || $purposes === []) {
            return [];
        }
        $missing = array_fill_keys($subjects, array_fill_keys($purposes, true));
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT requested.id AS subject, c.consent_code, c.purpose_code, c.document_version,
                encode(c.document_sha256, 'hex') AS document_sha256, c.source, c.withdrawn_at
            FROM jsonb_array_elements_text(CAST(:subjects AS jsonb)) requested(id)
            JOIN core.privacy_consents c ON c.subject_person_id=CAST(requested.id AS uuid)
            WHERE c.legacy_record=false AND c.withdrawn_at IS NULL
              AND c.purpose_code IN (SELECT jsonb_array_elements_text(CAST(:purposes AS jsonb)))
            SQL, [':subjects' => json_encode(array_keys($missing), JSON_THROW_ON_ERROR),
            ':purposes' => json_encode($purposes, JSON_THROW_ON_ERROR)])->queryAll();
        foreach ($rows as $row) {
            if ($this->current($row)) {
                unset($missing[(string) $row['subject']][(string) $row['purpose_code']]);
            }
        }
        return array_fill_keys(array_keys(array_filter($missing)), true);
    }

    /** @param array<array-key,mixed> $row */
    private function current(array $row): bool
    {
        $definition = $this->definitions->get((string) $row['consent_code']);
        return $row['withdrawn_at'] === null
            && $definition !== null && $definition->documentText !== null
            && self::hasReviewEvidence((string) $row['source'])
            && $row['purpose_code'] === $definition->purposeCode
            && $row['document_version'] === $definition->currentDocumentVersion
            && $row['document_sha256'] === $definition->currentDocumentSha256Hex;
    }

    /** @return array<string, mixed> */
    public function grant(string $accountId, string $code, string $locale, string $requestId, string $reviewedVersion, string $reviewedSha256): array
    {
        return $this->grantForSubject(
            $accountId,
            $this->personForAccount($accountId),
            $code,
            $locale,
            $requestId,
            representationId: null,
            reviewedVersion: $reviewedVersion,
            reviewedSha256: $reviewedSha256,
        );
    }

    /**
     * Internal representative operation. The actor is resolved from the account and the
     * supplied authority is checked under a row lock in the consent transaction.
     * @return array<string, mixed>
     */
    public function grantForSubject(
        string $actorAccountId,
        string $subjectPersonId,
        string $code,
        string $locale,
        string $requestId,
        ?string $representationId,
        string $reviewedVersion,
        string $reviewedSha256,
    ): array {
        $definition = $this->definitions->get($code) ?? throw new UnknownConsentException('Unknown consent code.');
        if ($definition->documentText === null
            || $reviewedVersion !== $definition->currentDocumentVersion
                || $reviewedSha256 !== $definition->currentDocumentSha256Hex) {
            throw new ConsentReviewMismatchException('The reviewed consent document is no longer available.');
        }
        return $this->db->transaction(function () use ($actorAccountId, $subjectPersonId, $definition, $locale, $requestId, $representationId): array {
            $actorPersonId = $this->personForAccount($actorAccountId);
            $this->lockSubject($subjectPersonId);
            $representative = $actorPersonId !== $subjectPersonId;
            if ($representative) {
                if (!$this->purposes->get($definition->purposeCode)?->representativeAllowed || $representationId === null) {
                    throw new DomainException('Representative consent is not allowed.');
                }
                $this->representations->assertActiveForAction($representationId, $subjectPersonId, $actorPersonId, 'privacy.consent.grant');
            } elseif ($representationId !== null) {
                throw new DomainException('Self consent cannot use representative authority.');
            }
            $active = $this->active($subjectPersonId, $definition);
            if ($active !== null) {
                if ($this->current($active)) {
                    $active['current'] = true;
                    return $active;
                }
                $this->withdrawRow((string) $active['id']);
                $this->record($actorAccountId, 'privacy.consent.withdrawn', (string) $active['id']);
            }
            $row = $this->db->createCommand(<<<'SQL'
                INSERT INTO core.privacy_consents
                    (granted_by_account_id, subject_person_id, granted_by_person_id, legal_representation_id,
                     consent_code, purpose_code, document_version, document_sha256, locale, source, request_id, granted_at)
                VALUES (CAST(:account AS uuid), CAST(:subject AS uuid), CAST(:actor_person AS uuid),
                        CAST(:representation AS uuid), :code, :purpose, :version, decode(:hash, 'hex'),
                        :locale, :source, CAST(:request_id AS uuid), CAST(:now AS timestamptz))
                RETURNING id::text, consent_code, purpose_code, document_version,
                          encode(document_sha256, 'hex') AS document_sha256, locale, source, granted_at, withdrawn_at
                SQL, [
                ':account' => $actorAccountId,
                ':subject' => $subjectPersonId,
                ':actor_person' => $actorPersonId,
                ':representation' => $representationId,
                ':code' => $definition->code,
                ':purpose' => $definition->purposeCode,
                ':version' => $definition->currentDocumentVersion,
                ':hash' => $definition->currentDocumentSha256Hex,
                ':locale' => $locale,
                ':source' => $representative ? 'reviewed_representative' : 'reviewed_self',
                ':request_id' => $requestId,
                ':now' => $this->clock->now()->format(DATE_ATOM),
            ])->queryOne();
            if (!is_array($row)) {
                throw new DomainException('Consent grant could not be recorded.');
            }
            $this->record($actorAccountId, 'privacy.consent.granted', (string) $row['id']);
            $row['current'] = true;
            return $row;
        });
    }

    public function withdraw(string $accountId, string $code): bool
    {
        $personId = $this->personForAccount($accountId);
        return $this->withdrawForSubject($accountId, $personId, $code);
    }

    public function withdrawForSubject(
        string $actorAccountId,
        string $subjectPersonId,
        string $code,
        ?string $representationId = null,
    ): bool {
        $definition = $this->definitions->get($code);
        if ($definition === null || !$definition->withdrawable) {
            throw new DomainException('Consent is unknown or cannot be withdrawn.');
        }
        return $this->db->transaction(function () use ($actorAccountId, $subjectPersonId, $definition, $representationId): bool {
            $actorPersonId = $this->personForAccount($actorAccountId);
            $this->lockSubject($subjectPersonId);
            if ($actorPersonId !== $subjectPersonId) {
                if (!$this->purposes->get($definition->purposeCode)?->representativeAllowed || $representationId === null) {
                    throw new DomainException('Representative consent withdrawal is not allowed.');
                }
                $this->representations->assertActiveForAction($representationId, $subjectPersonId, $actorPersonId, 'privacy.consent.withdraw');
            } elseif ($representationId !== null) {
                throw new DomainException('Self withdrawal cannot use representative authority.');
            }
            $active = $this->active($subjectPersonId, $definition);
            if ($active === null) {
                return false;
            }
            $this->withdrawRow((string) $active['id']);
            $this->record($actorAccountId, 'privacy.consent.withdrawn', (string) $active['id']);
            return true;
        });
    }

    /** Resolve the subject from the session-bound authority. Grant and withdrawal recheck scope under lock. */
    public function representedSubject(string $accountId, string $representationId, bool $childConsent = false): string
    {
        $subject = $this->db->createCommand(
            'SELECT subject_person_id::text, authority_type FROM core.legal_representations
             WHERE id = CAST(:id AS uuid) AND representative_person_id = CAST(:person AS uuid)',
            [':id' => $representationId, ':person' => $this->personForAccount($accountId)],
        )->queryOne();
        if (!is_array($subject)
            || ($childConsent && !in_array($subject['authority_type'], LegalRepresentationService::CHILD_CONSENT_AUTHORITIES, true))) {
            throw new DomainException('Representation is unavailable.');
        }
        return (string) $subject['subject_person_id'];
    }

    private function personForAccount(string $accountId): string
    {
        $person = $this->db->createCommand(<<<'SQL'
            SELECT person_id::text FROM core.accounts
            WHERE id = CAST(:id AS uuid) AND account_type = 'human' AND person_id IS NOT NULL
            SQL, [':id' => $accountId])->queryScalar();
        if (!is_string($person)) {
            throw new DomainException('A human Person is required for consent.');
        }
        return $person;
    }

    private function lockSubject(string $subjectPersonId): void
    {
        $id = $this->db->createCommand(
            'SELECT id FROM core.persons WHERE id = CAST(:id AS uuid) FOR UPDATE',
            [':id' => $subjectPersonId],
        )->queryScalar();
        if ($id === false || $id === null) {
            throw new DomainException('Consent subject does not exist.');
        }
    }

    /** @return array<string, mixed>|null */
    private function active(string $subjectPersonId, ConsentDefinition $definition): ?array
    {
        $row = $this->db->createCommand(<<<'SQL'
            SELECT id::text, consent_code, purpose_code, document_version,
                   encode(document_sha256, 'hex') AS document_sha256,
                   locale, source, granted_at, withdrawn_at
            FROM core.privacy_consents
            WHERE subject_person_id = CAST(:subject AS uuid)
              AND consent_code = :code AND purpose_code = :purpose
              AND withdrawn_at IS NULL AND legacy_record = false
            FOR UPDATE
            SQL, [':subject' => $subjectPersonId, ':code' => $definition->code, ':purpose' => $definition->purposeCode])->queryOne();
        return is_array($row) ? $row : null;
    }

    private function withdrawRow(string $id): void
    {
        $this->db->createCommand(<<<'SQL'
            UPDATE core.privacy_consents SET withdrawn_at = GREATEST(CAST(:now AS timestamptz), granted_at)
            WHERE id = CAST(:id AS uuid) AND withdrawn_at IS NULL
            SQL, [':id' => $id, ':now' => $this->clock->now()->format(DATE_ATOM)])->execute();
    }

    private function record(string $accountId, string $action, string $id): void
    {
        $this->audit->record(new WriteAuditEventCommand(
            actorType: 'account',
            actorAccountId: $accountId,
            action: $action,
            resourceType: 'core.privacy_consent',
            resourceId: $id,
        ));
    }
}
