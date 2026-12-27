<?php

declare(strict_types=1);

namespace App\Workspace\Infrastructure\Search;

use App\Notifications\Application\NotificationsAvailability;
use App\Workspace\Application\SearchProviderInterface;
use App\Workspace\Application\SearchQuery;
use App\Workspace\Application\SearchSqlHelper;
use App\Workspace\Domain\WorkspaceAccess;

final readonly class SectionSearchProvider implements SearchProviderInterface
{
    public function __construct(
        private WorkspaceAccess $access,
        private NotificationsAvailability $notifications,
    ) {}

    /** @return list<array{id: string, title: string, titleRu: string, keywords: string, subtitle: string, route: string, module: string, requiredModule: ?string, requiredPermission: ?string}> */
    private static function catalog(): array
    {
        return [
            [
                'id' => 'workspace.dashboard',
                'title' => 'Dashboard',
                'titleRu' => 'Главная панель',
                'keywords' => 'dashboard workspace overview главная панель обзор дашборд',
                'subtitle' => 'Workspace',
                'route' => '/workspace',
                'module' => 'workspace',
                'requiredModule' => 'workspace',
                'requiredPermission' => 'workspace.use',
            ],
            [
                'id' => 'workspace.trash',
                'title' => 'Trash',
                'titleRu' => 'Корзина',
                'keywords' => 'trash deleted restore bin корзина удаленные восстановить',
                'subtitle' => 'Workspace Trash',
                'route' => '/trash',
                'module' => 'workspace',
                'requiredModule' => 'workspace',
                'requiredPermission' => 'workspace.use',
            ],
            [
                'id' => 'workspace.operations',
                'title' => 'Operations & Undo',
                'titleRu' => 'Операции и отмена',
                'keywords' => 'operations undo history actions операции отмена действия',
                'subtitle' => 'Action Engine',
                'route' => '/workspace?panel=operations',
                'module' => 'workspace',
                'requiredModule' => 'workspace',
                'requiredPermission' => 'workspace.use',
            ],
            [
                'id' => 'notifications.center',
                'title' => 'Notifications',
                'titleRu' => 'Уведомления',
                'keywords' => 'notifications alerts push unread уведомления оповещения',
                'subtitle' => 'Notifications Center',
                'route' => '/notifications-center',
                'module' => 'notifications',
                'requiredModule' => 'notifications',
                'requiredPermission' => 'notifications.use',
            ],
            [
                'id' => 'chat.rooms',
                'title' => 'Messages & Chats',
                'titleRu' => 'Сообщения и чаты',
                'keywords' => 'chat messages rooms dialogs чаты сообщения диалоги',
                'subtitle' => 'Universal Chat',
                'route' => '/chat',
                'module' => 'chat',
                'requiredModule' => 'chat',
                'requiredPermission' => 'chat.use',
            ],
            [
                'id' => 'activity.studio',
                'title' => 'Activities & Tests',
                'titleRu' => 'Активности и тесты',
                'keywords' => 'activity tests quizzes assessment активности тесты задания тренажер',
                'subtitle' => 'Activity Engine',
                'route' => '/activities',
                'module' => 'activity',
                'requiredModule' => 'activity',
                'requiredPermission' => 'activity.use',
            ],
            [
                'id' => 'storage.files',
                'title' => 'Drive',
                'titleRu' => 'Диск',
                'keywords' => 'drive files storage documents media диск файлы документы хранилище',
                'subtitle' => 'Storage',
                'route' => '/drive',
                'module' => 'storage',
                'requiredModule' => 'media',
                'requiredPermission' => null,
            ],
            [
                'id' => 'education.schedule',
                'title' => 'Education Schedule',
                'titleRu' => 'Расписание и уроки',
                'keywords' => 'education schedule lessons groups homework расписание уроки группы домашнее задание',
                'subtitle' => 'Education',
                'route' => '/calendar',
                'module' => 'education',
                'requiredModule' => 'education',
                'requiredPermission' => 'education.access',
            ],
            [
                'id' => 'device_management.devices',
                'title' => 'Devices & Classrooms',
                'titleRu' => 'Устройства и классы',
                'keywords' => 'devices computers classrooms workstations устройства компьютеры классы',
                'subtitle' => 'Device Management',
                'route' => '/devices',
                'module' => 'device_management',
                'requiredModule' => 'device_management',
                'requiredPermission' => 'education.devices.manage',
            ],
            [
                'id' => 'core.privacy',
                'title' => 'Privacy & GDPR',
                'titleRu' => 'Приватность и ПДн',
                'keywords' => 'privacy gdpr export erasure consent приватность персональные данные',
                'subtitle' => 'Core Privacy',
                'route' => '/admin/privacy/registry',
                'module' => 'core',
                'requiredModule' => null,
                'requiredPermission' => 'core.privacy.read',
            ],
        ];
    }

    public function categories(): array
    {
        return ['sections'];
    }

    public function moduleCode(): ?string
    {
        return null;
    }

    public function isAvailable(SearchQuery $query): bool
    {
        return $query->category === null || $query->category === 'sections';
    }

    public function search(SearchQuery $query): array
    {
        $needle = mb_strtolower($query->query);
        $items = [];
        $total = 0;

        foreach (self::catalog() as $entry) {
            if ($entry['requiredModule'] !== null && !$query->isModuleEnabled($entry['requiredModule'])) {
                continue;
            }
            if ($entry['requiredPermission'] !== null && !$query->hasPermission($entry['requiredPermission'])) {
                continue;
            }

            $haystack = mb_strtolower($entry['title'] . ' ' . $entry['titleRu'] . ' ' . $entry['keywords'] . ' ' . $entry['subtitle']);
            $score = 0.0;
            if (str_contains($haystack, $needle)) {
                $score = 0.85;
            } else {
                $tokens = preg_split('/\s+/u', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $matchedTokens = 0;
                foreach ($tokens as $tok) {
                    if ($tok !== '' && str_contains($haystack, $tok)) {
                        ++$matchedTokens;
                    }
                }
                if ($tokens !== [] && $matchedTokens > 0) {
                    $score = 0.4 + (0.3 * ($matchedTokens / count($tokens)));
                }
            }

            if ($score <= 0.0) {
                continue;
            }

            if ($entry['id'] === 'notifications.center' && !$this->notifications->ready()) {
                continue;
            }
            if ($entry['id'] === 'device_management.devices'
                && (!$query->isModuleEnabled('education') || !$query->hasPermission('education.access'))) {
                continue;
            }
            if ($entry['id'] === 'education.schedule') {
                $roles = $this->access->educationRoles($query->identity, $query->organizationId, $query->personId);
                if (!$roles['teacher'] && !$roles['student'] && !$roles['parent']) {
                    continue;
                }
                $entry['route'] = $roles['teacher'] ? '/calendar' : ($roles['student'] ? '/student/schedule' : '/parent/schedule');
            }
            $title = str_starts_with($query->locale, 'ru') ? $entry['titleRu'] : $entry['title'];
            ++$total;
            $items[] = SearchSqlHelper::item(
                entityType: 'workspace.section',
                entityId: $entry['id'],
                category: 'sections',
                title: $title,
                subtitle: $entry['subtitle'],
                snippet: $title,
                route: $entry['route'],
                module: $entry['module'],
                organizationId: $query->organizationId,
                updatedAt: null,
                score: $score,
            );
        }

        return ['items' => $items, 'totalsByCategory' => ['sections' => $total]];
    }
}
