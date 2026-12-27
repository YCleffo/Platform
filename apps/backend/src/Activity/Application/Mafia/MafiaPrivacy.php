<?php

declare(strict_types=1);

namespace App\Activity\Application\Mafia;

use App\Core\Privacy\Application\ModulePersonalDataContributor;
use App\Core\Privacy\Application\PagedPersonalDataContributor;
use App\Core\Privacy\Application\PersonalDataErasureHandler;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\PersonalDataSection;
use App\Core\Privacy\Application\PagedRetentionCandidateContributor;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\ProcessingRestrictionContributor;
use App\Core\Privacy\Application\RetentionResourceInventory;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Domain\RetentionCandidate;
use App\Core\Privacy\Domain\RetentionCursor;
use DateTimeImmutable;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Activity owns the game records independently of the Education workspace. */
final readonly class MafiaPrivacy implements
    ModulePersonalDataContributor,
    PagedPersonalDataContributor,
    PersonalDataErasureHandler,
    RetentionResourceInventory,
    PagedRetentionCandidateContributor,
    ProcessingRestrictionContributor
{
    public const RESOURCE = 'activity.mafia';

    public function __construct(
        private ConnectionInterface $db,
        private ProcessingPurposeRegistry $purposes,
        private RetentionPolicyRegistry $policies,
        private MafiaService $games,
    ) {}

    public function category(): string
    {
        return 'activity';
    }

    public function resourceIds(string $subjectPersonId): array
    {
        return $this->owns($subjectPersonId, $subjectPersonId) ? [$subjectPersonId] : [];
    }

    public function code(): string
    {
        return self::RESOURCE;
    }

    public function resourceType(): string
    {
        return self::RESOURCE;
    }

    public function categories(): array
    {
        return ['activity'];
    }

    public function isInstalled(): bool
    {
        return $this->db->createCommand("SELECT 1 WHERE to_regclass('activity.mafia_games') IS NOT NULL")->queryScalar() !== false;
    }

    public function collect(PersonalDataExportContext $context): PersonalDataSection
    {
        $records = [];
        foreach ($this->pages($context) as $page) {
            array_push($records, ...$page->records);
        }
        return new PersonalDataSection($this->code(), $this->categories(), $records);
    }

    /** Only the subject's own assignments and choices, never the full game state or other people's names. */
    public function pages(PersonalDataExportContext $context): iterable
    {
        $offset = 0;
        do {
            /** @var list<array<string,mixed>> $records */
            $records = $this->db->createCommand(<<<'SQL'
                SELECT g.id::text AS "gameId", g.organization_id::text AS "organizationId",
                       g.mode, g.phase, g.winner, g.created_at::text AS "createdAt",
                       CASE WHEN g.host_person_id = CAST(:subject AS uuid) THEN 'host' ELSE 'player' END AS "participation",
                       CASE WHEN g.host_person_id = CAST(:subject AS uuid) THEN g.title END AS title,
                       p.role, p.alive, p.withdrawn,
                       COALESCE((
                           SELECT jsonb_agg(jsonb_build_object(
                               'round', v.round, 'phase', v.phase, 'targetId', v.target_id
                           ) ORDER BY v.round, v.phase)
                           FROM activity.mafia_votes v
                           WHERE v.organization_id = p.organization_id AND v.game_id = p.game_id AND v.voter_id = p.id
                       ), '[]'::jsonb)::text AS votes
                FROM activity.mafia_games g
                LEFT JOIN activity.mafia_players p ON p.organization_id = g.organization_id
                    AND p.game_id = g.id AND p.person_id = CAST(:subject AS uuid)
                WHERE g.host_person_id = CAST(:subject AS uuid) OR p.id IS NOT NULL
                ORDER BY g.created_at, g.id LIMIT 200 OFFSET :offset
                SQL, [':subject' => $context->subjectPersonId, ':offset' => $offset])->queryAll();
            $records = array_map(static function (array $record): array {
                $record['votes'] = json_decode((string) $record['votes'], true, flags: JSON_THROW_ON_ERROR);
                return $record;
            }, $records);
            if ($records !== [] || $offset === 0) {
                yield new PersonalDataSection($this->code(), $this->categories(), $records);
            }
            $offset += count($records);
        } while (count($records) === 200);
    }

    public function supportsPurpose(string $purposeCode): bool
    {
        $purpose = $this->purposes->get($purposeCode);
        return $purpose !== null && in_array('activity', $purpose->dataCategories, true)
            && $this->policies->get($purpose->retentionPolicyCode) !== null;
    }

    public function candidates(int $limit, ?string $subjectPersonId = null, ?RetentionCursor $after = null): iterable
    {
        if ($limit < 1 || !$this->isInstalled()) {
            return;
        }
        /** @var list<array{person_id:string,created_at:?string}> $rows */
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT person_id::text, max(created_at)::text AS created_at
            FROM (
                SELECT host_person_id AS person_id, created_at FROM activity.mafia_games
                UNION ALL
                SELECT p.person_id, g.created_at FROM activity.mafia_players p
                JOIN activity.mafia_games g ON g.organization_id = p.organization_id AND g.id = p.game_id
                WHERE p.person_id IS NOT NULL
                UNION ALL
                SELECT person_id, NULL FROM activity.mafia_commands
            ) AS subjects
            WHERE CAST(:subject AS uuid) IS NULL OR person_id = CAST(:subject AS uuid)
            GROUP BY person_id ORDER BY person_id LIMIT :limit
            SQL, [':subject' => $subjectPersonId, ':limit' => $limit])->queryAll();
        $purposes = $this->purposes->retentionCodes();
        foreach ($rows as $row) {
            foreach ($purposes as $purposeCode) {
                if ($after?->covers($row['person_id'], $purposeCode)) {
                    continue;
                }
                $purpose = $this->purposes->get($purposeCode);
                if ($purpose === null || !$this->supportsPurpose($purposeCode)) {
                    continue;
                }
                $policy = $this->policies->get($purpose->retentionPolicyCode);
                if ($policy === null) {
                    continue;
                }
                // A missing trigger is unknown. A game date never stands in for
                // withdrawal, account closure or the end of a relationship.
                $event = $policy->trigger === 'event_only' && $row['created_at'] !== null
                    ? new DateTimeImmutable($row['created_at']) : null;
                yield new RetentionCandidate(
                    $row['person_id'],
                    self::RESOURCE,
                    $row['person_id'],
                    $purposeCode,
                    $policy->code,
                    $policy->trigger,
                    $event,
                    $this->code(),
                );
                if (--$limit === 0) {
                    return;
                }
            }
        }
    }

    public function supports(string $scopeType, ?string $purposeCode, ?string $resourceType): bool
    {
        return ($scopeType === 'resource' && $resourceType === self::RESOURCE)
            || ($scopeType === 'purpose' && $purposeCode !== null && $this->supportsPurpose($purposeCode));
    }

    // The authoritative Core block is read by MafiaAccess on each HTTP and realtime operation.
    public function applyRestriction(string $blockId, string $subjectPersonId): void {}
    public function releaseRestriction(string $blockId, string $subjectPersonId): void {}

    public function supportsAction(string $action): bool
    {
        return $action === 'delete';
    }

    public function owns(string $subjectPersonId, string $resourceId): bool
    {
        return $resourceId === $subjectPersonId && $this->isInstalled()
            && $this->db->createCommand(<<<'SQL'
                SELECT 1 WHERE EXISTS (SELECT 1 FROM activity.mafia_games WHERE host_person_id = CAST(:subject AS uuid))
                    OR EXISTS (SELECT 1 FROM activity.mafia_players WHERE person_id = CAST(:subject AS uuid))
                    OR EXISTS (SELECT 1 FROM activity.mafia_commands WHERE person_id = CAST(:subject AS uuid))
                SQL, [':subject' => $subjectPersonId])->queryScalar() !== false;
    }

    public function reconcile(string $itemId): ?string
    {
        $result = $this->db->createCommand(
            'SELECT result FROM activity.privacy_receipts WHERE item_id = CAST(:item AS uuid)',
            [':item' => $itemId],
        )->queryScalar();
        return is_string($result) ? $result : null;
    }

    public function execute(string $subjectPersonId, string $resourceId, string $action, string $itemId): string
    {
        $subject = MafiaInput::uuid($subjectPersonId);
        $item = MafiaInput::uuid($itemId);
        if (!$this->supportsAction($action) || $resourceId !== $subject) {
            throw new DomainException('Unsupported Mafia erasure item.');
        }
        return $this->db->transaction(function () use ($subject, $item): string {
            $this->db->createCommand(
                'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
                [':key' => 'activity.mafia.erasure:' . $item],
            )->queryScalar();
            $existing = $this->reconcile($item);
            if ($existing !== null) {
                return $existing;
            }
            if (!$this->owns($subject, $subject)) {
                throw new DomainException('Mafia erasure subject unavailable.');
            }
            $this->games->eraseParticipant($subject);
            $this->db->createCommand(
                "INSERT INTO activity.privacy_receipts (item_id, result) VALUES (CAST(:item AS uuid), 'deleted')",
                [':item' => $item],
            )->execute();
            return 'deleted';
        });
    }
}
