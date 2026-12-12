<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Plugin catalog and canonical activity bootstrap responsibilities of the Universal Activity Engine.
 */
final readonly class ActivityPluginCatalogService
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityAccess $access,
        private ActivityPluginRegistry $plugins,
        private ActivityAuthoringService $authoring,
    ) {}

    /** @return array{items: list<array<string, mixed>>} */
    public function listPlugins(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $this->access->assertAccess($identity, $organizationId, 'activity.use');
        return ['items' => $this->plugins->describeAll()];
    }

    /** @return array<string, mixed> */
    public function bootstrapTypingActivity(AuthenticatedIdentity $identity, string $organizationId): array
    {
        return $this->bootstrapPluginActivity($identity, $organizationId, 'platform-typing');
    }

    /**
     * Ensures a published org-visible activity item & v1 exist for a canonical plugin code.
     *
     * @return array<string, mixed>
     */
    public function bootstrapPluginActivity(AuthenticatedIdentity $identity, string $organizationId, string $pluginCode): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        if (!$this->plugins->has($pluginCode)) {
            throw new HttpError(404, 'plugin_not_found');
        }
        $plugin = $this->plugins->get($pluginCode);

        $defaultCfg = $plugin->defaultConfig();
        if (!isset($defaultCfg['revealAnswersPolicy'])) {
            $defaultCfg['revealAnswersPolicy'] = 'immediate';
        }
        $title = $pluginCode === 'platform-typing' ? 'Typing Arena' : $plugin->title();
        $description = $pluginCode === 'platform-typing'
            ? 'Universal Monkeytype-grade touch typing trainer'
            : ('Canonical ' . $plugin->title() . ' activity');
        $tags = json_encode([$plugin->category(), $pluginCode], JSON_THROW_ON_ERROR);
        $timeLimit = isset($defaultCfg['timeLimitSeconds']) && is_int($defaultCfg['timeLimitSeconds'])
            ? $defaultCfg['timeLimitSeconds']
            : null;
        $passing = isset($defaultCfg['minAccuracy']) && is_int($defaultCfg['minAccuracy'])
            ? $defaultCfg['minAccuracy']
            : 65;

        $activityId = $this->db->transaction(function () use (
            $identity,
            $orgId,
            $personId,
            $pluginCode,
            $title,
            $description,
            $tags,
            $defaultCfg,
            $timeLimit,
            $passing,
        ): string {
            $this->db->createCommand(
                'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
                [':key' => 'activity.bootstrap:' . $orgId . ':' . $pluginCode],
            )->execute();

            $existingId = $this->db->createCommand(
                "SELECT id::text
                 FROM activity.items
                 WHERE organization_id = CAST(:org AS uuid)
                   AND plugin_code = :code
                   AND status = 'PUBLISHED'
                   AND deleted_at IS NULL
                   AND visibility IN ('public_catalog', 'organization')
                 ORDER BY created_at ASC, id
                 LIMIT 1",
                [':org' => $orgId, ':code' => $pluginCode],
            )->queryScalar();
            if (is_string($existingId)) {
                return $existingId;
            }

            $createdId = (string) $this->db->createCommand(
                "INSERT INTO activity.items (
                    organization_id, plugin_code, author_person_id, author_account_id,
                    title, description, status, visibility, tags
                 ) VALUES (
                    CAST(:org AS uuid), :code, CAST(:person AS uuid), CAST(:account AS uuid),
                    :title, :descr, 'PUBLISHED', 'public_catalog', CAST(:tags AS jsonb)
                 ) RETURNING id::text",
                [
                    ':org' => $orgId,
                    ':code' => $pluginCode,
                    ':person' => $personId,
                    ':account' => $identity->accountId,
                    ':title' => $title,
                    ':descr' => $description,
                    ':tags' => $tags,
                ],
            )->queryScalar();

            $verId = (string) $this->db->createCommand(
                "INSERT INTO activity.versions (
                    activity_id, version_number, title, instructions, config, content,
                    time_limit_seconds, max_attempts, passing_score_percent, grading_policy, reveal_answers_policy, auto_publish_results, created_by_person_id
                 ) VALUES (
                    CAST(:aid AS uuid), 1, :title, '', CAST(:cfg AS jsonb), '{}'::jsonb,
                    :timeLimit, 0, :passing, 'highest', 'immediate', true, CAST(:person AS uuid)
                 ) RETURNING id::text",
                [
                    ':aid' => $createdId,
                    ':title' => $title,
                    ':cfg' => json_encode($defaultCfg, JSON_THROW_ON_ERROR),
                    ':timeLimit' => $timeLimit,
                    ':passing' => $passing,
                    ':person' => $personId,
                ],
            )->queryScalar();

            $this->db->createCommand(
                'UPDATE activity.items SET active_version_id = CAST(:vid AS uuid) WHERE id = CAST(:aid AS uuid)',
                [':vid' => $verId, ':aid' => $createdId],
            )->execute();

            return $createdId;
        });

        return $this->authoring->getActivity($identity, $orgId, $activityId);
    }
}
