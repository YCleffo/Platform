<?php

declare(strict_types=1);

namespace App\Education\Application;

interface CurriculumStore
{
    public function programs(Scope $scope, int $offset): array;
    public function program(Scope $scope, string $id): array;
    /** @return array<string,mixed> */
    public function saveProgram(Scope $scope, ?string $id, array $values): array;
    /** @return array<string,mixed> */
    public function saveModule(Scope $scope, ?string $id, ?string $programId, array $values): array;
    public function module(Scope $scope, string $id): array;
    /** @return array<string,mixed> */
    public function saveCurriculumLesson(Scope $scope, ?string $id, ?string $moduleId, array $values): array;
    public function curriculumLesson(Scope $scope, string $id): array;
    public function groupPrograms(Scope $scope, string $groupId): array;
    /** @return array<string,mixed> */
    public function assignProgram(Scope $scope, string $groupId, string $programId): array;
    /** @return array{programs:list<array<string,mixed>>} */
    public function progress(Scope $scope, ?string $groupId, ?string $studentId): array;
    public function bindLesson(Scope $scope, string $lessonId, ?string $curriculumLessonId): void;
    /** @return array{ownerAccountId:string,canAssign:bool,items:list<array{accountId:string,personId:string,assigned:bool}>} */
    public function teachers(Scope $scope, string $groupId): array;
    public function setTeachers(Scope $scope, string $groupId, array $accountIds): array;
    public function delegatedScope(Scope $scope, string $type, string $id): Scope;
}
