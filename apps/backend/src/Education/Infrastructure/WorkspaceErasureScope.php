<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Core\Privacy\Application\SubjectAccountScope;

/** One approved person's roster and assignments. A guardian link alone never selects a learner's work. */
final readonly class WorkspaceErasureScope
{
    /** @var array{':subject':string} */
    public array $params;
    public string $accounts;
    public string $owned;
    public string $groups;
    public string $lessons;
    public string $students;
    public string $otherLearners;
    public string $assignments;

    public function __construct(public string $personId)
    {
        $subject = new SubjectAccountScope($personId);
        $this->accounts = $subject->sql;
        $this->params = $subject->params;
        $this->owned = "(owner_person_id = CAST(:subject AS uuid) OR owner_account_id IN ({$this->accounts}))";
        $this->groups = "SELECT id FROM education.groups WHERE {$this->owned}";
        $this->lessons = "SELECT id FROM education.lessons WHERE {$this->owned}";
        $this->students = "SELECT id FROM education.students WHERE person_id = CAST(:subject AS uuid)
            OR owner_account_id IN ({$this->accounts})";
        $this->otherLearners = "owner_account_id IN ({$this->accounts}) AND person_id <> CAST(:subject AS uuid)";
        $this->assignments = 'SELECT id FROM education.homework_assignments WHERE author_person_id = CAST(:subject AS uuid)
            OR group_id IN (SELECT id FROM education.groups WHERE owner_person_id = CAST(:subject AS uuid))
            OR lesson_id IN (SELECT id FROM education.lessons WHERE owner_person_id = CAST(:subject AS uuid))';
    }
}
