<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Education\Application\Scope;
use App\Notifications\Application\NotificationsService;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Only persisted, active unlocks generate notices. No client award input. */
final readonly class ActivityAwardNotifications
{
    public function __construct(
        private ConnectionInterface $db,
        private ParentNotifications $parents,
        private NotificationsService $notifications,
    ) {}

    public function notify(Scope $scope, string $student): void
    {
        $rows = $this->db->createCommand(
            'SELECT u.id::text,s.person_id::text FROM education.achievement_unlocks u
            JOIN education.students s ON s.id=u.student_id AND s.organization_id=u.organization_id
            WHERE u.organization_id=CAST(:org AS uuid) AND u.student_id=CAST(:student AS uuid) AND u.revoked_at IS NULL',
            [':org' => $scope->organizationId, ':student' => $student],
        )->queryAll();
        foreach ($rows as $row) {
            $personId = $row['person_id'] ?? null;
            $awardId = $row['id'] ?? null;
            if (!is_string($personId) || !is_string($awardId)) {
                continue;
            }
            $this->notifications->notify(
                organizationId: $scope->organizationId,
                personId: $personId,
                category: 'activity',
                kind: 'achievement_unlocked',
                title: 'achievement_unlocked',
                body: 'achievement_unlocked',
                resourceType: 'achievement',
                resourceId: $awardId,
                resourcePath: '/student/achievements',
                eventKey: 'education:achievement:' . $awardId,
            );
            $this->parents->achievement($scope, $student, $awardId);
        }
    }
}
