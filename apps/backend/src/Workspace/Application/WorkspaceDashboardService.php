<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Internationalization\Application\LocaleContext;
use App\Core\Internationalization\Application\SupportedLocales;
use App\Core\Internationalization\Application\TranslationService;
use App\Notifications\Application\NotificationsAvailability;
use App\Shared\Application\HttpError;
use App\Workspace\Domain\WorkspaceAccess;
use Psr\Log\LoggerInterface;

final readonly class WorkspaceDashboardService
{
    public function __construct(
        private WorkspaceAccess $access,
        private DashboardProviderRegistry $registry,
        private LoggerInterface $logger,
        private NotificationsAvailability $notifications,
        private SupportedLocales $locales,
        private TranslationService $translations,
    ) {}

    /** @return array{organizations: list<array{id: string, name: string}>, availableModules: list<string>, notificationsAvailable: bool} */
    public function getContext(AuthenticatedIdentity $identity): array
    {
        $organizations = $this->access->organizationOptions($identity);
        $scopes = $this->access->enabledModulesByOrganization($identity, ['', ...array_column($organizations, 'id')]);
        // A module granted in a single membership is still a candidate. The selected
        // organization's capabilities must permit it before the client enables it.
        $available = [];
        foreach ($scopes as $modules) {
            $available += $modules;
        }

        return [
            'organizations' => $organizations,
            'availableModules' => self::availableModules($available),
            'notificationsAvailable' => $this->notifications->ready(),
        ];
    }

    /**
     * @param array<string, bool> $enabledModules
     * @return list<string>
     */
    private static function availableModules(array $enabledModules): array
    {
        $codes = array_keys(array_filter($enabledModules));
        sort($codes);
        return $codes;
    }

    /** @return array<string, mixed> */
    public function getDashboard(
        AuthenticatedIdentity $identity,
        string $organizationId,
        ?string $studentId = null,
        bool $studentView = false,
        ?LocaleContext $locale = null,
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $cleanStudentId = $studentId !== null && $studentId !== '' ? Uuid::assertAny($studentId, 'studentId') : null;

        if ($studentView && $cleanStudentId !== null) {
            throw new HttpError(422, 'invalid_input');
        }
        $familyView = $cleanStudentId !== null;
        $enabledModulesMap = $this->access->enabledModulesByOrganization($identity, [$orgId])[$orgId];
        $educationRoles = $this->access->educationRoles($identity, $orgId, $personId);
        $permissions = $this->access->availablePermissionCodes($identity);

        $context = new DashboardContext(
            identity: $identity,
            organizationId: $orgId,
            accountId: $identity->accountId,
            personId: $personId,
            permissions: $permissions,
            isSuperadmin: $this->access->isSuperadmin($identity),
            isOrgAdmin: $this->access->isOrgAdmin($identity),
            enabledModules: $enabledModulesMap,
            educationRoles: $educationRoles,
            locale: $locale?->locale->tag ?? $this->locales->resolve($identity->locale ?? '')->tag,
            translations: $this->translations,
            studentId: $cleanStudentId,
            studentView: $studentView,
        );

        $summary = [];
        $widgets = [];
        $quickActions = [];
        $recentActivity = [];
        $unavailableProviders = [];

        foreach ($this->registry->all() as $provider) {
            if (($studentView || $familyView) && !in_array($provider->code(), ['education', 'notifications'], true)) {
                continue;
            }
            $moduleCode = $provider->moduleCode();
            if ($moduleCode !== null && !$context->isModuleEnabled($moduleCode)) {
                continue;
            }
            if (!$provider->isAvailable($context)) {
                continue;
            }
            try {
                $data = $provider->provide($context);
            } catch (\Throwable $failure) {
                if ((($studentView || $familyView) && $provider->code() === 'education')
                    || ($failure instanceof HttpError && $failure->status < 500)) {
                    throw $failure;
                }
                $unavailableProviders[] = $provider->code();
                $this->logger->warning('Workspace dashboard provider unavailable', [
                    'provider' => $provider->code(),
                    'failureClass' => $failure::class,
                ]);
                continue;
            }
            if (isset($data['summary'])) {
                foreach ($data['summary'] as $k => $v) {
                    $summary[$k] = $v;
                }
            }
            if (isset($data['widgets'])) {
                foreach ($data['widgets'] as $w) {
                    $widgets[] = $w;
                }
            }
            if (isset($data['quickActions'])) {
                foreach ($data['quickActions'] as $qa) {
                    $quickActions[] = $qa;
                }
            }
            if (isset($data['recentActivity'])) {
                foreach ($data['recentActivity'] as $ra) {
                    $recentActivity[] = $ra;
                }
            }
        }

        $requiredWidget = $studentView ? 'education.student' : ($familyView ? 'education.overview' : null);
        if ($requiredWidget !== null && !in_array($requiredWidget, array_column($widgets, 'id'), true)) {
            throw new HttpError(403, 'access_denied');
        }

        usort($recentActivity, static function (array $a, array $b): int {
            return strcmp((string) ($b['occurredAt'] ?? ''), (string) ($a['occurredAt'] ?? ''));
        });
        $recentActivity = array_slice($recentActivity, 0, 20);

        return [
            'organizationId' => $orgId,
            'accountId' => $identity->accountId,
            'personId' => $personId,
            'roleContext' => [
                'roles' => $identity->roles,
                'isSuperadmin' => $context->isSuperadmin,
                'isOrgAdmin' => $context->isOrgAdmin,
                'education' => $educationRoles,
            ],
            'availableModules' => self::availableModules($enabledModulesMap),
            'unavailableProviders' => $unavailableProviders,
            'summary' => $summary,
            'widgets' => $widgets,
            'quickActions' => $quickActions,
            'recentActivity' => $recentActivity,
        ];
    }
}
