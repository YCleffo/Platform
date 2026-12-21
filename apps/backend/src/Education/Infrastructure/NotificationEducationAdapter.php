<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Time\Application\ClockInterface;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;
use App\Education\Application\ParentScope;
use App\Education\Application\Scope;
use App\Notifications\Application\NotificationEducationLookup;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class NotificationEducationAdapter implements NotificationEducationLookup
{
    public function __construct(
        private EducationAccess $access,
        private WorkspaceEducationRows $rows,
        private ConnectionInterface $db,
        private ClockInterface $clock,
    ) {}

    public function pendingInvitation(ParentScope $parent, string $eventKey): bool
    {
        $current = $this->db->createCommand(
            'SELECT id::text FROM education.parent_invites
             WHERE organization_id=CAST(:org AS uuid) AND guardian_person_id=CAST(:person AS uuid)
               AND student_id=CAST(:student AS uuid) AND used_at IS NULL AND revoked_at IS NULL
               AND expires_at > CAST(:now AS timestamptz)',
            [':org' => $parent->organizationId, ':person' => $parent->personId,
                ':student' => $parent->studentId, ':now' => $this->clock->now()->format(DATE_ATOM)],
        )->queryScalar();
        return is_string($current) && $eventKey === ParentNotifications::familyEventKey('invited', $current);
    }

    public function visibleIds(AuthenticatedIdentity $identity, string $organization, ?ParentScope $parent, array $resources): array
    {
        $visible = [];
        if ($parent !== null) {
            if ($parent->organizationId !== $organization || $parent->personId !== $identity->personId
                || $parent->accountId !== $identity->accountId) {
                return [];
            }
            $visible['family'] = [$parent->studentId];
        } elseif (isset($resources['homework_submitted'])) {
            $teacher = $this->scope($identity, $organization, true);
            if ($teacher !== null) {
                $visible['homework_submitted'] = self::ids($this->rows->homework($teacher, ids: $resources['homework_submitted']));
            }
        }
        if (!isset($resources['lesson']) && !isset($resources['homework']) && !isset($resources['achievement'])) {
            return $visible;
        }
        $student = $parent ?? $this->scope($identity, $organization, false);
        if ($student === null || $student->studentId === null) {
            return $visible;
        }
        if (isset($resources['lesson'])) {
            $visible['lesson'] = self::ids($this->rows->lessons($student, ids: $resources['lesson']));
        }
        if (isset($resources['homework'])) {
            $visible['homework'] = self::ids($this->rows->homework($student, ids: $resources['homework']));
        }
        if (isset($resources['achievement'])) {
            $excluded = $this->access->resourceExclusions($student, 'achievement');
            if ($excluded !== null) {
                /** @var list<string> $awards */
                $awards = $this->db->createCommand(
                    'SELECT id::text FROM education.achievement_unlocks
                     WHERE organization_id=CAST(:org AS uuid) AND student_id=CAST(:student AS uuid) AND revoked_at IS NULL
                       AND id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)',
                    [':org' => $organization, ':student' => $student->studentId,
                        ':ids' => json_encode($resources['achievement'], JSON_THROW_ON_ERROR)],
                )->queryColumn();
                $visible['achievement'] = array_values(array_diff($awards, $excluded));
            }
        }
        return $visible;
    }

    private function scope(AuthenticatedIdentity $identity, string $organization, bool $teacher): ?Scope
    {
        try {
            return $teacher
                ? $this->access->scope($identity, $organization, 'education.homework.manage')
                : $this->access->studentScope($identity, $organization, 'education.student.use');
        } catch (EducationError $error) {
            if (!in_array($error->status, [403, 404], true)) {
                throw $error;
            }
            return null;
        }
    }

    /**
     * @param iterable<array<string,mixed>> $rows
     * @return list<string>
     */
    private static function ids(iterable $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (string) $row['id'];
        }
        return $ids;
    }
}
