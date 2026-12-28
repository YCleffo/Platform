<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Core\Account\Application\GetAccount;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Person\Application\GetPerson;
use App\Core\Privacy\Application\PrivacyResourceUsePolicy;
use App\Core\Rbac\Application\PermissionService;
use DateTimeZone;

final readonly class EducationAccess
{
    public function __construct(
        private EducationStore $store,
        private ModuleRepository $modules,
        private OrganizationRepository $organizations,
        private GetPerson $persons,
        private GetAccount $accounts,
        private PermissionService $permissions,
        private PrivacyResourceUsePolicy $privacy,
        private ?\Yiisoft\Db\Connection\ConnectionInterface $familyDb = null,
    ) {}

    public function assertActiveAccount(AuthenticatedIdentity $identity): string
    {
        $personId = $identity->personId;
        if (!$this->accounts->matchesActivePerson($identity->accountId, $personId)) {
            throw new EducationError(403, 'access_denied');
        }
        return $personId;
    }

    public function enabled(?string $accountId = null, ?string $organizationId = null): bool
    {
        return $this->modules->findByCode('education', $accountId, $organizationId)?->enabled === true;
    }

    public function assertAvailable(AuthenticatedIdentity $identity, ?string $organizationId = null): string
    {
        if (!$this->enabled($organizationId === null ? null : $identity->accountId, $organizationId)) {
            throw new EducationError(404, 'module_unavailable');
        }
        $personId = $this->assertActiveAccount($identity);
        if (!$this->permissions->hasPermission($identity->accountId, 'education.access')) {
            throw new EducationError(403, 'access_denied');
        }
        if (!$this->privacy->allowed($personId, 'education.person', $personId, 'education')) {
            throw new EducationError(403, 'processing_restricted');
        }
        return $personId;
    }

    /** @return array<string,mixed> */
    public function context(AuthenticatedIdentity $identity): array
    {
        $personId = $this->assertAvailable($identity);
        $assigned = $this->store->teacherOrganizations($identity->accountId, $personId);
        $studentOrgs = $this->permissions->hasPermission($identity->accountId, 'education.student.use')
            ? $this->store->studentOrganizations($identity->accountId) : [];
        $parentOrgs = array_column($this->parentScopes($identity), 'organizationId');
        $organizations = [];
        foreach ($this->organizations->listFor($personId) as $organization) {
            if ($this->organizations->activeMember($personId, $organization->id)) {
                $organizations[] = ['id' => $organization->id, 'name' => $organization->name,
                    'teacher' => in_array($organization->id, $assigned, true),
                    'student' => in_array($organization->id, $studentOrgs, true)
                        && $this->studentId($identity->accountId, $organization->id, $personId) !== null,
                    'parent' => in_array($organization->id, $parentOrgs, true)];
            }
        }
        $organizations = array_values(array_filter(
            $organizations,
            static fn(array $row): bool => $row['teacher'] || $row['student'] || $row['parent'],
        ));
        return ['organizations' => $organizations, 'personId' => $personId,
            'displayName' => $this->personName($personId), 'locale' => $identity->locale ?? 'ru-RU',
            'timezone' => $identity->timezone ?? 'UTC'];
    }

    public function scope(AuthenticatedIdentity $identity, string $organizationId, string $permission): Scope
    {
        $personId = $this->assertAvailable($identity, $organizationId);
        Input::uuid($organizationId);
        if (!$this->permissions->hasPermission($identity->accountId, $permission)
            || !$this->organizations->activeMember($personId, $organizationId)) {
            throw new EducationError(403, 'access_denied');
        }
        $timezone = $this->assertTimezone($identity);
        $scope = new Scope($organizationId, $identity->accountId, $personId, $identity->locale ?? 'ru-RU', $timezone);
        if (!$this->store->teacherExists($scope)) {
            throw new EducationError(403, 'access_denied');
        }
        return $scope;
    }

    public function homeworkFileScope(AuthenticatedIdentity $identity, string $organizationId): Scope
    {
        try {
            return $this->studentScope($identity, $organizationId, 'education.student.use');
        } catch (EducationError $error) {
            if ($error->status !== 403) {
                throw $error;
            }
            return $this->scope($identity, $organizationId, 'education.people.manage');
        }
    }

    public function studentScope(AuthenticatedIdentity $identity, string $organizationId, string $permission): Scope
    {
        $personId = $this->assertAvailable($identity, $organizationId);
        Input::uuid($organizationId);
        if (!$this->permissions->hasPermission($identity->accountId, $permission)
            || !$this->organizations->activeMember($personId, $organizationId)) {
            throw new EducationError(403, 'access_denied');
        }
        $studentId = $this->studentId($identity->accountId, $organizationId, $personId);
        if ($studentId === null) {
            throw new EducationError(403, 'access_denied');
        }
        return new Scope(
            $organizationId,
            $identity->accountId,
            $personId,
            $identity->locale ?? 'ru-RU',
            $this->assertTimezone($identity),
            $studentId,
        );
    }

    private function studentId(string $accountId, string $organizationId, string $personId): ?string
    {
        $student = $this->store->studentByAccount($accountId, $organizationId, $personId);
        return $student !== null && $this->resourceAllowed($personId, 'student', $student['id']) ? $student['id'] : null;
    }

    /** @return list<ParentScope> */
    public function parentScopes(AuthenticatedIdentity $identity, ?string $organizationId = null): array
    {
        if ($this->familyDb === null || !$this->permissions->hasPermission($identity->accountId, 'education.parent.use')) {
            return [];
        }
        try {
            $person = $this->assertAvailable($identity, $organizationId);
        } catch (EducationError $error) {
            if (!in_array($error->status, [403, 404], true)) {
                throw $error;
            }
            return [];
        }
        $scopes = [];
        foreach ($this->familyLinks($identity->accountId, $person, $organizationId) as $link) {
            $scopes[] = $this->childScope($identity, $person, $link);
        }
        return $scopes;
    }

    public function parentScope(AuthenticatedIdentity $identity, string $organizationId, string $studentId): ParentScope
    {
        $person = $this->assertAvailable($identity, $organizationId);
        Input::uuid($organizationId);
        Input::uuid($studentId);
        if ($this->familyDb === null || !$this->permissions->hasPermission($identity->accountId, 'education.parent.use')
            || !$this->member($person, $organizationId)) {
            throw new EducationError(403, 'access_denied');
        }
        $links = $this->familyLinks($identity->accountId, $person, $organizationId, $studentId);
        if ($links === []) {
            throw new EducationError(404, 'not_found');
        }
        return $this->childScope($identity, $person, $links[0]);
    }

    /** @return list<array{organization: string, student: string, revoked: bool}> */
    public function familyNoticeAudience(AuthenticatedIdentity $identity): array
    {
        if (!$this->permissions->hasPermission($identity->accountId, 'education.parent.use')) {
            return [];
        }
        $person = $this->assertAvailable($identity);
        $audience = [];
        foreach ($this->familyLinks($identity->accountId, $person, includeRevoked: true) as $link) {
            $audience[] = [
                'organization' => $link['organization'],
                'student' => $link['student'],
                'revoked' => $link['status'] === 'revoked',
            ];
        }
        return $audience;
    }

    /**
     * @return list<array{organization: string, student: string, child: string, status: string}>
     */
    private function familyLinks(
        string $accountId,
        string $personId,
        ?string $organizationId = null,
        ?string $studentId = null,
        bool $includeRevoked = false,
    ): array {
        if ($this->familyDb === null) {
            return [];
        }
        $sql = 'SELECT sg.organization_id::text AS organization, sg.student_id::text AS student,
                   s.person_id::text AS child, sg.status
            FROM education.student_guardians sg
            JOIN education.students s ON s.id=sg.student_id AND s.organization_id=sg.organization_id
            JOIN education.parent_accounts pa ON pa.organization_id=sg.organization_id AND pa.guardian_person_id=sg.guardian_person_id
            WHERE pa.account_id=CAST(:account AS uuid) AND pa.guardian_person_id=CAST(:person AS uuid) AND pa.revoked_at IS NULL';
        $sql .= $includeRevoked ? " AND sg.status IN ('confirmed','revoked')" : " AND sg.status='confirmed'";
        $params = [':person' => $personId, ':account' => $accountId];
        if ($organizationId !== null) {
            $sql .= ' AND sg.organization_id=CAST(:org AS uuid)';
            $params[':org'] = Input::uuid($organizationId);
        }
        if ($studentId !== null) {
            $sql .= ' AND sg.student_id=CAST(:student AS uuid)';
            $params[':student'] = Input::uuid($studentId);
        }
        $sql .= ' ORDER BY sg.organization_id,sg.created_at,sg.student_id';
        $pairs = [];
        /** @var list<array{organization: string, student: string, child: string, status: string}> $links */
        $links = $this->familyDb->createCommand($sql, $params)->queryAll();
        foreach ($links as $link) {
            $pairs[$link['organization']][] = ['student' => $link['student'], 'guardian' => $personId, 'child' => $link['child']];
        }
        $allowed = [];
        foreach ($pairs as $org => $group) {
            $allowed[$org] = $this->allowedFamilyPairs($org, $group);
        }
        return array_values(array_filter($links, static fn(array $link): bool =>
            isset($allowed[$link['organization']][$link['student']][$personId])));
    }

    /** @param array{organization: string, student: string, child: string, status: string} $link */
    private function childScope(AuthenticatedIdentity $identity, string $personId, array $link): ParentScope
    {
        if ($link['status'] !== 'confirmed') {
            throw new EducationError(404, 'not_found');
        }
        return new ParentScope(
            $link['organization'],
            $identity->accountId,
            $personId,
            $link['student'],
            $link['child'],
            $identity->locale ?? 'ru-RU',
            $this->assertTimezone($identity),
        );
    }

    /** @return non-empty-string */
    private function assertTimezone(AuthenticatedIdentity $identity): string
    {
        $timezone = $identity->timezone ?? 'UTC';
        if ($timezone === '') {
            throw new EducationError(422, 'invalid_timezone');
        }
        try {
            new DateTimeZone($timezone);
        } catch (\Exception) {
            throw new EducationError(422, 'invalid_timezone');
        }
        return $timezone;
    }

    public function personName(string $personId): ?string
    {
        if (!$this->privacy->allowed($personId, 'education.person', $personId, 'education')) {
            return null;
        }
        $person = $this->persons->execute($personId);
        if ($person === null || $person->status !== 'active') {
            return null;
        }
        return $person->publicName;
    }

    public function member(string $personId, string $organizationId): bool
    {
        return $this->memberNames([$personId], $organizationId) !== [];
    }

    /**
     * @param array<string,string> $students Scoped student ID => person ID from EducationStore
     * @return array<string,array{personId:string,name:string}> Permitted students by student ID
     */
    public function visibleStudents(array $students, string $organizationId): array
    {
        $allowed = $this->allowedStudentSubjects($students);
        $names = $this->organizations->activeMemberNames(array_values($allowed), $organizationId);
        $visible = [];
        foreach ($allowed as $studentId => $personId) {
            if (isset($names[$personId])) {
                $visible[$studentId] = ['personId' => $personId, 'name' => $names[$personId]];
            }
        }
        return $visible;
    }

    /**
     * A teacher's access to an assignment does not override a recipient's restrictions.
     * Apply the same checks before exposing submissions, pages, review queues or totals.
     * @param iterable $rows Assignment, student and person IDs scoped to the teacher and organization.
     * @return \Generator<int,array<string,mixed>>
     */
    public function visibleHomeworkRecipients(Scope $scope, iterable $rows): \Generator
    {
        $batch = [];
        /** @var array<string,mixed> $row */
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === 128) {
                yield from $this->homeworkBatch($scope, $batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield from $this->homeworkBatch($scope, $batch);
        }
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return \Generator<int,array<string,mixed>>
     */
    private function homeworkBatch(Scope $scope, array $rows): \Generator
    {
        $students = $teacherChecks = $homeworkChecks = [];
        foreach ($rows as $row) {
            $student = (string) $row['studentId'];
            $person = (string) $row['personId'];
            $assignment = (string) $row['assignmentId'];
            $students[$student] = $person;
            $teacherChecks[$student] = ['subject' => $scope->personId, 'resource' => $student];
            $homeworkChecks[$scope->personId . ':' . $assignment] = ['subject' => $scope->personId, 'resource' => $assignment];
            $homeworkChecks[$person . ':' . $assignment] = ['subject' => $person, 'resource' => $assignment];
        }
        $visible = $this->visibleStudents($students, $scope->organizationId);
        $blockedStudents = $this->blockedPairs('student', array_values($teacherChecks));
        $blockedHomework = $this->blockedPairs('homework', array_values($homeworkChecks));
        foreach ($rows as $row) {
            $student = (string) $row['studentId'];
            $person = (string) $row['personId'];
            $assignment = (string) $row['assignmentId'];
            if (isset($visible[$student]) && $visible[$student]['personId'] === $person
                && !isset($blockedStudents[$student][$scope->personId])
                && !isset($blockedHomework[$assignment][$scope->personId])
                && !isset($blockedHomework[$assignment][$person])) {
                yield [...$row, 'name' => $visible[$student]['name']];
            }
        }
    }

    /**
     * Check processing restrictions on scoped rows only. Names and history still require active membership.
     * @param array<string,string> $students Student ID => person ID from EducationStore
     * @return array<string,string>
     */
    public function allowedStudentSubjects(array $students): array
    {
        $allowed = $this->privacy->allowedResources($students, 'education.student', 'education');
        return array_intersect($allowed, $this->allowedPeople(array_values($allowed)));
    }

    /**
     * @param list<string> $personIds
     * @return array<string,string> Person ID => public name
     */
    public function memberNames(array $personIds, string $organizationId): array
    {
        $names = $this->organizations->activeMemberNames($personIds, $organizationId);
        return array_intersect_key($names, $this->allowedPeople(array_keys($names)));
    }

    /**
     * @param list<string> $ids
     * @return array<string,string>
     */
    private function allowedPeople(array $ids): array
    {
        return $this->privacy->allowedResources(array_combine($ids, $ids), 'education.person', 'education');
    }

    public function familyPairAllowed(string $organization, string $student, string $guardian, string $child): bool
    {
        return $this->allowedFamilyPairs($organization, [compact('student', 'guardian', 'child')]) !== [];
    }

    /**
     * @param list<array{student:string,guardian:string,child:string}> $pairs
     * @return array<string,array<string,true>> Allowed guardians by student ID.
     */
    public function allowedFamilyPairs(string $organization, array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }
        $requests = [];
        $people = [];
        foreach ($pairs as $pair) {
            foreach ([$pair['guardian'], $pair['child']] as $subject) {
                $people[$subject] = true;
                $requests[] = ['subject' => $subject, 'resource' => $pair['student']];
            }
        }
        $names = $this->memberNames(array_keys($people), $organization);
        $family = $this->blockedPairs('family', $requests);
        $students = $this->blockedPairs('student', $requests);
        $allowed = [];
        foreach ($pairs as $pair) {
            $student = $pair['student'];
            $guardian = $pair['guardian'];
            $child = $pair['child'];
            if (isset($names[$guardian], $names[$child])
                && !isset($family[$student][$guardian]) && !isset($family[$student][$child])
                && !isset($students[$student][$guardian]) && !isset($students[$student][$child])) {
                $allowed[$student][$guardian] = true;
            }
        }
        return $allowed;
    }

    /**
     * @param list<array{subject:string,resource:string}> $requests
     * @return array<string,array<string,true>>
     */
    public function blockedPairs(string $type, array $requests): array
    {
        return $this->privacy->blockedPairs($requests, 'education.' . $type, 'education');
    }

    /** @return list<string>|null Family reads combine restrictions for both sides of the confirmed link. */
    public function resourceExclusions(Scope|ParentScope $scope, string $type): ?array
    {
        return $this->privacy->excludedResources(
            $scope instanceof ParentScope ? [$scope->personId, $scope->studentPersonId] : [$scope->personId],
            'education.' . $type,
            'education',
        );
    }

    public function familyResourceAllowed(ParentScope $scope, string $type, string $id): bool
    {
        return $this->resourceAllowed($scope->personId, $type, $id)
            && $this->resourceAllowed($scope->studentPersonId, $type, $id);
    }

    /**
     * Resolve the same blocks for the entire progress report without a query per attempt.
     * @param non-empty-list<string> $people
     * @return \Closure(string,string):bool
     */
    public function progressFilter(array $people): \Closure
    {
        $blocked = [];
        foreach (['attempt', 'homework'] as $type) {
            $excluded = $this->privacy->excludedResources($people, 'education.' . $type, 'education');
            if ($excluded !== null) {
                $blocked[$type] = array_fill_keys($excluded, true);
            }
        }
        return static fn(string $type, string $id): bool => isset($blocked[$type]) && !isset($blocked[$type][$id]);
    }

    public function resourceAllowed(string $personId, string $type, string $id): bool
    {
        return $this->privacy->allowed($personId, 'education.' . $type, $id, 'education');
    }

    public function assertResource(Scope $scope, string $type, string $id): void
    {
        if (!$this->resourceAllowed($scope->personId, $type, $id)) {
            throw new EducationError(403, 'processing_restricted');
        }
    }

    /** @return iterable<array{id:string,name:string}> */
    public function candidates(Scope $scope): iterable
    {
        $ids = [];
        foreach ($this->organizations->members($scope->organizationId) as $membership) {
            if ($membership->status !== 'active') {
                continue;
            }
            $ids[] = $membership->personId;
            if (count($ids) === 128) {
                yield from $this->candidateBatch($ids, $scope->organizationId);
                $ids = [];
            }
        }
        if ($ids !== []) {
            yield from $this->candidateBatch($ids, $scope->organizationId);
        }
    }

    /**
     * @param list<string> $ids Membership order, before the Education privacy filter.
     * @return iterable<string,array{id:string,name:string}>
     */
    private function candidateBatch(array $ids, string $organizationId): iterable
    {
        $names = $this->memberNames($ids, $organizationId);
        foreach ($ids as $id) {
            if (isset($names[$id])) {
                yield $id => ['id' => $id, 'name' => $names[$id]];
            }
        }
    }
}
