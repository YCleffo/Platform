<?php

declare(strict_types=1);

namespace App\Workspace\Infrastructure\Dashboard;

use App\Notifications\Application\NotificationContent;
use App\Notifications\Application\NotificationsAvailability;
use App\Notifications\Application\NotificationsService;
use App\Workspace\Application\DashboardContext;
use App\Workspace\Application\DashboardProviderInterface;

final readonly class NotificationsDashboardProvider implements DashboardProviderInterface
{
    public function __construct(
        private NotificationsService $notifications,
        private NotificationContent $content,
        private NotificationsAvailability $availability,
    ) {}

    public function code(): string
    {
        return 'notifications';
    }

    public function moduleCode(): ?string
    {
        return 'notifications';
    }

    public function isAvailable(DashboardContext $context): bool
    {
        return $context->isModuleEnabled('notifications') && $context->hasPermission('notifications.use') && $this->availability->ready();
    }

    public function provide(DashboardContext $context): array
    {
        $center = $context->studentView ? '/student/notifications' : '/notifications-center';
        if ($context->studentId !== null) {
            $center = '/parent/notifications?' . http_build_query([
                'child' => $context->studentId,
                'organization' => $context->organizationId,
            ]);
        }
        $inbox = $this->notifications->listNotifications(
            $context->identity,
            $context->organizationId,
            ['limit' => 5],
            $context->studentId,
        );
        $unreadCount = (int) $inbox['unreadCount'];
        /** @var list<array<string, mixed>> $latest */
        $latest = is_array($inbox['items'] ?? null) ? $inbox['items'] : [];

        $recentActivity = [];
        /** @var array<string, mixed> $n */
        foreach ($latest as $index => $n) {
            $heading = $this->content->summary((string) $n['kind'], (string) $n['title'], $context->locale);
            $latest[$index]['displayTitle'] = $heading;
            $recentActivity[] = [
                'type' => 'notification',
                'id' => (string) $n['id'],
                'title' => $heading,
                'module' => 'notifications',
                'occurredAt' => (string) $n['createdAt'],
                'route' => $center,
            ];
        }

        return [
            'summary' => ['unreadNotifications' => $unreadCount],
            'widgets' => [[
                'id' => 'notifications.unread',
                'module' => 'notifications',
                'title' => $context->label('workspace.section.notifications.center.title'),
                'data' => [
                    'unreadCount' => $unreadCount,
                    'items' => $latest,
                ],
            ]],
            'quickActions' => [[
                'key' => 'notifications.center',
                'label' => $context->label('workspace.section.notifications.center.title'),
                'route' => $center,
                'module' => 'notifications',
            ]],
            'recentActivity' => $recentActivity,
        ];
    }
}
