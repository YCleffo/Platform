<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Core\Audit\Application\AuditWriter;
use App\Core\Audit\Application\WriteAuditEventCommand;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Activity\Infrastructure\Plugins\QuizActivityPlugin;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Closure;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Plugin catalog and canonical activity bootstrap responsibilities of the Universal Activity Engine.
 */
final readonly class ActivityPluginCatalogService
{
    /** @param Closure(string):void $cancelMafia */
    public function __construct(
        private ConnectionInterface $db,
        private ActivityAccess $access,
        private ActivityPluginRegistry $plugins,
        private ActivityAuthoringService $authoring,
        private RealtimeService $realtime,
        private AuditWriter $audit,
        private Closure $cancelMafia,
    ) {}

    /** @return array{items: list<array<string, mixed>>} */
    public function listPlugins(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $allowed = $this->access->availability->enabledCodes($organizationId);
        return ['items' => array_values(array_filter(
            $this->plugins->describeAll(),
            static fn(array $plugin): bool => in_array($plugin['code'], $allowed, true),
        ))];
    }

    /** @return array{items:list<array{code:string,enabled:bool,available:bool}>,canManage:bool} */
    public function listModules(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $this->access->assertAccess($identity, $organizationId, 'activity.use');
        return [
            'items' => $this->access->availability->modules($organizationId),
            'canManage' => $this->access->canManageModules($identity->accountId),
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{items:list<array{code:string,enabled:bool,available:bool}>,canManage:bool}
     */
    public function setModule(AuthenticatedIdentity $identity, string $organizationId, string $code, array $input): array
    {
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $personId = $this->access->assertAccess($identity, $orgId, 'activity.use');
        if (!$this->access->canManageModules($identity->accountId)) {
            throw new HttpError(403, 'access_denied');
        }
        if (array_keys($input) !== ['enabled'] || !is_bool($input['enabled'])) {
            throw new HttpError(422, 'invalid_input');
        }
        $enabled = $input['enabled'];
        $changed = $this->db->transaction(function () use ($identity, $personId, $orgId, $code, $enabled): bool {
            if (!$this->access->availability->setEnabled($orgId, $code, $enabled, $identity->accountId)) {
                return false;
            }
            if ($code === 'platform-mafia' && !$enabled) {
                ($this->cancelMafia)($orgId);
            }
            $this->audit->write(new WriteAuditEventCommand(
                actorType: 'account',
                actorAccountId: $identity->accountId,
                action: 'activity.module_changed',
                resourceType: 'activity.module',
                resourceId: $orgId,
                metadata: ['organizationId' => $orgId, 'code' => $code, 'enabled' => $enabled],
            ));
            $this->realtime->publish(
                organizationId: $orgId,
                channel: 'org:' . $orgId,
                eventType: 'activity.modules.changed',
                payload: ['code' => $code, 'enabled' => $enabled],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                aggregateType: 'activity_module',
                aggregateId: $code,
            );
            return true;
        });
        if ($changed) {
            $this->realtime->relayCommittedPending(50);
        }
        return $this->listModules($identity, $orgId);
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
        if ($plugin instanceof QuizActivityPlugin) {
            $this->access->availability->assertEnabled($orgId, $pluginCode);
            // A quiz must have an authored, published board, even in open practice.
            throw new HttpError(422, 'quiz_requires_questions');
        }

        $defaultCfg = $plugin->defaultConfig();
        if (!isset($defaultCfg['revealAnswersPolicy'])) {
            $defaultCfg['revealAnswersPolicy'] = 'immediate';
        }
        $title = $pluginCode === 'platform-typing' ? 'Typing Arena' : $plugin->title();
        $description = match ($pluginCode) {
            'platform-typing' => 'Universal Monkeytype-grade touch typing trainer',
            'platform-cps' => '',
            default => 'Canonical ' . $plugin->title() . ' activity',
        };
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
            $this->access->availability->lockEnabled($orgId, $pluginCode);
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
