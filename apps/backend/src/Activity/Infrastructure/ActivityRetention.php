<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure;

use App\Activity\Application\ActivityPrivacyService;
use App\Core\Privacy\Infrastructure\SubjectRetention;

/** The same subject can participate in multiple organizations without an Education workspace. */
final readonly class ActivityRetention extends SubjectRetention
{
    public function resourceType(): string
    {
        return ActivityPrivacyService::RESOURCE;
    }

    public function category(): string
    {
        return 'activity';
    }

    protected function subjects(int $limit, ?string $subject): array
    {
        /** @var list<string> $subjects */
        $subjects = $this->db->createCommand(<<<'SQL'
            SELECT DISTINCT participant_person_id::text FROM activity.attempts
            WHERE CAST(:subject AS uuid) IS NULL OR participant_person_id = CAST(:subject AS uuid)
            ORDER BY 1 LIMIT :limit
            SQL, [':subject' => $subject, ':limit' => $limit])->queryColumn();
        return $subjects;
    }
}
