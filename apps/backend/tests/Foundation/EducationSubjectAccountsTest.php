<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Education\Application\CurriculumService;
use App\Education\Application\StudentStorageAccess;
use App\Education\Infrastructure\PersonalDataContributor;
use DateTimeImmutable;

require_once __DIR__ . '/HomeworkFixture.php';

final class EducationSubjectAccountsTest extends HomeworkFixture
{
    public function testStorageTransferRequiresAnActiveMemberAndChecksTheAccountWhenPresent(): void
    {
        $access = $this->container->get(StudentStorageAccess::class);
        $org = $this->teacher->organizationId;
        $student = $this->learner['id'];
        $account = $this->learner['accountId'];
        $person = $this->learner['personId'];
        self::assertTrue($access->allowsTransfer($org, $student, $account));
        self::assertTrue($access->allowsTransfer($org, $student, null));
        self::assertFalse($access->allowsTransfer($org, $student, $this->peer['accountId']));
        self::assertFalse($access->allowsTransfer($this->outsider->organizationId, $student, $account));
        self::assertFalse($access->allowsTransfer($this->outsider->organizationId, $student, null));
        foreach ([
            ["UPDATE core.persons SET status='inactive' WHERE id=:id", $person, false],
            ["UPDATE core.organization_memberships SET status='left',left_at=now() WHERE person_id=:id", $person, false],
            ["UPDATE core.accounts SET status='disabled',disabled_at=now() WHERE id=:id", $account, true],
            ["UPDATE core.accounts SET status='archived',archived_at=now() WHERE id=:id", $account, true],
            ['UPDATE education.student_accounts SET revoked_at=now() WHERE account_id=:id', $account, true],
        ] as [$sql, $id, $deviceAllowed]) {
            $step = $this->db->beginTransaction();
            try {
                self::assertSame(1, $this->db->createCommand($sql, [':id' => $id])->execute());
                self::assertFalse($access->allowsTransfer($org, $student, $account));
                self::assertSame($deviceAllowed, $access->allowsTransfer($org, $student, null));
                self::assertTrue($access->allowsTransfer($org, $this->peer['id'], $this->peer['accountId']));
            } finally {
                $step->rollBack();
            }
        }
    }

    public function testArchivedTeacherKeepsOwnAssignmentsButDoesNotReceiveOtherTeachersData(): void
    {
        $other = $this->education->write('create_group', $this->colleague, ['name' => 'Other group']);
        $external = $this->education->write('create_group', $this->outsider, ['name' => 'External group']);
        $curriculum = $this->container->get(CurriculumService::class);
        foreach ([[$this->teacher, $this->group], [$this->colleague, $other], [$this->outsider, $external]] as [$teacher, $group]) {
            $curriculum->write('set_group_teachers', $teacher, ['accountIds' => [$teacher->accountId]], $group['id']);
        }
        $this->db->createCommand(
            "UPDATE core.accounts SET status='archived', archived_at=now() WHERE id=:account",
            [':account' => $this->teacher->accountId],
        )->execute();

        $export = $this->container->get(PersonalDataContributor::class);
        foreach ([
            $this->teacher->personId => [$this->group['id']],
            $this->colleague->personId => [$other['id']],
            $this->outsider->personId => [$external['id']],
            $this->learner['personId'] => [],
            $this->id() => [],
        ] as $subject => $groups) {
            $section = $export->collect(new PersonalDataExportContext(
                $subject,
                $this->id(),
                $this->teacher->personId,
                $this->teacher->accountId,
                null,
                new DateTimeImmutable(),
            ));
            $roles = array_filter(
                $section->records,
                static fn(array $row): bool => $row['type'] === 'group_teacher_assignment',
            );
            self::assertSame($groups, array_column($roles, 'groupId'));
        }
    }
}
