<?php

declare(strict_types=1);

namespace App\Workspace\Infrastructure\Search;

use App\Core\Internationalization\Application\SupportedLocales;
use App\Core\Internationalization\Application\TranslationService;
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
        private TranslationService $translations,
        private SupportedLocales $locales,
    ) {}

    /** @return list<array{id: string, keywords: string, route: string, module: string, requiredModule: ?string, requiredPermission: ?string}> */
    private static function catalog(): array
    {
        return [
            [
                'id' => 'workspace.dashboard',
                'keywords' => 'dashboard workspace overview главная панель обзор дашборд',
                'route' => '/workspace',
                'module' => 'workspace',
                'requiredModule' => 'workspace',
                'requiredPermission' => 'workspace.use',
            ],
            [
                'id' => 'workspace.trash',
                'keywords' => 'trash deleted restore bin корзина удаленные восстановить',
                'route' => '/trash',
                'module' => 'workspace',
                'requiredModule' => 'workspace',
                'requiredPermission' => 'workspace.use',
            ],
            [
                'id' => 'workspace.operations',
                'keywords' => 'operations undo history actions action engine операции отмена действия',
                'route' => '/workspace?panel=operations',
                'module' => 'workspace',
                'requiredModule' => 'workspace',
                'requiredPermission' => 'workspace.use',
            ],
            [
                'id' => 'notifications.center',
                'keywords' => 'notifications alerts push unread уведомления оповещения',
                'route' => '/notifications-center',
                'module' => 'notifications',
                'requiredModule' => 'notifications',
                'requiredPermission' => 'notifications.use',
            ],
            [
                'id' => 'chat.rooms',
                'keywords' => 'chat messages rooms dialogs universal chat чаты сообщения диалоги',
                'route' => '/chat',
                'module' => 'chat',
                'requiredModule' => 'chat',
                'requiredPermission' => 'chat.use',
            ],
            [
                'id' => 'activity.studio',
                'keywords' => 'activity tests quizzes assessment activity engine активности тесты задания тренажер',
                'route' => '/activities',
                'module' => 'activity',
                'requiredModule' => 'activity',
                'requiredPermission' => 'activity.use',
            ],
            [
                'id' => 'storage.files',
                'keywords' => 'drive files storage documents media диск файлы документы хранилище',
                'route' => '/drive',
                'module' => 'storage',
                'requiredModule' => 'media',
                'requiredPermission' => null,
            ],
            [
                'id' => 'education.schedule',
                'keywords' => 'education schedule lessons groups homework расписание уроки группы домашнее задание',
                'route' => '/calendar',
                'module' => 'education',
                'requiredModule' => 'education',
                'requiredPermission' => 'education.access',
            ],
            [
                'id' => 'device_management.devices',
                'keywords' => 'devices computers classrooms workstations устройства компьютеры классы',
                'route' => '/devices',
                'module' => 'device_management',
                'requiredModule' => 'device_management',
                'requiredPermission' => 'education.devices.manage',
            ],
            [
                'id' => 'core.privacy',
                'keywords' => 'privacy gdpr export erasure consent core privacy приватность персональные данные',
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

            // A user can search in either language, independently of the displayed locale.
            $key = 'workspace.section.' . $entry['id'];
            $titles = $subtitles = [];
            foreach ($this->locales->tags() as $tag) {
                $titles[$tag] = $this->translations->forAccount($key . '.title', $tag);
                $subtitles[$tag] = $this->translations->forAccount($key . '.subtitle', $tag);
            }
            $haystack = mb_strtolower($entry['keywords'] . ' ' . implode(' ', $titles) . ' ' . implode(' ', $subtitles));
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
            $title = $titles[$query->locale];
            ++$total;
            $items[] = SearchSqlHelper::item(
                entityType: 'workspace.section',
                entityId: $entry['id'],
                category: 'sections',
                title: $title,
                subtitle: $subtitles[$query->locale],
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
