<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Education\Application\CurriculumService;
use App\Education\Infrastructure\PersonalDataContributor;
use DateTimeImmutable;

require_once __DIR__ . '/HomeworkFixture.php';

final class EducationSubjectAccountsTest extends HomeworkFixture
{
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
