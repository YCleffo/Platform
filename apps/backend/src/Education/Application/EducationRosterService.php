<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Time\Application\ClockInterface;
use App\Notifications\Application\NotificationsService;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Groups, enrollment, people pages, teacher profile header and student invites/activation.
 */
final readonly class EducationRosterService
{
    public function __construct(
        private EducationStore $store,
        private EducationAccess $access,
        private ClockInterface $clock,
        private Mutation $mutations,
        private OrganizationRepository $organizations,
        private EducationLessonService $lessons,
        private EducationStudentService $students,
        private ?NotificationsService $notificationEngine = null,
    ) {}

    /** @return array<string,mixed> */
    public function header(Scope $scope, DateTimeImmutable $now, bool $includeUnread = true): array
    {
        $profile = $this->store->profile($scope);
        if ($profile !== null) {
            $this->access->assertResource($scope, 'profile', (string) $profile['id']);
        }
        $avatarId = isset($profile['avatarFileId']) && is_string($profile['avatarFileId']) ? $profile['avatarFileId'] : null;
        if ($avatarId !== null && $this->store->file($scope, $avatarId) === null) {
            $avatarId = null;
        }
        $hour = (int) $now->format('G');
        $header = [
            'displayName' => $profile['displayName'] ?? $this->access->personName($scope->personId),
            'avatarFileId' => $avatarId,
            'personId' => $scope->personId,
            'date' => $now->format('Y-m-d'),
            'now' => $now->format(DATE_ATOM),
            'greeting' => $hour < 6 ? 'night' : ($hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening')),
            'locale' => $scope->locale,
            'timezone' => $scope->timezone,
        ];
        if ($includeUnread) {
            $header['unreadCount'] = $this->notificationEngine?->unreadCount($scope->organizationId, $scope->personId, $scope->accountId) ?? 0;
        }
        return $header;
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function profile(Scope $scope, array $input): array
    {
        Input::only($input, ['displayName', 'avatarFileId']);
        $profile = $this->store->profile($scope);
        if ($profile !== null) {
            $this->access->assertResource($scope, 'profile', (string) $profile['id']);
        }
        if (!array_key_exists('displayName', $input) || !array_key_exists('avatarFileId', $input)) {
            throw new EducationError(422, 'invalid_input');
        }
        $name = ($input['displayName'] ?? null) === null ? null : Input::text($input['displayName'], 160);
        $avatar = ($input['avatarFileId'] ?? null) === null ? null : Input::uuid($input['avatarFileId']);
        if ($avatar !== null && ($this->store->file($scope, $avatar)['purpose'] ?? null) !== 'avatar') {
            throw new EducationError(422, 'invalid_avatar');
        }
        $this->store->saveProfile($scope, $name, $avatar);
        return $this->header($scope, $this->clock->now()->setTimezone(new DateTimeZone($scope->timezone)));
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function studentsPage(Scope $scope, int $offset, array $query = []): array
    {
        $search = EducationPage::optionalText($query['q'] ?? null, 160);
        if ($search === null) {
            return EducationPage::peoplePage($this->access, $scope, $this->store->students($scope, $offset), $offset);
        }

        // Resolve names and access through the same projection as the directory. Stop at the next visible match.
        $rows = [];
        $remaining = $offset;
        $scan = 0;
        do {
            $batch = EducationPage::peoplePage($this->access, $scope, $this->store->students($scope, $scan), $scan);
            foreach ($batch['items'] as $student) {
                if (mb_stripos($student['name'], $search) === false) {
                    continue;
                }
                if ($remaining > 0) {
                    $remaining--;
                    continue;
                }
                $rows[] = $student;
                if (count($rows) > $batch['limit']) {
                    break 2;
                }
            }
            $scan = $batch['nextOffset'];
        } while ($scan !== null);
        return EducationPage::page($rows, $offset);
    }

    /** @return array<string,mixed> */
    public function candidatesPage(Scope $scope, int $offset): array
    {
        return EducationPage::page(array_slice($this->access->candidates($scope), $offset, 51), $offset);
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function groups(Scope $scope, int $offset, array $query): array
    {
        $active = $query['activeOnly'] ?? '0';
        if (!in_array($active, ['0', '1'], true)) {
            throw new EducationError(422, 'invalid_input');
        }
        $sameOwnerAs = isset($query['sameOwnerAs']) ? Input::uuid($query['sameOwnerAs']) : null;
        $studentId = isset($query['studentId']) ? Input::uuid($query['studentId']) : null;
        if ($sameOwnerAs !== null) {
            $this->lessons->group($scope, $sameOwnerAs);
        }
        if ($studentId !== null) {
            $this->students->assertStudent($scope, $studentId);
        }
        $rows = $this->store->groups($scope, $offset, [
            'activeOnly' => $active === '1',
            'q' => EducationPage::optionalText($query['q'] ?? null, 160),
            'id' => isset($query['id']) ? Input::uuid($query['id']) : null,
            'excludeId' => isset($query['excludeId']) ? Input::uuid($query['excludeId']) : null,
            'sameOwnerAs' => $sameOwnerAs,
            'studentId' => $studentId,
        ]);
        return EducationPage::resourcePage($this->access, $scope, $rows, $offset, 'group');
    }

    /** @return array<string,mixed> */
    public function groupLinks(Scope $scope, string $id, int $offset): array
    {
        $this->lessons->group($scope, $id);
        $items = [];
        $skipped = 0;
        // Offsets and the lookahead count visible neighbors only, including privacy restrictions.
        for ($start = 0; count($items) < 51; $start += 51) {
            $rows = $this->store->groupLinks($scope, $id, $start);
            foreach ($rows as $row) {
                if (!$this->access->resourceAllowed($scope->personId, 'group', (string) $row['id'])) {
                    continue;
                }
                if ($skipped < $offset) {
                    $skipped++;
                } else {
                    $items[] = $row;
                    if (count($items) === 51) {
                        break;
                    }
                }
            }
            if (count($rows) < 51) {
                break;
            }
        }
        return EducationPage::page($items, $offset);
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array{updated:true}
     */
    public function setGroupLink(Scope $scope, string $id, string $target, array $input, bool $linked): array
    {
        Input::only($input, []);
        if ($id === $target) {
            throw new EducationError(422, 'same_group');
        }
        $this->lessons->group($scope, $id);
        $this->lessons->group($scope, $target);
        $pair = [$id, $target];
        sort($pair, SORT_STRING);
        $this->store->setGroupLink($scope, $pair[0], $pair[1], $linked);
        return ['updated' => true];
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function createGroup(Scope $scope, array $input): array
    {
        Input::only($input, ['name', 'id']);
        return $this->store->createGroup(
            $scope,
            self::groupName($input['name'] ?? null),
            array_key_exists('id', $input) ? Input::uuid($input['id']) : null,
        );
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function updateGroup(Scope $scope, string $id, array $input): array
    {
        Input::only($input, ['name']);
        $this->lessons->assertGroupMutable($this->lessons->group($scope, $id));
        return $this->store->updateGroup($scope, $id, self::groupName($input['name'] ?? null));
    }

    private static function groupName(mixed $name): string
    {
        $trimmed = is_string($name) ? preg_replace('/^\s+|\s+$/u', '', $name) : null;
        return Input::text($trimmed, 160);
    }

    /** @return array<string,mixed> */
    public function archiveGroup(Scope $scope, string $id): array
    {
        $this->lessons->group($scope, $id);
        return $this->store->archiveGroup($scope, $id);
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function enrollStudent(Scope $scope, array $input): array
    {
        Input::only($input, ['personId', 'groupId', 'studentId']);
        if (array_key_exists('personId', $input) === array_key_exists('studentId', $input)) {
            throw new EducationError(422, 'invalid_input');
        }
        $student = array_key_exists('studentId', $input) ? Input::uuid($input['studentId']) : null;
        $person = $student === null
            ? Input::uuid($input['personId'] ?? null)
            : (string) $this->students->assertStudent($scope, $student)['personId'];
        $group = Input::uuid($input['groupId'] ?? null);
        $this->lessons->assertGroupMutable($this->lessons->group($scope, $group));
        if (!$this->access->member($person, $scope->organizationId)) {
            throw new EducationError(403, 'person_outside_organization');
        }
        return $this->store->enrollStudent($scope, $person, $group, $this->clock, $student);
    }

    /** @return array<string,mixed> */
    public function removeGroupStudent(Scope $scope, string $groupId, string $studentId): array
    {
        $this->lessons->assertGroupMutable($this->lessons->group($scope, $groupId));
        $this->store->removeGroupStudent($scope, $groupId, $studentId, $this->clock);
        return ['updated' => true];
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function transferStudent(Scope $scope, string $groupId, string $studentId, array $input): array
    {
        Input::only($input, ['groupId']);
        $target = Input::uuid($input['groupId'] ?? null);
        if ($target === $groupId) {
            throw new EducationError(422, 'same_group');
        }
        $this->lessons->assertGroupMutable($this->lessons->group($scope, $groupId));
        $this->lessons->assertGroupMutable($this->lessons->group($scope, $target));
        $this->store->transferStudent($scope, $groupId, $target, $studentId, $this->clock);
        return ['updated' => true];
    }

    /** @return array<string,mixed> */
    public function inviteStudent(Scope $scope, string $studentId): array
    {
        $this->students->assertStudent($scope, $studentId);
        $code = bin2hex(random_bytes(12));
        $expiresAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+72 hours')->format(DateTimeInterface::ATOM);
        $invite = $this->store->createStudentInvite($scope, $studentId, hash('sha256', $code), $expiresAt);
        return [...$invite, 'code' => $code];
    }

    /** @return array<string,mixed> */
    public function revokeStudentAccount(Scope $scope, string $studentId): array
    {
        $this->students->assertStudent($scope, $studentId);
        $this->store->revokeStudentAccount($scope, $studentId);
        return ['studentId' => $studentId, 'revoked' => true];
    }

    /**
     * @param array<array-key,mixed> $body
     * @return array<string,mixed>
     */
    public function activateInvite(AuthenticatedIdentity $identity, string $personId, array $body): array
    {
        Input::only($body, ['code']);
        $code = Input::text($body['code'] ?? null, 64);
        $invite = $this->store->findStudentInvite(hash('sha256', $code));
        if ($invite === null || (string) $invite['personId'] !== $personId) {
            throw new EducationError(404, 'not_found');
        }
        if (!$this->organizations->activeMember($personId, (string) $invite['organizationId'])) {
            throw new EducationError(403, 'access_denied');
        }
        /** @var non-empty-string $timezone */
        $timezone = $identity->timezone ?? 'UTC';
        $scope = new Scope(
            (string) $invite['organizationId'],
            $identity->accountId,
            $personId,
            $identity->locale ?? 'ru-RU',
            $timezone,
            (string) $invite['studentId'],
        );
        return $this->mutations->run(
            $scope,
            'activate_invite',
            fn(): array => $this->store->activateStudentAccount(
                (string) $invite['id'],
                (string) $invite['studentId'],
                (string) $invite['organizationId'],
                $identity->accountId,
                $personId,
            ),
        );
    }
}
