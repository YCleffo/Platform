<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Core\Privacy\Application\PagedRetentionCandidateContributor;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionResourceInventory as Contributor;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Domain\RetentionCandidate;
use App\Core\Privacy\Domain\RetentionCursor;
use App\Education\Application\Input;
use App\Notifications\Application\NotificationPrivacy;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Enumerates the optional Education workspace as one subject-owned resource. */
final readonly class RetentionCandidateContributor implements Contributor, PagedRetentionCandidateContributor
{
    public const array NOTIFICATION_CATEGORIES = ['homework', 'assessment', 'activity', 'schedule', 'family'];

    public function __construct(
        private ConnectionInterface $db,
        private ProcessingPurposeRegistry $purposes,
        private RetentionPolicyRegistry $policies,
        private NotificationPrivacy $notifications,
    ) {}

    public function category(): string
    {
        return 'education';
    }

    public function resourceIds(string $subjectPersonId): array
    {
        return $this->hasWorkspace($subjectPersonId) ? [$subjectPersonId] : [];
    }

    public function code(): string
    {
        return 'education.workspace_retention';
    }

    public function resourceType(): string
    {
        return 'education.workspace';
    }

    public function supportsPurpose(string $purposeCode): bool
    {
        $purpose = $this->purposes->get($purposeCode);
        return $purpose !== null
            && in_array('education', $purpose->dataCategories, true)
            && $this->policies->get($purpose->retentionPolicyCode) !== null;
    }

    public function candidates(int $limit, ?string $subjectPersonId = null, ?RetentionCursor $after = null): iterable
    {
        if ($limit < 1) {
            return [];
        }
        $subject = $subjectPersonId === null ? null : Input::uuid($subjectPersonId);
        if ($subject !== null && !$this->hasWorkspace($subject)) {
            return [];
        }
        $subjects = $subject === null ? $this->subjects($limit) : [$subject];
        $result = [];
        $purposes = $this->purposes->retentionCodes();
        foreach ($subjects as $personId) {
            foreach ($purposes as $purposeCode) {
                if ($after?->covers($personId, $purposeCode)) {
                    continue;
                }
                if (!$this->supportsPurpose($purposeCode)) {
                    continue;
                }
                $purpose = $this->purposes->get($purposeCode);
                /** @var \App\Core\Privacy\Domain\ProcessingPurposeDefinition $purpose */
                $policy = $this->policies->get($purpose->retentionPolicyCode);
                if ($policy === null) {
                    continue;
                }
                $result[] = new RetentionCandidate(
                    $personId,
                    $this->resourceType(),
                    $personId,
                    $purposeCode,
                    $policy->code,
                    $policy->trigger,
                    $this->triggeredAt($personId, $purposeCode, $policy->trigger),
                    $this->code(),
                );
                if (count($result) === $limit) {
                    return $result;
                }
            }
        }
        return $result;
    }

    /** @return list<string> */
    private function subjects(int $limit): array
    {
        /** @var list<string> $own */
        $own = $this->db->createCommand(<<<'SQL'
            SELECT person_id::text FROM (
                SELECT person_id FROM education.teachers
                UNION SELECT person_id FROM education.students
                UNION SELECT person_id FROM education.profiles
                UNION SELECT owner_person_id FROM education.groups
                UNION SELECT owner_person_id FROM education.lessons
                UNION SELECT owner_person_id FROM education.events
                UNION SELECT owner_person_id FROM education.files
                UNION SELECT owner_person_id FROM education.lesson_reports
                UNION SELECT guardian_person_id FROM education.student_guardians
                UNION SELECT guardian_person_id FROM education.parent_accounts
                UNION SELECT guardian_person_id FROM education.parent_invites
                UNION SELECT guardian_person_id FROM education.family_history
            ) subjects ORDER BY person_id LIMIT :limit
            SQL, [':limit' => $limit])->queryColumn();
        // Both sources return their own first IDs in the same order, so the merged head is the overall head.
        $subjects = array_values(array_unique([
            ...$own,
            ...$this->notifications->itemSubjects($limit, self::NOTIFICATION_CATEGORIES),
        ]));
        sort($subjects, SORT_STRING);
        return array_slice($subjects, 0, $limit);
    }

    private function hasWorkspace(string $subject): bool
    {
        return $this->db->createCommand(<<<'SQL'
            SELECT 1 FROM education.teachers WHERE person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.students WHERE person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.profiles WHERE person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.groups WHERE owner_person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.lessons WHERE owner_person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.events WHERE owner_person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.files WHERE owner_person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.lesson_reports WHERE owner_person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.student_guardians WHERE guardian_person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.parent_accounts WHERE guardian_person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.parent_invites WHERE guardian_person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 1 FROM education.family_history WHERE guardian_person_id = CAST(:subject AS uuid)
            LIMIT 1
            SQL, [':subject' => $subject])->queryScalar() !== false
            || $this->notifications->latestItemAt($subject, self::NOTIFICATION_CATEGORIES) !== null;
    }

    private function triggeredAt(string $subject, string $purposeCode, string $trigger): ?DateTimeImmutable
    {
        $value = match ($trigger) {
            'withdrawal' => $this->db->createCommand(<<<'SQL'
                SELECT max(withdrawn_at)::text FROM core.privacy_consents
                WHERE subject_person_id = CAST(:subject AS uuid) AND purpose_code = :purpose
                    AND legacy_record = false AND withdrawn_at IS NOT NULL
                SQL, [':subject' => $subject, ':purpose' => $purposeCode])->queryScalar(),
            'account_archived' => $this->db->createCommand(<<<'SQL'
                SELECT greatest(
                    (SELECT archived_at FROM core.persons WHERE id = CAST(:subject AS uuid)),
                    (SELECT max(archived_at) FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
                )::text
                SQL, [':subject' => $subject])->queryScalar(),
            'relationship_end' => $this->db->createCommand(<<<'SQL'
                SELECT max(left_at)::text FROM core.organization_memberships
                WHERE person_id = CAST(:subject AS uuid)
                SQL, [':subject' => $subject])->queryScalar(),
            'event_only' => $this->db->createCommand(<<<'SQL'
                SELECT greatest(
                    (SELECT max(created_at) FROM education.groups WHERE owner_person_id = CAST(:subject AS uuid)),
                    (SELECT max(created_at) FROM education.lessons WHERE owner_person_id = CAST(:subject AS uuid)),
                    (SELECT max(created_at) FROM education.files WHERE owner_person_id = CAST(:subject AS uuid)),
                    (SELECT max(updated_at) FROM education.student_guardians WHERE guardian_person_id = CAST(:subject AS uuid)),
                    (SELECT max(created_at) FROM education.parent_invites WHERE guardian_person_id = CAST(:subject AS uuid)),
                    (SELECT max(created_at) FROM education.family_history WHERE guardian_person_id = CAST(:subject AS uuid))
                )::text
                SQL, [':subject' => $subject])->queryScalar(),
            default => null,
        };
        $moment = is_string($value) && $value !== '' ? new DateTimeImmutable($value) : null;
        $notified = $trigger === 'event_only'
            ? $this->notifications->latestItemAt($subject, self::NOTIFICATION_CATEGORIES)
            : null;
        return $notified === null || $moment > $notified ? $moment : $notified;
    }
}
