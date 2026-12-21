<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;
use App\Education\Application\ParentScope;
use App\Education\Application\Scope;
use App\Workspace\Application\EducationRoleProvider;

final readonly class WorkspaceEducationRoles implements EducationRoleProvider
{
    public function __construct(private EducationAccess $access) {}

    public function roles(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $scopes = $this->scopes($identity, $organizationId);
        return [
            'teacher' => $scopes['teacher'] !== null,
            'student' => $scopes['student'] !== null,
            'parent' => $scopes['parents'] !== [],
        ];
    }

    /** @return array{teacher: ?Scope, student: ?Scope, parents: list<ParentScope>} */
    public function scopes(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $teacher = $this->resolve(fn() => $this->access->scope($identity, $organizationId, 'education.access'));
        $student = $this->resolve(fn() => $this->access->studentScope($identity, $organizationId, 'education.student.use'));
        return [
            'teacher' => $teacher,
            'student' => $student,
            'parents' => $this->access->parentScopes($identity, $organizationId),
        ];
    }

    /** @param callable(): Scope $read */
    private function resolve(callable $read): ?Scope
    {
        try {
            return $read();
        } catch (EducationError $error) {
            if (!in_array($error->status, [403, 404], true)) {
                throw $error;
            }
            return null;
        }
    }
}
