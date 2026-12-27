<?php

declare(strict_types=1);

namespace App\Storage\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Workspace\Application\SearchQuery;
use App\Workspace\Application\SearchSqlHelper;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WorkspaceDocuments
{
    public function __construct(
        private ConnectionInterface $db,
        private StorageAccess $access,
        private StorageStore $files,
    ) {}

    private function space(AuthenticatedIdentity $identity, string $org): ?string
    {
        try {
            // Search and dashboard reads neither create storage spaces nor grant
            // teachers access through a space's administrative account_id.
            return $this->files->existingSpaceId($this->access->studentScope($identity, $org));
        } catch (StorageError $error) {
            if ($error->status !== 403 && $error->status !== 404) {
                throw $error;
            }
            return null;
        }
    }

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function recent(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $space = $this->space($identity, $organizationId);
        if ($space === null) {
            return ['items' => [], 'total' => 0];
        }
        $rows = $this->db->createCommand(
            'SELECT f.id::text, f.path, v.size_bytes AS "sizeBytes", v.created_at::text AS "updatedAt",
                    count(*) OVER () AS total
             FROM storage.files f JOIN storage.versions v ON v.id = f.current_version_id
             WHERE f.space_id = CAST(:space AS uuid) AND f.deleted_at IS NULL
             ORDER BY v.created_at DESC, f.id DESC LIMIT 5',
            [':space' => $space],
        )->queryAll();
        $items = [];
        /** @var array<string,mixed> $row */
        foreach ($rows as $row) {
            unset($row['total']);
            $items[] = $row;
        }
        return ['items' => $items, 'total' => (int) ($rows[0]['total'] ?? 0)];
    }

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function search(SearchQuery $query): array
    {
        $spaces = [];
        foreach ($query->organizationIds('storage', 'education') as $org) {
            $space = $this->space($query->identity, $org);
            if ($space !== null) {
                $spaces[] = $space;
            }
        }
        if ($spaces === []) {
            return ['items' => [], 'total' => 0];
        }
        $match = SearchSqlHelper::matchExpr('f.path');
        $score = SearchSqlHelper::scoreExpr('f.path');
        $rows = $this->db->createCommand(
            "SELECT f.id::text, f.path, s.organization_id::text AS org, v.created_at::text AS updated,
                    {$score} AS score, count(*) OVER () AS total
             FROM storage.files f
             JOIN storage.spaces s ON s.id = f.space_id
             JOIN storage.versions v ON v.id = f.current_version_id
             WHERE f.space_id = ANY(CAST(:spaces AS uuid[])) AND f.deleted_at IS NULL AND {$match}
             ORDER BY score DESC, v.created_at DESC, f.id ASC LIMIT :limit",
            [
                ':spaces' => SearchSqlHelper::uuidArrayLiteral($spaces),
                ':q' => $query->query,
                ':likeQ' => $query->likePattern,
                ':limit' => $query->fetchLimit(),
            ],
        )->queryAll();
        $items = [];
        /** @var array<string,mixed> $row */
        foreach ($rows as $row) {
            $path = (string) $row['path'];
            $items[] = SearchSqlHelper::item(
                entityType: 'storage.file',
                entityId: (string) $row['id'],
                category: 'documents',
                title: basename(str_replace('\\', '/', $path)),
                subtitle: $path,
                snippet: $path,
                route: '/student/documents?fileId=' . (string) $row['id'],
                module: 'storage',
                organizationId: (string) $row['org'],
                updatedAt: (string) $row['updated'],
                score: (float) $row['score'],
            );
        }
        return ['items' => $items, 'total' => (int) ($rows[0]['total'] ?? 0)];
    }
}
