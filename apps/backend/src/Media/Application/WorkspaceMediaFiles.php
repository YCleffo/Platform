<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Workspace\Application\SearchQuery;
use App\Workspace\Application\SearchSqlHelper;
use App\Workspace\Application\WorkspaceItemLabels;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WorkspaceMediaFiles
{
    public function __construct(
        private ConnectionInterface $db,
        private MediaService $media,
        private MediaAccessAuthorizer $authorizer,
        private WorkspaceItemLabels $labels,
    ) {}

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function recent(MediaScope $scope): array
    {
        $page = $this->media->listAssets($scope, ['sort' => 'date', 'limit' => 5]);
        $fields = array_flip(['id', 'kind', 'originalName', 'status', 'sizeBytes', 'updatedAt']);
        return [
            'items' => array_map(static fn(array $item): array => array_intersect_key($item, $fields), $page['items']),
            'total' => $page['total'],
        ];
    }

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function search(SearchQuery $query): array
    {
        $match = SearchSqlHelper::matchExpr('a.original_name');
        $score = SearchSqlHelper::scoreExpr('a.original_name');

        // Apply the shared ACL before the result cap. Other people's private
        // matches must not displace a visible file or inflate the facet count.
        return $this->db->transaction(function () use ($query, $match, $score): array {
            $visible = MediaService::VISIBLE_IN_DRIVE;
            $this->db->createCommand(
                "DECLARE workspace_media_matches NO SCROLL CURSOR FOR
                 SELECT a.id::text, a.organization_id::text AS \"organizationId\",
                        a.owner_person_id::text AS \"ownerPersonId\", a.storage_key::text AS \"storageKey\",
                        a.kind, a.original_name AS \"originalName\", a.original_mime AS \"originalMime\",
                        a.updated_at::text AS \"updatedAt\", {$score} AS score
                 FROM media.assets a
                 WHERE a.organization_id = ANY(CAST(:orgs AS uuid[]))
                   AND {$visible} AND {$match}
                 ORDER BY score DESC, a.updated_at DESC, a.id ASC",
                [
                    ':orgs' => SearchSqlHelper::uuidArrayLiteral($query->organizationIds('media')),
                    ':q' => $query->query,
                    ':likeQ' => $query->likePattern,
                ],
            )->execute();
            $total = 0;
            $items = [];
            $limit = SearchQuery::MAX_RESULTS;
            do {
                $rows = $this->db->createCommand("FETCH FORWARD {$limit} FROM workspace_media_matches")->queryAll();
                /** @var array<string,list<array<string,mixed>>> $groups */
                $groups = [];
                /** @var array<string,mixed> $row */
                foreach ($rows as $row) {
                    $groups[(string) $row['organizationId']][] = $row;
                }
                $readable = [];
                foreach ($groups as $org => $group) {
                    $readable += $this->media->readableIds(new MediaScope($org, $query->identity), $group, $this->authorizer);
                }
                /** @var array<string,mixed> $row */
                foreach ($rows as $row) {
                    $id = (string) $row['id'];
                    if (!isset($readable[$id])) {
                        continue;
                    }
                    if ($total < $query->fetchLimit()) {
                        $items[] = SearchSqlHelper::item(
                            entityType: 'media.asset',
                            entityId: $id,
                            category: 'documents',
                            title: (string) $row['originalName'],
                            subtitle: $this->labels->media((string) $row['kind'], (string) $row['originalMime'], $query->locale),
                            snippet: (string) $row['originalName'],
                            route: '/drive?assetId=' . $id,
                            module: 'media',
                            organizationId: (string) $row['organizationId'],
                            updatedAt: (string) $row['updatedAt'],
                            score: (float) $row['score'],
                        );
                    }
                    ++$total;
                }
            } while (count($rows) === $limit);
            $this->db->createCommand('CLOSE workspace_media_matches')->execute();
            return ['items' => $items, 'total' => $total];
        });
    }
}
