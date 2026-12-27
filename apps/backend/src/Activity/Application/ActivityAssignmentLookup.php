<?php

declare(strict_types=1);

namespace App\Activity\Application;

interface ActivityAssignmentLookup
{
    /** @return list<array{id:string,targetType:string,targetId:string,pluginCode:string}> */
    public function activeForActivity(string $organization, string $activity): array;

    /**
     * @param list<string> $ids
     * @return list<array{id:string,targetType:string,targetId:string,pluginCode:string}>
     */
    public function activeByIds(string $organization, array $ids): array;

    /**
     * @param list<string> $ids
     * @return list<array{id:string,participant:string,recipient:?string,published:?string,pluginCode:string,assignmentId:?string,state:string}>
     */
    public function attemptsByIds(string $organization, array $ids): array;

    /** @return array{targetType:string,targetId:string,assignedBy:string}|null */
    public function forReview(string $organization, string $assignment): ?array;
}
