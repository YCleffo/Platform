<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Chat\Application\ChatContactSearch;
use App\Chat\Application\ChatContextPolicyInterface;
use App\Chat\Application\DefaultChatContextPolicy;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * @psalm-type Actor = array{teacher:bool,student:?string,children:list<string>,admin:bool}
 * @psalm-type Candidate = array{room?:string,person:string,account:string,role:string,student:?string,child:?string,team:?string,group_name:?string,kind:?string}
 * @psalm-type VisibleCandidate = array{room:?string,person:string,account:string,role:string,student:?string,team:?string,kind:?string,name:string,contextName:?string}
 * @psalm-type Contact = array{id:string,personId:string,name:string,role:string,contextType:?string,contextId:?string,contextName:?string}
 */
final readonly class EducationChatContextPolicy implements ChatContextPolicyInterface
{
    /** @param \Closure():EducationAccess $education */
    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
        private DefaultChatContextPolicy $fallback,
        private ModuleRepository $modules,
        private PermissionService $permissions,
        private \Closure $education,
    ) {}

    /**
     * @param list<array{room:string,person:string,kind:?string,resource:?string,accounts:list<string>}> $members
     * @return array<string,array<string,list<string>>> Eligible account IDs by room and person.
     */
    public function roomAccounts(string $organizationId, array $members): array
    {
        $allowed = $this->fallback->roomAccounts($organizationId, $members);
        $requests = [];
        $accounts = [];
        foreach ($members as $member) {
            if (in_array($member['kind'], ['student', 'group'], true) && $member['resource'] !== null) {
                $requests[] = [
                    'room' => $member['room'], 'person' => $member['person'],
                    'kind' => $member['kind'], 'resource' => $member['resource'],
                ];
                $accounts[$member['room']][$member['person']] = $member['accounts'];
            }
        }
        if ($requests === [] || $this->modules->findByCode('education')?->enabled !== true) {
            return $allowed;
        }
        // A teacher retains the history of an archived group they own. Student access follows current enrollment.
        /** @var list<Candidate> $rows */
        $rows = $this->db->createCommand(<<<'SQL'
            WITH requested AS (
                SELECT * FROM jsonb_to_recordset(CAST(:requests AS jsonb)) m(room uuid, person uuid, kind text, resource uuid)
            ), candidates(room,person,account,role,student,child,team,group_name,kind) AS (
                SELECT m.room, m.person, pa.account_id, 'parent', s.id, s.person_id, NULL::uuid, NULL::text, m.kind
                FROM requested m
                JOIN education.students s ON s.id=m.resource AND s.organization_id=CAST(:org AS uuid)
                JOIN education.student_guardians sg ON sg.organization_id=s.organization_id AND sg.student_id=s.id
                  AND sg.guardian_person_id=m.person AND sg.status='confirmed'
                JOIN education.parent_accounts pa ON pa.organization_id=sg.organization_id
                  AND pa.guardian_person_id=m.person AND pa.revoked_at IS NULL
                WHERE m.kind='student'
                UNION ALL
                SELECT m.room, m.person, sa.account_id, 'student', s.id, s.person_id, g.id, g.name, m.kind
                FROM requested m
                JOIN education.groups g ON g.id=m.resource AND g.organization_id=CAST(:org AS uuid) AND g.archived_at IS NULL
                JOIN education.group_students gs ON gs.organization_id=g.organization_id AND gs.group_id=g.id
                JOIN education.students s ON s.id=gs.student_id AND s.organization_id=gs.organization_id AND s.person_id=m.person
                JOIN education.student_accounts sa ON sa.organization_id=s.organization_id AND sa.student_id=s.id
                  AND sa.person_id=m.person AND sa.revoked_at IS NULL
                WHERE m.kind='group'
                UNION ALL
                SELECT m.room, m.person, t.account_id, 'teacher', s.id, s.person_id, g.id, g.name, m.kind
                FROM requested m
                JOIN education.teachers t ON t.organization_id=CAST(:org AS uuid) AND t.person_id=m.person
                JOIN education.groups g ON g.organization_id=t.organization_id AND (
                    (t.account_id=g.owner_account_id AND t.person_id=g.owner_person_id) OR EXISTS (
                        SELECT 1 FROM education.group_teachers gt
                        WHERE gt.organization_id=g.organization_id AND gt.group_id=g.id AND gt.account_id=t.account_id
                    )
                )
                LEFT JOIN education.group_students gs ON gs.group_id=g.id AND gs.organization_id=g.organization_id
                  AND m.kind='student' AND gs.student_id=m.resource
                LEFT JOIN education.students s ON s.id=gs.student_id AND s.organization_id=gs.organization_id
                WHERE (m.kind='group' AND g.id=m.resource) OR (m.kind='student' AND g.archived_at IS NULL AND s.id IS NOT NULL)
            )
            SELECT room::text, person::text, account::text, role, student::text, child::text, team::text, group_name, kind
            FROM candidates
            SQL, [':org' => $organizationId, ':requests' => json_encode($requests, JSON_THROW_ON_ERROR)])->queryAll();

        foreach ($this->authorized($organizationId, $rows) as $row) {
            $room = $row['room'];
            if ($room !== null && in_array($row['account'], $accounts[$room][$row['person']] ?? [], true)) {
                $allowed[$room][$row['person']][] = $row['account'];
            }
        }
        return $allowed;
    }

    public function canCreateRoomWith(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomType,
        array $memberPersonIds,
        ?string $contextType = null,
        ?string $contextId = null,
    ): bool {
        if (!$this->fallback->canUse($identity, $organizationId)) {
            return false;
        }
        $actor = $this->actor($identity, $organizationId);
        if ($actor === null) {
            return $this->fallback->canCreateRoomWith($identity, $organizationId, $roomType, $memberPersonIds, $contextType, $contextId);
        }
        if (!$actor['teacher'] && !$actor['admin'] && $roomType === 'organization') {
            return false;
        }
        if (!$actor['teacher'] && $actor['student'] === null && $actor['children'] === []) {
            return false;
        }
        $targets = [];
        foreach ($memberPersonIds as $person) {
            if (!is_string($person)) {
                return false;
            }
            if (strtolower($person) !== $identity->personId) {
                $targets[strtolower($person)] = true;
            }
        }
        if ($targets === []) {
            return $actor['teacher'] || $actor['student'] !== null;
        }
        $contacts = $this->contacts($identity, $organizationId, $actor, null, $contextType, $contextId);
        foreach ($contacts as $contact) {
            // A family relationship authorizes only its own child's context, even for dual roles.
            if ($contact['contextType'] === 'student' && $contextType !== 'student') {
                continue;
            }
            unset($targets[$contact['personId']]);
        }
        return $targets === [];
    }

    public function listAvailableContacts(
        AuthenticatedIdentity $identity,
        string $organizationId,
        ?string $query = null,
        ?string $contextType = null,
        ?string $contextId = null,
        int $limit = 100,
        int $offset = 0,
    ): array {
        if (!$this->fallback->canUse($identity, $organizationId)) {
            return [];
        }
        $actor = $this->actor($identity, $organizationId);
        if ($actor === null) {
            return $this->fallback->listAvailableContacts($identity, $organizationId, $query, $contextType, $contextId, $limit, $offset);
        }
        $contacts = $this->contacts($identity, $organizationId, $actor, $query, $contextType, $contextId);
        return array_slice($contacts, max(0, $offset), max(1, min(101, $limit)));
    }

    /** @return Actor|null Null delegates ordinary organization contacts to Chat. */
    private function actor(AuthenticatedIdentity $identity, string $organizationId): ?array
    {
        if ($this->modules->findByCode('education')?->enabled !== true) {
            return null;
        }
        $roles = array_column($this->permissions->getRoles($identity->accountId), 'code');
        $admin = array_intersect(['core.admin', 'core.superadmin'], $roles) !== [];
        // A stale or restricted domain relationship cannot turn into unrestricted directory access.
        $linked = $this->db->createCommand(<<<'SQL'
            SELECT 1 FROM education.teachers WHERE organization_id=CAST(:org AS uuid) AND person_id=CAST(:person AS uuid)
            UNION ALL SELECT 1 FROM education.students WHERE organization_id=CAST(:org AS uuid) AND person_id=CAST(:person AS uuid)
            UNION ALL SELECT 1 FROM education.parent_accounts WHERE organization_id=CAST(:org AS uuid) AND guardian_person_id=CAST(:person AS uuid)
            LIMIT 1
            SQL, [':org' => $organizationId, ':person' => $identity->personId])->queryScalar();
        if (!$linked && ($admin || array_intersect(['education.teacher', 'education.student', 'education.parent'], $roles) === [])) {
            return null;
        }

        $access = ($this->education)();
        $teacher = false;
        $student = null;
        try {
            $access->scope($identity, $organizationId, 'education.people.manage');
            $teacher = true;
        } catch (EducationError $error) {
            if ($error->status !== 403) {
                throw $error;
            }
        }
        try {
            $student = $access->studentScope($identity, $organizationId, 'education.student.use')->studentId;
        } catch (EducationError $error) {
            if ($error->status !== 403) {
                throw $error;
            }
        }
        $children = array_column($access->parentScopes($identity, $organizationId), 'studentId');
        return ['teacher' => $teacher, 'student' => $student, 'children' => $children, 'admin' => $admin];
    }

    /**
     * @param Actor $actor
     * @return list<Candidate>
     */
    private function candidates(AuthenticatedIdentity $identity, string $organizationId, array $actor): array
    {
        $branches = [];
        $params = [':org' => $organizationId, ':self' => $identity->personId];
        if ($actor['teacher']) {
            $params[':actor'] = $identity->accountId;
            $branches[] = <<<'SQL'
                SELECT t.person_id, t.account_id, 'teacher'::text, NULL::uuid, NULL::uuid, NULL::uuid, NULL::text, NULL::text
                FROM education.teachers t WHERE t.organization_id=CAST(:org AS uuid)
                SQL;
            $branches[] = <<<'SQL'
                SELECT s.person_id, sa.account_id, 'student', s.id, s.person_id, g.id, g.name, 'group'
                FROM roster g
                JOIN education.students s ON s.id=g.student_id AND s.organization_id=g.organization_id
                JOIN education.student_accounts sa ON sa.organization_id=s.organization_id AND sa.student_id=s.id
                  AND sa.person_id=s.person_id AND sa.revoked_at IS NULL
                WHERE g.account_id=CAST(:actor AS uuid) AND g.person_id=CAST(:self AS uuid)
                SQL;
            $branches[] = <<<'SQL'
                SELECT pa.guardian_person_id, pa.account_id, 'parent', s.id, s.person_id, g.id, g.name, 'student'
                FROM roster g
                JOIN education.students s ON s.id=g.student_id AND s.organization_id=g.organization_id
                JOIN education.student_guardians sg ON sg.organization_id=s.organization_id AND sg.student_id=s.id AND sg.status='confirmed'
                JOIN education.parent_accounts pa ON pa.organization_id=sg.organization_id AND pa.guardian_person_id=sg.guardian_person_id
                  AND pa.revoked_at IS NULL
                WHERE g.account_id=CAST(:actor AS uuid) AND g.person_id=CAST(:self AS uuid)
                SQL;
        }
        if ($actor['student'] !== null) {
            $params[':student'] = $actor['student'];
            $branches[] = <<<'SQL'
                SELECT g.person_id, g.account_id, 'teacher', g.student_id, CAST(:self AS uuid), g.id, g.name, 'group'
                FROM roster g WHERE g.student_id=CAST(:student AS uuid)
                SQL;
        }
        if ($actor['children'] !== []) {
            $params[':children'] = json_encode($actor['children'], JSON_THROW_ON_ERROR);
            $branches[] = <<<'SQL'
                SELECT g.person_id, g.account_id, 'teacher', s.id, s.person_id, g.id, g.name, 'student'
                FROM roster g
                JOIN education.students s ON s.id=g.student_id AND s.organization_id=g.organization_id
                WHERE s.id IN (SELECT jsonb_array_elements_text(CAST(:children AS jsonb))::uuid)
                SQL;
        }
        if ($branches === []) {
            return [];
        }
        $union = implode(' UNION ALL ', $branches);
        /** @var list<Candidate> $rows */
        $rows = $this->db->createCommand(<<<SQL
            WITH roster AS (
                SELECT g.id, g.name, g.organization_id, gs.student_id, t.person_id, t.account_id
                FROM education.groups g
                JOIN education.group_students gs ON gs.organization_id=g.organization_id AND gs.group_id=g.id
                JOIN education.teachers t ON t.organization_id=g.organization_id AND (
                    (t.account_id=g.owner_account_id AND t.person_id=g.owner_person_id) OR EXISTS (
                        SELECT 1 FROM education.group_teachers gt
                        WHERE gt.organization_id=g.organization_id AND gt.group_id=g.id AND gt.account_id=t.account_id
                    )
                )
                WHERE g.organization_id=CAST(:org AS uuid) AND g.archived_at IS NULL
            ), contacts(person,account,role,student,child,team,group_name,kind) AS ({$union})
            SELECT DISTINCT person::text, account::text, role, student::text, child::text, team::text, group_name, kind
            FROM contacts WHERE person <> CAST(:self AS uuid)
            ORDER BY person, role, kind NULLS FIRST, student, team
            SQL, $params)->queryAll();
        return $rows;
    }

    /**
     * @param list<Candidate> $rows
     * @return list<VisibleCandidate>
     */
    private function authorized(string $organization, array $rows, ?string $actor = null): array
    {
        if ($rows === []) {
            return [];
        }
        $access = ($this->education)();
        $students = [];
        $people = [];
        $groups = [];
        $studentChecks = [];
        $families = [];
        foreach ($rows as $row) {
            $people[$row['person']] = true;
            if ($row['student'] !== null && $row['child'] !== null) {
                $students[$row['student']] = $row['child'];
                if ($row['role'] === 'parent') {
                    $families[] = ['student' => $row['student'], 'guardian' => $row['person'], 'child' => $row['child']];
                }
            }
            foreach ([$actor, $row['person']] as $subject) {
                if ($subject === null) {
                    continue;
                }
                if ($row['team'] !== null) {
                    $groups[] = ['subject' => $subject, 'resource' => $row['team']];
                }
                if ($row['student'] !== null) {
                    $studentChecks[] = ['subject' => $subject, 'resource' => $row['student']];
                }
            }
        }
        $visibleStudents = $access->visibleStudents($students, $organization);
        $visiblePeople = $access->memberNames(array_keys($people), $organization);
        $allowedFamily = $access->allowedFamilyPairs($organization, $families);
        $blockedGroups = $access->blockedPairs('group', $groups);
        $blockedStudents = $access->blockedPairs('student', $studentChecks);
        $eligible = [];
        foreach (['teacher' => 'education.people.manage', 'student' => 'education.student.use', 'parent' => 'education.parent.use'] as $role => $permission) {
            $ids = [];
            foreach ($rows as $row) {
                if ($row['role'] === $role && isset($visiblePeople[$row['person']])) {
                    $ids[$row['person']] = true;
                }
            }
            $eligible[$role] = $this->organizations->grantedMembers($organization, ['chat.use', 'education.access', $permission], array_keys($ids));
        }

        $out = [];
        foreach ($rows as $row) {
            $person = $row['person'];
            $member = $eligible[$row['role']][$person] ?? null;
            if ($member === null || !in_array($row['account'], $member['accountIds'], true)) {
                continue;
            }
            $team = $row['team'];
            if ($team !== null && (isset($blockedGroups[$team][$person]) || ($actor !== null && isset($blockedGroups[$team][$actor])))) {
                continue;
            }
            $student = $row['student'];
            if ($student !== null && (!isset($visibleStudents[$student]) || isset($blockedStudents[$student][$person])
                || ($actor !== null && isset($blockedStudents[$student][$actor]))
                || ($row['role'] === 'parent' && !isset($allowedFamily[$student][$person])))) {
                continue;
            }
            $contextName = $row['kind'] === 'student' && $student !== null ? $visibleStudents[$student]['name'] : $row['group_name'];
            $out[] = [
                'room' => $row['room'] ?? null, 'person' => $person, 'account' => $row['account'],
                'role' => $row['role'], 'student' => $student, 'team' => $team, 'kind' => $row['kind'],
                'name' => $member['name'], 'contextName' => $contextName,
            ];
        }
        return $out;
    }

    /**
     * @param Actor $actor
     * @return list<Contact>
     */
    private function contacts(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $actor,
        ?string $query,
        ?string $contextType,
        ?string $contextId,
    ): array {
        if ($identity->personId === null || ($contextType === null) !== ($contextId === null)) {
            return [];
        }
        $rows = [];
        foreach ($this->candidates($identity, $organizationId, $actor) as $row) {
            $id = $row['kind'] === 'student' ? $row['student'] : $row['team'];
            if ($contextType === null || ($row['kind'] === $contextType && $id === $contextId)) {
                $rows[] = $row;
            }
        }
        $visible = $this->authorized($organizationId, $rows, $identity->personId);
        $search = ChatContactSearch::normalize($query ?? '');
        $matches = $search === '' ? [] : $this->organizations->grantedMembers(
            $organizationId,
            ['chat.use'],
            array_column($visible, 'person'),
            namePattern: ChatContactSearch::likePattern($search),
        );
        $contacts = [];
        foreach ($visible as $row) {
            $person = $row['person'];
            if ($search !== '' && !isset($matches[$person]) && mb_stripos($row['contextName'] ?? '', $search) === false) {
                continue;
            }
            $child = $row['kind'] === 'student' ? $row['student'] : null;
            $key = $child === null ? $person : $person . ':' . $child;
            $contacts[$key] ??= [
                'id' => $person,
                'personId' => $person,
                'name' => $row['name'],
                'role' => $row['role'],
                'contextType' => $row['kind'],
                'contextId' => $child ?? $row['team'],
                'contextName' => $row['contextName'],
            ];
        }
        uasort($contacts, static fn(array $a, array $b): int =>
            [$a['name'], $a['personId'], $a['contextId']] <=> [$b['name'], $b['personId'], $b['contextId']]);
        return array_values($contacts);
    }
}
