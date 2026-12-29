<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure;

use App\Activity\Application\ActivityAccess;
use App\Activity\Application\ActivityCatalogText;
use App\Activity\Application\ActivityPayload;
use App\Workspace\Application\SearchProviderInterface;
use App\Workspace\Application\SearchQuery;
use App\Workspace\Application\SearchSqlHelper;
use App\Workspace\Application\WorkspaceItemLabels;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ActivitySearchProvider implements SearchProviderInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityAccess $access,
        private ActivityCatalogText $text,
        private WorkspaceItemLabels $labels,
    ) {}

    public function categories(): array
    {
        return ['activities'];
    }

    public function moduleCode(): ?string
    {
        return 'activity';
    }

    public function isAvailable(SearchQuery $query): bool
    {
        if ($query->category !== null && $query->category !== 'activities') {
            return false;
        }
        return $query->isModuleEnabled('activity') && $query->hasPermission('activity.use');
    }

    public function search(SearchQuery $query): array
    {
        $description = ActivityCatalogText::DESCRIPTION;
        $expr = "i.title || ' ' || COALESCE({$description}, '')";
        $matchExpr = SearchSqlHelper::matchExpr($expr);
        $scoreExpr = SearchSqlHelper::scoreExpr($expr);

        $rows = $this->db->createCommand(
            "SELECT i.id::text, i.organization_id::text AS \"organizationId\",
                    i.plugin_code AS \"pluginCode\", i.author_person_id::text AS \"authorPersonId\",
                    i.title, {$description} AS description, i.status, i.visibility,
                    i.updated_at::text AS \"updatedAt\",
                    v.config::text AS \"configJson\",
                    {$scoreExpr} AS score
             FROM activity.items i
             LEFT JOIN activity.versions v ON v.id = i.active_version_id AND v.activity_id = i.id
             WHERE i.organization_id = ANY(CAST(:orgs AS uuid[]))
               AND i.deleted_at IS NULL
               AND i.status <> 'ARCHIVED'
               AND {$matchExpr}
             ORDER BY score DESC, i.updated_at DESC, i.id ASC",
            [
                ':orgs' => SearchSqlHelper::uuidArrayLiteral($query->organizationIds('activity')),
                ':q' => $query->query,
                ':catalogText' => json_encode($this->text->descriptions($query->locale), JSON_THROW_ON_ERROR),
                ':likeQ' => $query->likePattern,
            ],
        )->query();

        $policy = $this->access->policy();
        $items = [];
        $total = 0;
        $allowed = [];

        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $organization = (string) $r['organizationId'];
            $allowed[$organization] ??= $this->access->availability->enabledCodes($organization, $query->accountId);
            if (!in_array($r['pluginCode'], $allowed[$organization], true)) {
                continue;
            }
            $r['config'] = ActivityPayload::decodeObject((string) ($r['configJson'] ?? '{}'));
            if (!$policy->canAccessActivity($query->identity, (string) $r['organizationId'], $r)) {
                continue;
            }
            ++$total;
            if (count($items) >= $query->fetchLimit()) {
                continue;
            }
            $route = '/activities';
            if ($r['status'] === 'PUBLISHED') {
                $route = '/activities/' . (string) $r['id'] . '/run';
            } elseif ($query->hasPermission('activity.create')
                && ($r['authorPersonId'] === $query->personId || $this->access->isOrgAdmin($query->accountId))) {
                $route = '/activities/studio/' . (string) $r['id'];
            }
            $desc = (string) ($r['description'] ?? '');
            $items[] = SearchSqlHelper::item(
                entityType: 'activity.definition',
                entityId: (string) $r['id'],
                category: 'activities',
                title: (string) $r['title'],
                subtitle: $this->labels->activity($r['pluginCode'], (string) $r['status'], $query->locale),
                snippet: SearchSqlHelper::snippet($desc !== '' ? $desc : (string) $r['title'], $query->query),
                route: $route,
                module: 'activity',
                organizationId: (string) $r['organizationId'],
                updatedAt: isset($r['updatedAt']) ? (string) $r['updatedAt'] : null,
                score: (float) ($r['score'] ?? 0.0),
            );
        }

        return ['items' => $items, 'totalsByCategory' => ['activities' => $total]];
    }
}
