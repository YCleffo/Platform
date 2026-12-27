<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Api\Shared\Uuid;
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
    public const string ACTIVE_BUILT_IN = "author_person_id IS NULL
        AND status = 'PUBLISHED' AND active_version_id IS NOT NULL
        AND deleted_at IS NULL AND visibility IN ('public_catalog', 'organization')";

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
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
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
     * Opens the built-in entry of a plugin for practice, creating it on first use.
     *
     * @return array<string, mixed>
     */
    public function bootstrapPluginActivity(AuthenticatedIdentity $identity, string $organizationId, string $pluginCode): array
    {
        $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');

        return $this->authoring->getActivity($identity, $orgId, $this->builtInActivity($orgId, $pluginCode)['activityId']);
    }

    /**
     * The one built-in catalogue entry of a plugin in an organization. It has no author: whoever opens it
     * first gets no rights over the entry or over the attempts other people make in it.
     *
     * @return array{activityId: string, versionId: string}
     */
    private function builtInActivity(string $orgId, string $pluginCode): array
    {
        if (!$this->plugins->has($pluginCode)) {
            throw new HttpError(404, 'plugin_not_found');
        }
        $plugin = $this->plugins->get($pluginCode);
        if ($plugin instanceof QuizActivityPlugin) {
            $this->access->availability->assertEnabled($orgId, $pluginCode);
            // A quiz must have an authored, published board, even in open practice.
            throw new HttpError(422, 'quiz_requires_questions');
        }

        return $this->db->transaction(function () use ($orgId, $plugin, $pluginCode): array {
            $this->access->availability->lockEnabled($orgId, $pluginCode);
            $this->db->createCommand(
                'SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))',
                [':key' => 'activity.bootstrap:' . $orgId . ':' . $pluginCode],
            )->execute();

            $existing = $this->db->createCommand(
                "SELECT id::text AS \"activityId\", active_version_id::text AS \"versionId\"
                 FROM activity.items
                 WHERE organization_id = CAST(:org AS uuid)
                   AND plugin_code = :code
                   AND " . self::ACTIVE_BUILT_IN . "
                 ORDER BY created_at ASC, id
                 LIMIT 1",
                [':org' => $orgId, ':code' => $pluginCode],
            )->queryOne();

            return is_array($existing)
                ? ['activityId' => (string) $existing['activityId'], 'versionId' => (string) $existing['versionId']]
                : $this->createBuiltInActivity($orgId, $plugin);
        });
    }

    /** @return array{activityId: string, versionId: string} */
    private function createBuiltInActivity(string $orgId, ActivityPluginInterface $plugin): array
    {
        $config = $plugin->defaultConfig() + ['revealAnswersPolicy' => 'immediate'];
        $timeLimit = $config['timeLimitSeconds'] ?? null;
        $passing = $config['minAccuracy'] ?? null;
        $title = $plugin->code() === 'platform-typing' ? 'Typing Arena' : $plugin->title();

        $activityId = (string) $this->db->createCommand(
            "INSERT INTO activity.items (organization_id, plugin_code, title, description, status, visibility, tags)
             VALUES (CAST(:org AS uuid), :code, :title, :descr, 'PUBLISHED', 'public_catalog', CAST(:tags AS jsonb))
             RETURNING id::text",
            [
                ':org' => $orgId,
                ':code' => $plugin->code(),
                ':title' => $title,
                ':descr' => match ($plugin->code()) {
                    'platform-typing' => 'Universal Monkeytype-grade touch typing trainer',
                    'platform-cps' => '',
                    default => 'Canonical ' . $plugin->title() . ' activity',
                },
                ':tags' => json_encode([$plugin->category(), $plugin->code()], JSON_THROW_ON_ERROR),
            ],
        )->queryScalar();

        $versionId = (string) $this->db->createCommand(
            "INSERT INTO activity.versions (
                activity_id, version_number, title, instructions, config, content,
                time_limit_seconds, max_attempts, passing_score_percent, grading_policy, reveal_answers_policy, auto_publish_results
             ) VALUES (
                CAST(:aid AS uuid), 1, :title, '', CAST(:cfg AS jsonb), '{}'::jsonb,
                :timeLimit, 0, :passing, 'highest', 'immediate', true
             ) RETURNING id::text",
            [
                ':aid' => $activityId,
                ':title' => $title,
                ':cfg' => json_encode($config, JSON_THROW_ON_ERROR),
                ':timeLimit' => is_int($timeLimit) ? $timeLimit : null,
                ':passing' => is_int($passing) ? $passing : 65,
            ],
        )->queryScalar();

        $this->db->createCommand(
            'UPDATE activity.items SET active_version_id = CAST(:vid AS uuid) WHERE id = CAST(:aid AS uuid)',
            [':vid' => $versionId, ':aid' => $activityId],
        )->execute();

        return ['activityId' => $activityId, 'versionId' => $versionId];
    }
}
