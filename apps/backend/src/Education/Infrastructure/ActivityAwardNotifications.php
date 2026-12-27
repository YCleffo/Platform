<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Education\Application\AchievementService;
use App\Education\Application\Scope;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;

/** Only persisted, active unlocks generate notices. No client award input. */
final readonly class ActivityAwardNotifications
{
    public function __construct(
        private AchievementService $achievements,
        private ParentNotifications $parents,
        private NotificationsService $notifications,
    ) {}

    public function notify(Scope $scope, string $student): void
    {
        foreach ($this->achievements->availableUnlocks($scope->organizationId, $student) as $row) {
            $personId = $row['personId'];
            $awardId = $row['id'];
            $this->notifications->notify(
                organizationId: $scope->organizationId,
                personId: $personId,
                request: new NotificationRequest(
                    category: 'activity',
                    kind: 'achievement_unlocked',
                    title: 'achievement_unlocked',
                    body: 'achievement_unlocked',
                    resourceType: 'achievement',
                    resourceId: $awardId,
                    resourcePath: '/student/achievements',
                    eventKey: 'education:achievement:' . $awardId,
                ),
            );
            $this->parents->achievement($scope, $student, $awardId);
        }
    }
}
