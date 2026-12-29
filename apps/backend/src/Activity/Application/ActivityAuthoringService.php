<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Activity\Infrastructure\Plugins\AssessmentActivityPlugin;
use App\Activity\Infrastructure\Plugins\QuizActivityPlugin;
use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Internationalization\Application\LocaleContext;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Workspace\Application\SearchSqlHelper;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Authoring and catalog responsibilities of the Universal Activity Engine:
 * activity CRUD, immutable versions, duplication, listing and assignment.
 */
final readonly class ActivityAuthoringService
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityAccess $access,
        private ActivityPluginRegistry $plugins,
        private ActivityCatalogText $text,
        private RealtimeService $realtime,
        private NotificationsService $notifications,
    ) {}

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listActivities(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $query = [],
        ?LocaleContext $locale = null,
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');

        [$offset, $limit] = ActivityPayload::pagination($query, 100);

        $where = 'i.organization_id = CAST(:org AS uuid) AND i.deleted_at IS NULL';
        $description = ActivityCatalogText::DESCRIPTION;
        $params = [
            ':org' => $orgId,
            ':person' => $personId,
            ':catalogText' => json_encode($this->text->descriptions($locale?->locale->tag ?? $identity->locale), JSON_THROW_ON_ERROR),
        ];
        $allowed = $this->access->availability->enabledCodes($orgId);

        $rawStatus = $query['status'] ?? null;
        if (is_string($rawStatus) && $rawStatus !== '') {
            $where .= ' AND i.status = :status';
            $params[':status'] = $rawStatus;
        } else {
            $where .= " AND i.status <> 'ARCHIVED'";
        }
        $rawPlugin = $query['pluginCode'] ?? null;
        if (is_string($rawPlugin) && $rawPlugin !== '') {
            $where .= ' AND i.plugin_code = :pcode';
            $params[':pcode'] = $rawPlugin;
        }
        $rawSearch = $query['q'] ?? null;
        if (is_string($rawSearch) && trim($rawSearch) !== '') {
            $where .= " AND (i.title ILIKE :q ESCAPE '!' OR {$description} ILIKE :q ESCAPE '!')";
            $params[':q'] = SearchSqlHelper::escapeLike(trim($rawSearch));
        }

        $select = "SELECT
                i.id::text, i.plugin_code AS \"pluginCode\", p.title AS \"pluginTitle\", p.category,
                i.author_person_id::text AS \"authorPersonId\",
                i.title, {$description} AS description, i.status, i.visibility, i.tags::text AS \"tagsJson\",
                i.active_version_id::text AS \"activeVersionId\",
                v.version_number AS \"versionNumber\",
                v.config::text AS \"configJson\",
                v.time_limit_seconds AS \"timeLimitSeconds\",
                v.passing_score_percent AS \"passingScorePercent\",
                v.max_attempts AS \"maxAttempts\",
                i.updated_at::text AS \"updatedAt\",
                (SELECT count(*)::int FROM activity.attempts at WHERE at.activity_id = i.id AND at.participant_person_id = CAST(:person AS uuid)) AS \"myAttemptsCount\",
                (SELECT MAX(at.percentage) FROM activity.attempts at WHERE at.activity_id = i.id AND at.participant_person_id = CAST(:person AS uuid) AND at.state IN ('EVALUATED', 'COMPLETED') AND at.results_published_at IS NOT NULL) AS \"myBestPercentage\",
                CASE WHEN jsonb_typeof(v.content->'questions') = 'array' THEN jsonb_array_length(v.content->'questions') ELSE 0 END AS \"questionsCount\",
                (SELECT count(*)::int FROM activity.attempts at WHERE at.activity_id = i.id AND at.state NOT IN ('CANCELLED', 'INVALIDATED')) AS \"attemptsCount\",
                (SELECT round(avg(at.percentage), 1) FROM activity.attempts at WHERE at.activity_id = i.id AND at.percentage IS NOT NULL AND at.state IN ('EVALUATED', 'COMPLETED')) AS \"avgScore\"
             FROM activity.items i
             JOIN activity.plugins p ON p.code = i.plugin_code
             LEFT JOIN activity.versions v ON v.id = i.active_version_id AND v.activity_id = i.id";

        $policy = $this->access->policy();
        $visible = [];
        $skip = $offset;
        $cursor = '';
        $batchSize = 100;
        do {
            $rows = $this->db->createCommand(
                "{$select} WHERE {$where} {$cursor} ORDER BY i.updated_at DESC, i.id DESC LIMIT {$batchSize}",
                $params,
            )->queryAll();
            /** @var array<string, mixed> $row */
            foreach ($rows as $row) {
                if (!in_array($row['pluginCode'], $allowed, true)) {
                    continue;
                }
                $row['config'] = ActivityPayload::decodeObject((string) ($row['configJson'] ?? '{}'));
                if (!$policy->canAccessActivity($identity, $orgId, $row)) {
                    continue;
                }
                if ($skip > 0) {
                    --$skip;
                    continue;
                }
                if (count($visible) === $limit) {
                    return ['items' => $visible, 'offset' => $offset, 'limit' => $limit, 'nextOffset' => $offset + $limit];
                }
                $decodedTags = json_decode((string) ($row['tagsJson'] ?? '[]'), true);
                $row['tags'] = is_array($decodedTags) ? $decodedTags : [];
                $row['canStartOpenPractice'] = $policy->canStartOpenPractice($identity, $orgId, $row);
                unset($row['tagsJson'], $row['configJson'], $row['config']);
                $visible[] = $row;
            }
            if (count($rows) === $batchSize) {
                $last = $rows[$batchSize - 1];
                $cursor = 'AND (i.updated_at, i.id) < (CAST(:lastUpdated AS timestamptz), CAST(:lastId AS uuid))';
                $params[':lastUpdated'] = $last['updatedAt'];
                $params[':lastId'] = $last['id'];
            }
        } while (count($rows) === $batchSize);

        return ['items' => $visible, 'offset' => $offset, 'limit' => $limit, 'nextOffset' => null];
    }

    /** @return array<string, mixed> */
    public function getActivity(AuthenticatedIdentity $identity, string $organizationId, string $activityId): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $aid = Uuid::assertAny($activityId, 'activityId');

        $row = $this->access->loadActivityRow($orgId, $aid);
        if (!is_array($row)) {
            throw new HttpError(404, 'activity_not_found');
        }

        $row['tags'] = json_decode((string) ($row['tagsJson'] ?? '[]'), true) ?: [];
        $row['config'] = ActivityPayload::decodeObject((string) ($row['configJson'] ?? '{}'));
        if (!$this->access->policy()->canAccessActivity($identity, $orgId, $row)) {
            throw new HttpError(403, 'activity_forbidden');
        }

        $isAuthorOrAdmin = ((string) ($row['authorPersonId'] ?? '') === $personId) || $this->access->isOrgAdmin($identity->accountId);
        $rawContent = ActivityPayload::decodeObject((string) ($row['contentJson'] ?? '{}'));
        // Never leak answer keys or explanations to non-authors!
        if (!$isAuthorOrAdmin && isset($rawContent['questions']) && is_array($rawContent['questions'])) {
            $rawContent['questions'] = array_map(static function (mixed $q): mixed {
                if (!is_array($q)) {
                    return $q;
                }
                unset($q['answerKey'], $q['answer_key'], $q['explanation']);
                return $q;
            }, $rawContent['questions']);
        }
        $row['content'] = $rawContent;
        unset($row['tagsJson'], $row['configJson'], $row['contentJson']);
        return $row;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createActivity(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.create');
        $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');

        $rawPlugin = $input['pluginCode'] ?? 'platform-assessment';
        $pluginCode = is_string($rawPlugin) ? $rawPlugin : 'platform-assessment';
        $plugin = $this->plugins->get($pluginCode);
        $this->access->availability->assertEnabled($orgId, $pluginCode);

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw new HttpError(422, 'title_required');
        }
        $description = trim((string) ($input['description'] ?? ''));
        $instructions = trim((string) ($input['instructions'] ?? ''));
        $visibility = is_string($input['visibility'] ?? null) && in_array($input['visibility'], ['private', 'organization', 'group', 'public_catalog'], true)
            ? $input['visibility'] : 'organization';
        $tags = ActivityPayload::stringList($input['tags'] ?? null);
        $config = array_merge($plugin->defaultConfig(), ActivityPayload::assoc($input['config'] ?? null));
        $revealPolicy = ActivityPayload::normalizeRevealPolicy($config['revealAnswersPolicy'] ?? $input['revealAnswersPolicy'] ?? 'after_grading');
        $config['revealAnswersPolicy'] = $revealPolicy;
        $content = ActivityPayload::assoc($input['content'] ?? null);
        $timeLimit = null;
        if (array_key_exists('timeLimitSeconds', $input) && $input['timeLimitSeconds'] !== null && $input['timeLimitSeconds'] !== '') {
            if (!is_numeric($input['timeLimitSeconds']) || (int) $input['timeLimitSeconds'] < 30 || (int) $input['timeLimitSeconds'] > 14400) {
                throw new HttpError(422, 'invalid_time_limit');
            }
            $timeLimit = (int) $input['timeLimitSeconds'];
        }
        $maxAttempts = 0;
        if (array_key_exists('maxAttempts', $input) && $input['maxAttempts'] !== null && $input['maxAttempts'] !== '') {
            if (!is_numeric($input['maxAttempts']) || (int) $input['maxAttempts'] < 0 || (int) $input['maxAttempts'] > 20) {
                throw new HttpError(422, 'invalid_max_attempts');
            }
            $maxAttempts = (int) $input['maxAttempts'];
        }
        $passingPct = 60;
        if (array_key_exists('passingScorePercent', $input) && $input['passingScorePercent'] !== null && $input['passingScorePercent'] !== '') {
            if (!is_numeric($input['passingScorePercent']) || (int) $input['passingScorePercent'] < 0 || (int) $input['passingScorePercent'] > 100) {
                throw new HttpError(422, 'invalid_passing_score');
            }
            $passingPct = (int) $input['passingScorePercent'];
        }
        $gradingPolicy = is_string($input['gradingPolicy'] ?? null) && in_array($input['gradingPolicy'], ['highest', 'latest', 'average', 'practice_no_grade'], true)
            ? $input['gradingPolicy'] : 'highest';
        $status = ($input['publish'] ?? false) === true ? 'PUBLISHED' : 'DRAFT';
        if ($status === 'PUBLISHED') {
            self::validatePublishedContent($pluginCode, $content);
        }

        $activityId = '';
        $this->db->transaction(function () use (
            &$activityId,
            $identity,
            $orgId,
            $personId,
            $pluginCode,
            $title,
            $description,
            $instructions,
            $visibility,
            $tags,
            $config,
            $revealPolicy,
            $content,
            $timeLimit,
            $maxAttempts,
            $passingPct,
            $gradingPolicy,
            $status,
        ): void {
            $this->access->availability->lockEnabled($orgId, $pluginCode);
            $activityId = (string) $this->db->createCommand(
                'INSERT INTO activity.items (
                    organization_id, plugin_code, author_person_id, author_account_id, title, description, status, visibility, tags
                 ) VALUES (
                    CAST(:org AS uuid), :pcode, CAST(:person AS uuid), CAST(:account AS uuid), :title, :desc, :status, :vis, CAST(:tags AS jsonb)
                 ) RETURNING id::text',
                [
                    ':org' => $orgId,
                    ':pcode' => $pluginCode,
                    ':person' => $personId,
                    ':account' => $identity->accountId,
                    ':title' => mb_substr($title, 0, 200),
                    ':desc' => $description,
                    ':status' => $status,
                    ':vis' => $visibility,
                    ':tags' => json_encode($tags, JSON_THROW_ON_ERROR),
                ],
            )->queryScalar();

            $versionId = (string) $this->db->createCommand(
                'INSERT INTO activity.versions (
                    activity_id, version_number, title, instructions, config, content,
                    time_limit_seconds, max_attempts, passing_score_percent, grading_policy, reveal_answers_policy, created_by_person_id
                 ) VALUES (
                    CAST(:aid AS uuid), 1, :title, :inst, CAST(:cfg AS jsonb), CAST(:cnt AS jsonb),
                    :tl, :ma, :pp, :gp, :rp, CAST(:person AS uuid)
                 ) RETURNING id::text',
                [
                    ':aid' => $activityId,
                    ':title' => mb_substr($title, 0, 200),
                    ':inst' => $instructions,
                    ':cfg' => json_encode($config, JSON_THROW_ON_ERROR),
                    ':cnt' => $content === [] ? '{}' : json_encode($content, JSON_THROW_ON_ERROR),
                    ':tl' => $timeLimit,
                    ':ma' => $maxAttempts,
                    ':pp' => $passingPct,
                    ':gp' => $gradingPolicy,
                    ':rp' => $revealPolicy,
                    ':person' => $personId,
                ],
            )->queryScalar();

            $this->db->createCommand(
                'UPDATE activity.items SET active_version_id = CAST(:vid AS uuid) WHERE id = CAST(:aid AS uuid)',
                [':vid' => $versionId, ':aid' => $activityId],
            )->execute();
        });

        return $this->getActivity($identity, $orgId, $activityId);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateActivity(AuthenticatedIdentity $identity, string $organizationId, string $activityId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.create');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $aid = Uuid::assertAny($activityId, 'activityId');
        return $this->db->transaction(function () use ($identity, $personId, $orgId, $aid, $input): array {
            $this->access->lockLiveActivity($orgId, $aid);
            $this->updateLockedActivity($identity, $personId, $orgId, $aid, $input);
            return $this->getActivity($identity, $orgId, $aid);
        });
    }

    /** @param array<string, mixed> $input */
    private function updateLockedActivity(AuthenticatedIdentity $identity, string $personId, string $orgId, string $aid, array $input): void
    {
        $current = $this->getActivity($identity, $orgId, $aid);
        if (((string) ($current['authorPersonId'] ?? '') !== $personId) && !$this->access->isOrgAdmin($identity->accountId)) {
            throw new HttpError(403, 'activity_forbidden');
        }

        $currentStatus = (string) ($current['status'] ?? 'DRAFT');
        $publishRequested = ($input['publish'] ?? false) === true;
        if (array_key_exists('expectedUpdatedAt', $input) && $input['expectedUpdatedAt'] !== $current['updatedAt']) {
            throw new HttpError(409, 'activity_changed');
        }
        if (($input['status'] ?? null) === 'PUBLISHED' && !$publishRequested) {
            throw new HttpError(422, 'activity_publish_flag_required');
        }

        // Published versions are immutable: only lifecycle transitions (CLOSED/ARCHIVED) or publishing a new version are allowed.
        if ($currentStatus === 'PUBLISHED' && !$publishRequested) {
            $requestedStatus = is_string($input['status'] ?? null) ? $input['status'] : $currentStatus;
            if (in_array($requestedStatus, ['CLOSED', 'ARCHIVED'], true)) {
                $this->db->createCommand(
                    'UPDATE activity.items SET status = :status, updated_at = clock_timestamp()
                     WHERE id = CAST(:aid AS uuid) AND organization_id = CAST(:org AS uuid)',
                    [':status' => $requestedStatus, ':aid' => $aid, ':org' => $orgId],
                )->execute();
                return;
            }
            throw new HttpError(409, 'published_version_immutable');
        }

        $title = trim((string) ($input['title'] ?? $current['title']));
        if ($title === '') {
            throw new HttpError(422, 'title_required');
        }
        $description = trim((string) ($input['description'] ?? $current['description']));
        $instructions = trim((string) ($input['instructions'] ?? $current['instructions']));
        $visibility = is_string($input['visibility'] ?? null) && in_array($input['visibility'], ['private', 'organization', 'group', 'public_catalog'], true)
            ? $input['visibility'] : (string) ($current['visibility'] ?? 'organization');
        $config = is_array($input['config'] ?? null)
            ? array_merge(ActivityPayload::assoc($current['config'] ?? null), ActivityPayload::assoc($input['config']))
            : (is_array($current['config']) ? ActivityPayload::assoc($current['config']) : []);
        $revealPolicy = ActivityPayload::normalizeRevealPolicy($config['revealAnswersPolicy'] ?? $input['revealAnswersPolicy'] ?? $current['revealAnswersPolicy'] ?? 'after_grading');
        $config['revealAnswersPolicy'] = $revealPolicy;
        $requestedContent = $input['content'] ?? null;
        $content = ActivityPayload::assoc(is_array($requestedContent) ? $requestedContent : ($current['content'] ?? null));
        if (array_key_exists('timeLimitSeconds', $input)) {
            if ($input['timeLimitSeconds'] === null || $input['timeLimitSeconds'] === '') {
                $timeLimit = null;
            } elseif (!is_numeric($input['timeLimitSeconds']) || (int) $input['timeLimitSeconds'] < 30 || (int) $input['timeLimitSeconds'] > 14400) {
                throw new HttpError(422, 'invalid_time_limit');
            } else {
                $timeLimit = (int) $input['timeLimitSeconds'];
            }
        } else {
            $timeLimit = $current['timeLimitSeconds'] !== null ? (int) $current['timeLimitSeconds'] : null;
        }
        if (array_key_exists('maxAttempts', $input)) {
            if (!is_numeric($input['maxAttempts']) || (int) $input['maxAttempts'] < 0 || (int) $input['maxAttempts'] > 20) {
                throw new HttpError(422, 'invalid_max_attempts');
            }
            $maxAttempts = (int) $input['maxAttempts'];
        } else {
            $maxAttempts = (int) $current['maxAttempts'];
        }
        if (array_key_exists('passingScorePercent', $input)) {
            if (!is_numeric($input['passingScorePercent']) || (int) $input['passingScorePercent'] < 0 || (int) $input['passingScorePercent'] > 100) {
                throw new HttpError(422, 'invalid_passing_score');
            }
            $passingPct = (int) $input['passingScorePercent'];
        } else {
            $passingPct = (int) $current['passingScorePercent'];
        }
        $gradingPolicy = is_string($input['gradingPolicy'] ?? null) && in_array($input['gradingPolicy'], ['highest', 'latest', 'average', 'practice_no_grade'], true)
            ? $input['gradingPolicy'] : (string) $current['gradingPolicy'];
        $newStatus = $publishRequested
            ? 'PUBLISHED'
            : (is_string($input['status'] ?? null) && in_array($input['status'], ['DRAFT', 'CLOSED', 'ARCHIVED'], true)
                ? $input['status'] : $currentStatus);

        if ($newStatus === 'PUBLISHED') {
            self::validatePublishedContent((string) $current['pluginCode'], $content);
        }

        $activeVersionId = is_string($current['activeVersionId'] ?? null) ? $current['activeVersionId'] : null;

        if ($currentStatus === 'DRAFT' && $activeVersionId !== null) {
            $this->db->createCommand(
                'UPDATE activity.versions
                 SET title = :title, instructions = :inst, config = CAST(:cfg AS jsonb), content = CAST(:cnt AS jsonb),
                     time_limit_seconds = :tl, max_attempts = :ma, passing_score_percent = :pp, grading_policy = :gp, reveal_answers_policy = :rp
                 WHERE id = CAST(:vid AS uuid) AND activity_id = CAST(:aid AS uuid)',
                [
                    ':vid' => $activeVersionId,
                    ':aid' => $aid,
                    ':title' => mb_substr($title, 0, 200),
                    ':inst' => $instructions,
                    ':cfg' => json_encode($config, JSON_THROW_ON_ERROR),
                    ':cnt' => $content === [] ? '{}' : json_encode($content, JSON_THROW_ON_ERROR),
                    ':tl' => $timeLimit,
                    ':ma' => $maxAttempts,
                    ':pp' => $passingPct,
                    ':gp' => $gradingPolicy,
                    ':rp' => $revealPolicy,
                ],
            )->execute();
            $vid = $activeVersionId;
        } else {
            $nextVer = (int) $this->db->createCommand(
                'SELECT COALESCE(MAX(version_number), 0) + 1 FROM activity.versions WHERE activity_id = CAST(:aid AS uuid)',
                [':aid' => $aid],
            )->queryScalar();

            $vid = (string) $this->db->createCommand(
                'INSERT INTO activity.versions (
                    activity_id, version_number, title, instructions, config, content,
                    time_limit_seconds, max_attempts, passing_score_percent, grading_policy, reveal_answers_policy, created_by_person_id
                 ) VALUES (
                    CAST(:aid AS uuid), :ver, :title, :inst, CAST(:cfg AS jsonb), CAST(:cnt AS jsonb),
                    :tl, :ma, :pp, :gp, :rp, CAST(:person AS uuid)
                 ) RETURNING id::text',
                [
                    ':aid' => $aid,
                    ':ver' => $nextVer,
                    ':title' => mb_substr($title, 0, 200),
                    ':inst' => $instructions,
                    ':cfg' => json_encode($config, JSON_THROW_ON_ERROR),
                    ':cnt' => $content === [] ? '{}' : json_encode($content, JSON_THROW_ON_ERROR),
                    ':tl' => $timeLimit,
                    ':ma' => $maxAttempts,
                    ':pp' => $passingPct,
                    ':gp' => $gradingPolicy,
                    ':rp' => $revealPolicy,
                    ':person' => $personId,
                ],
            )->queryScalar();
        }

        $this->db->createCommand(
            'UPDATE activity.items SET title = :title, description = :desc, status = :status, visibility = :vis,
                    tags = CAST(:tags AS jsonb), active_version_id = CAST(:vid AS uuid), updated_at = clock_timestamp()
             WHERE id = CAST(:aid AS uuid) AND organization_id = CAST(:org AS uuid)',
            [':title' => mb_substr($title, 0, 200), ':desc' => $description, ':status' => $newStatus, ':vis' => $visibility,
                ':tags' => json_encode(ActivityPayload::stringList($input['tags'] ?? $current['tags']), JSON_THROW_ON_ERROR), ':vid' => $vid, ':aid' => $aid, ':org' => $orgId],
        )->execute();
    }

    /** @return array<string, mixed> */
    public function duplicateActivity(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $activityId,
        ?LocaleContext $locale = null,
    ): array {
        $src = $this->getActivity($identity, $organizationId, $activityId);
        $tag = $locale?->locale->tag ?? $identity->locale;
        $description = (string) $src['description'];
        if ($src['authorPersonId'] === null) {
            $description = $this->text->descriptions($tag)[(string) $src['pluginCode']][$description] ?? $description;
        }
        return $this->createActivity($identity, $organizationId, [
            'pluginCode' => $src['pluginCode'],
            'title' => $this->text->copyTitle((string) $src['title'], $tag),
            'description' => $description,
            'instructions' => $src['instructions'],
            'visibility' => $src['visibility'] ?? 'organization',
            'config' => $src['config'],
            'content' => $src['content'],
            'timeLimitSeconds' => $src['timeLimitSeconds'],
            'maxAttempts' => $src['maxAttempts'],
            'passingScorePercent' => $src['passingScorePercent'],
            'gradingPolicy' => $src['gradingPolicy'],
            'tags' => $src['tags'],
        ]);
    }

    /** @param array<string,mixed> $content */
    private static function validatePublishedContent(string $pluginCode, array $content): void
    {
        $raw = $content['questions'] ?? null;
        $questions = is_array($raw) ? $raw : [];
        if ($pluginCode === QuizActivityPlugin::CODE) {
            QuizActivityPlugin::validateQuestions($questions);
        } elseif ($pluginCode === 'platform-assessment') {
            AssessmentActivityPlugin::validateQuestions($questions);
        }
    }

    /**
     * Lists immutable version history for an activity.
     *
     * @return list<array<string, mixed>>
     */
    public function listVersions(AuthenticatedIdentity $identity, string $organizationId, string $activityId): array
    {
        $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $aid = Uuid::assertAny($activityId, 'activityId');
        $this->getActivity($identity, $orgId, $aid);

        $rows = $this->db->createCommand(
            'SELECT v.id::text, v.version_number AS "versionNumber", v.title, v.instructions,
                    v.time_limit_seconds AS "timeLimitSeconds", v.passing_score_percent AS "passingScorePercent",
                    v.max_attempts AS "maxAttempts", v.reveal_answers_policy AS "revealAnswersPolicy",
                    v.grading_policy AS "gradingPolicy",
                    COALESCE(jsonb_array_length(v.content->\'questions\'), 0) AS "questionsCount",
                    v.created_at::text AS "createdAt",
                    (SELECT count(*)::int FROM activity.attempts att WHERE att.version_id = v.id) AS "attemptsCount"
             FROM activity.versions v
             WHERE v.activity_id = CAST(:aid AS uuid)
             ORDER BY v.version_number DESC',
            [':aid' => $aid],
        )->queryAll();

        return array_map(static fn(array $r): array => [
            'id' => (string) $r['id'],
            'versionNumber' => (int) $r['versionNumber'],
            'title' => (string) $r['title'],
            'instructions' => (string) ($r['instructions'] ?? ''),
            'timeLimitSeconds' => $r['timeLimitSeconds'] !== null ? (int) $r['timeLimitSeconds'] : null,
            'passingScorePercent' => (int) $r['passingScorePercent'],
            'maxAttempts' => (int) $r['maxAttempts'],
            'revealAnswersPolicy' => (string) $r['revealAnswersPolicy'],
            'gradingPolicy' => (string) $r['gradingPolicy'],
            'questionsCount' => (int) $r['questionsCount'],
            'attemptsCount' => (int) $r['attemptsCount'],
            'createdAt' => (string) $r['createdAt'],
        ], $rows);
    }

    /**
     * Assigns a published Universal Activity to a group, student, person, homework, lesson, chat room or organization.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function assignActivity(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $activityId,
        array $input,
    ): array {
        $result = $this->createAssignments($identity, $organizationId, $activityId, $input);
        $target = array_key_first($result['ids']);
        $id = $result['ids'][$target];
        unset($result['ids']);
        return ['id' => $id, 'targetId' => $target, ...$result];
    }

    /**
     * Homework owns the deadline checks and publication notices for its recipients.
     * @param list<string> $students
     * @param array<string,mixed> $config
     * @return array<string,string> Assignment ID by student ID.
     */
    public function assignHomeworkRecipients(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $activityId,
        array $students,
        ?string $dueAt,
        array $config,
        string $expectedPlugin,
    ): array {
        return $this->createAssignments($identity, $organizationId, $activityId, [
            'targetType' => 'student', 'dueAt' => $dueAt, 'allowLate' => true, 'configOverride' => $config,
        ], $students, $expectedPlugin)['ids'];
    }

    /**
     * @param array<string,mixed> $input
     * @param list<string>|null $students
     * @return array{ids:non-empty-array<string,string>,activityId:string,versionId:string,targetType:string,opensAt:?string,dueAt:?string,allowLate:bool,notifiedCount:int}
     */
    private function createAssignments(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $activityId,
        array $input,
        ?array $students = null,
        ?string $expectedPlugin = null,
    ): array {
        $assignerId = $this->access->assertAccess($identity, $organizationId, 'activity.assign');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $aid = Uuid::assertAny($activityId, 'activityId');
        $rawType = $input['targetType'] ?? 'person';
        $targetType = is_string($rawType) ? $rawType : 'person';
        if (!in_array($targetType, ['group', 'person', 'student', 'lesson', 'homework', 'room', 'organization'], true)) {
            throw new HttpError(422, 'invalid_target_type');
        }
        $rawTarget = $input['targetId'] ?? null;
        $targetId = is_string($rawTarget) && $rawTarget !== ''
            ? Uuid::assertAny($rawTarget, 'targetId')
            : $orgId;

        $targetIds = $students === null ? [$targetId] : array_map(
            static fn(string $id): string => Uuid::assertAny($id, 'targetId'),
            $students,
        );
        if ($targetIds === [] || count(array_unique($targetIds)) !== count($targetIds)) {
            throw new HttpError(422, 'invalid_input');
        }
        $policy = $this->access->policy();

        $rawOpensAt = $input['opensAt'] ?? null;
        $rawDueAt = $input['dueAt'] ?? null;
        $opensAt = is_string($rawOpensAt) && $rawOpensAt !== '' ? $rawOpensAt : null;
        $dueAt = is_string($rawDueAt) && $rawDueAt !== '' ? $rawDueAt : null;
        try {
            $opens = $opensAt === null ? null : new \DateTimeImmutable($opensAt);
            $due = $dueAt === null ? null : new \DateTimeImmutable($dueAt);
        } catch (\DateMalformedStringException) {
            throw new HttpError(422, 'invalid_time');
        }
        if ($opens !== null && $due !== null && $opens >= $due) {
            throw new HttpError(422, 'invalid_range');
        }
        $allowLate = ($input['allowLate'] ?? false) === true;

        [$ids, $activity, $versionId] = $this->db->transaction(function () use (
            $policy,
            $identity,
            $orgId,
            $targetType,
            $targetIds,
            $aid,
            $assignerId,
            $expectedPlugin,
            $opensAt,
            $dueAt,
            $allowLate,
            $input,
        ): array {
            $this->access->lockLiveActivity($orgId, $aid, exclusive: false);
            $activity = $this->getActivity($identity, $orgId, $aid);
            if ($expectedPlugin !== null && $expectedPlugin !== $activity['pluginCode']) {
                throw new HttpError(422, 'activity_unavailable');
            }
            if ($activity['status'] !== 'PUBLISHED') {
                throw new HttpError(409, 'activity_not_published');
            }
            $versionId = $activity['activeVersionId'];
            if (!is_string($versionId) || $versionId === '') {
                throw new HttpError(409, 'activity_has_no_version');
            }
            if (!$policy->canCreateAssignments($identity, $orgId, $targetType, $targetIds)) {
                throw new HttpError(403, 'assignment_target_forbidden');
            }
            $plugin = $this->plugins->get((string) $activity['pluginCode']);
            $overrideCfg = ActivityPayload::filterAssignmentOverrideConfig($plugin, ActivityPayload::assoc($input['configOverride'] ?? null));
            /** @var list<array{id:string,target_id:string}> $rows */
            $rows = $this->db->createCommand(
                "INSERT INTO activity.assignments (
                organization_id, activity_id, version_id, assigned_by_person_id,
                target_type, target_id, opens_at, due_at, allow_late, config_override, status
             ) SELECT CAST(:org AS uuid), CAST(:aid AS uuid), CAST(:vid AS uuid), CAST(:by AS uuid),
                :ttype, t.id::uuid, CAST(:opens AS timestamptz), CAST(:due AS timestamptz), :late, CAST(:cfg AS jsonb), 'ACTIVE'
             FROM jsonb_array_elements_text(CAST(:targets AS jsonb)) AS t(id)
             RETURNING id::text, target_id::text",
                [
                    ':org' => $orgId,
                    ':aid' => $aid,
                    ':vid' => $versionId,
                    ':by' => $assignerId,
                    ':ttype' => $targetType,
                    ':targets' => json_encode($targetIds, JSON_THROW_ON_ERROR),
                    ':opens' => $opensAt,
                    ':due' => $dueAt,
                    ':late' => $allowLate,
                    ':cfg' => ActivityPayload::encodeObject($overrideCfg),
                ],
            )->queryAll();
            $ids = array_column($rows, 'id', 'target_id');
            if ($ids === [] || count($ids) !== count($targetIds)) {
                throw new HttpError(409, 'assignment_unavailable');
            }
            return [$ids, $activity, $versionId];
        });

        $assignmentId = $ids[array_key_first($ids)];
        $rawActTitle = $activity['title'] ?? null;
        $title = is_string($rawActTitle) ? $rawActTitle : 'Activity';
        $recipientPersonIds = $students === null ? $policy->resolveAssignmentRecipients($orgId, $targetType, $targetId, $assignerId) : [];

        foreach (array_chunk(array_diff($recipientPersonIds, [$assignerId]), 250) as $recipients) {
            $this->notifications->notifyBatch(
                organizationId: $orgId,
                personIds: $recipients,
                request: new NotificationRequest(
                    category: ($activity['pluginCode'] ?? '') === 'platform-assessment' ? 'assessment' : 'activity',
                    kind: 'activity_assigned',
                    title: $title,
                    body: 'New activity assigned to you.',
                    resourceType: 'activity_assignment',
                    resourceId: $assignmentId,
                    resourcePath: '/activities/' . $aid . '/run?assignmentId=' . $assignmentId,
                    eventKey: 'activity:assigned:' . $assignmentId,
                    groupKey: 'activity:' . $aid,
                ),
            );
            $events = [];
            foreach ($recipients as $pid) {
                $events[] = [
                    'organizationId' => $orgId,
                    'channel' => 'user:' . $pid,
                    'eventType' => 'activity.assigned',
                    'payload' => ['assignmentId' => $assignmentId, 'activityId' => $aid, 'title' => $title, 'dueAt' => $dueAt],
                    'actorAccountId' => $identity->accountId,
                    'actorPersonId' => $assignerId,
                    'targetPersonIds' => [$pid],
                    'aggregateType' => 'activity_assignment',
                    'aggregateId' => $assignmentId,
                ];
            }
            $this->realtime->publishBatch($events);
        }
        if ($recipientPersonIds !== []) {
            $this->realtime->relayCommittedPending(50);
        }

        return [
            'ids' => $ids,
            'activityId' => $aid,
            'versionId' => $versionId,
            'targetType' => $targetType,
            'opensAt' => $opensAt,
            'dueAt' => $dueAt,
            'allowLate' => $allowLate,
            'notifiedCount' => count($recipientPersonIds),
        ];
    }

    /**
     * The right over the homework covers the assignments of all its recipients,
     * including those who have since left the group or the organization.
     *
     * @param array<string,string> $studentsByAssignment
     */
    public function rescheduleHomeworkAssignments(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $homeworkId,
        array $studentsByAssignment,
        ?string $dueAt,
    ): void {
        $this->access->assertAccess($identity, $organizationId, 'activity.assign');
        if (!$this->access->policy()->canAssignTarget($identity, $organizationId, 'homework', $homeworkId)) {
            throw new HttpError(403, 'assignment_target_forbidden');
        }
        $this->db->createCommand(
            "UPDATE activity.assignments a SET due_at = CAST(:due AS timestamptz)
             FROM jsonb_each_text(CAST(:targets AS jsonb)) t
             WHERE a.organization_id = CAST(:org AS uuid) AND a.target_type = 'student'
               AND a.id = t.key::uuid AND a.target_id = t.value::uuid
               AND a.status = 'ACTIVE' AND a.revoked_at IS NULL",
            [':org' => $organizationId, ':targets' => json_encode((object) $studentsByAssignment, JSON_THROW_ON_ERROR), ':due' => $dueAt],
        )->execute();
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listAssignments(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        [$offset, $limit] = ActivityPayload::pagination($query, 100);
        $rawTarget = $query['targetId'] ?? null;
        $targetFilter = is_string($rawTarget) && $rawTarget !== '' ? Uuid::assertAny($rawTarget, 'targetId') : null;
        $rawActivity = $query['activityId'] ?? null;
        $activityFilter = is_string($rawActivity) && $rawActivity !== '' ? Uuid::assertAny($rawActivity, 'activityId') : null;

        $where = 'a.organization_id = CAST(:org AS uuid) AND a.revoked_at IS NULL AND i.deleted_at IS NULL';
        $params = [':org' => $orgId, ':person' => $personId];
        $runnableOnly = ($query['runnableOnly'] ?? null) === '1';
        if ($runnableOnly) {
            $where .= " AND a.status = 'ACTIVE' AND i.status = 'PUBLISHED'
                AND (a.opens_at IS NULL OR a.opens_at <= now())
                AND (a.due_at IS NULL OR a.allow_late OR a.due_at >= now())";
        }
        if ($targetFilter !== null) {
            $where .= ' AND a.target_id = CAST(:tid AS uuid)';
            $params[':tid'] = $targetFilter;
        }
        if ($activityFilter !== null) {
            $where .= ' AND a.activity_id = CAST(:aid AS uuid)';
            $params[':aid'] = $activityFilter;
        }

        /** @var iterable<array<string,mixed>> $rows */
        $rows = $this->db->createCommand(
            "SELECT
                a.id::text, a.activity_id::text AS \"activityId\", a.version_id::text AS \"versionId\",
                a.assigned_by_person_id::text AS \"assignedByPersonId\",
                a.target_type AS \"targetType\", a.target_id::text AS \"targetId\",
                a.opens_at::text AS \"opensAt\", a.due_at::text AS \"dueAt\",
                a.allow_late AS \"allowLate\", a.status, a.created_at::text AS \"createdAt\",
                i.title, i.plugin_code AS \"pluginCode\",
                v.version_number AS \"versionNumber\",
                v.time_limit_seconds AS \"timeLimitSeconds\",
                v.max_attempts AS \"maxAttempts\",
                v.passing_score_percent AS \"passingScorePercent\",
                (SELECT count(*)::int FROM activity.attempts att WHERE att.assignment_id = a.id AND att.organization_id = a.organization_id AND att.participant_person_id = CAST(:person AS uuid) AND att.state NOT IN ('CANCELLED', 'INVALIDATED')) AS \"myAttemptsCount\",
                (SELECT att.id::text FROM activity.attempts att WHERE att.assignment_id = a.id AND att.organization_id = a.organization_id AND att.participant_person_id = CAST(:person AS uuid) AND att.state = 'IN_PROGRESS' AND (att.expires_at IS NULL OR att.expires_at >= now()) ORDER BY att.created_at DESC LIMIT 1) AS \"activeAttemptId\",
                (SELECT MAX(att.percentage) FROM activity.attempts att WHERE att.assignment_id = a.id AND att.organization_id = a.organization_id AND att.participant_person_id = CAST(:person AS uuid) AND att.state IN ('EVALUATED', 'COMPLETED') AND att.results_published_at IS NOT NULL) AS \"myBestPercentage\"
             FROM activity.assignments a
             JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
             JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = a.activity_id
             WHERE {$where}
             ORDER BY a.created_at DESC, a.id DESC",
            $params,
        )->query();

        $visible = [];
        $skip = $offset;
        $nextOffset = null;
        $allowed = $this->access->availability->enabledCodes($orgId);
        foreach ($this->access->viewableAssignments($identity, $orgId, $rows, includeViewers: !$runnableOnly) as $row) {
            if (!in_array($row['pluginCode'], $allowed, true)) {
                continue;
            }
            if ($skip > 0) {
                --$skip;
                continue;
            }
            if (count($visible) === $limit) {
                $nextOffset = $offset + $limit;
                break;
            }
            $visible[] = $row;
        }

        $canRevoke = $this->access->revocableAssignments($identity, $orgId, $visible);
        foreach ($visible as $slot => $row) {
            $visible[$slot]['canRevoke'] = $row['status'] === 'ACTIVE' && isset($canRevoke[$slot]);
        }

        return ['items' => $visible, 'offset' => $offset, 'limit' => $limit, 'nextOffset' => $nextOffset];
    }
}
