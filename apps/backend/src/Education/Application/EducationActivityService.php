<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Activity\Application\ActivityEngineService;
use App\Activity\Application\ActivityPayload;
use App\Activity\Application\ActivityPluginRegistry;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Time\Application\ClockInterface;
use App\Shared\Application\HttpError;
use DateTimeZone;
use RuntimeException;

/**
 * Activities, canonical attempts, submissions, progress and engine/plugin orchestration.
 */
final readonly class EducationActivityService
{
    public function __construct(
        private EducationStore $store,
        private EducationAccess $access,
        private ClockInterface $clock,
        private Mutation $mutations,
        private PermissionService $permissions,
        private EducationLessonService $lessons,
        private ?ActivityEngineService $activityEngine = null,
        private ?AchievementService $achievements = null,
        private ?ActivityResultView $activityView = null,
        private ?ActivityPluginRegistry $pluginRegistry = null,
    ) {}

    /** @return array<string,mixed> */
    public function catalog(): array
    {
        return ['items' => array_map(
            static fn(array $row): array => EducationPage::jsonFields($row, ['config', 'metrics']),
            $this->store->activityCatalog(),
        )];
    }

    /** @return array<string,mixed> */
    public function studentAchievements(Scope $scope): array
    {
        return ['items' => $this->achievements?->readForStudent(
            $scope->organizationId,
            (string) $scope->studentId,
            fn(string $type, string $resource): bool => $this->access->resourceAllowed($scope->personId, $type, $resource),
        ) ?? []];
    }

    /** @return array<string,mixed> */
    public function studentActivityConfig(Scope $scope, string $code, ?AuthenticatedIdentity $identity = null): array
    {
        $canonicalCode = Input::text($code, 60);
        if (!$this->plugins()->has($canonicalCode)) {
            throw new EducationError(404, 'not_found');
        }
        if (!$this->permissionsAllowed($scope, 'education.activities.use')) {
            throw new EducationError(403, 'access_denied');
        }
        $definition = $this->store->activityDefinition($canonicalCode);
        if ($definition !== null && !in_array($definition['enabled'], [true, 't', 1], true)) {
            throw new EducationError(404, 'not_found');
        }
        $item = $this->runEngineCall(fn(): array => $this->engine()->bootstrapPluginActivity(
            $this->identity($scope, $identity),
            $scope->organizationId,
            $canonicalCode,
        ));
        $assignments = array_values(array_filter(
            $this->store->studentAssignments($scope),
            static fn(array $row): bool => (string) ($row['activityCode'] ?? '') === $canonicalCode,
        ));
        $assignments = array_map(function (array $row) use ($canonicalCode): array {
            $row = EducationPage::activityAssignmentPayload($row);
            if (in_array($canonicalCode, ['platform-typing', 'platform-logic'], true)) {
                $effectiveConfig = ActivityCode::toCanonicalConfig(
                    $this->plugins(),
                    $canonicalCode,
                    Input::json($row['config']),
                    true,
                );
                $row['effectiveConfig'] = $effectiveConfig;
            }
            return $row;
        }, $assignments);

        $plugin = $this->plugins()->get($canonicalCode);
        if ($definition !== null) {
            return [
                ...EducationPage::jsonFields($definition, ['config', 'metrics']),
                'id' => (string) ($item['id'] ?? $definition['id']),
                'assignments' => $assignments,
            ];
        }

        return [
            'id' => (string) ($item['id'] ?? ''),
            'code' => $canonicalCode,
            'name' => (string) ($item['title'] ?? $plugin->title()),
            'kind' => $plugin->category(),
            'contractVersion' => $plugin->version(),
            'enabled' => true,
            'config' => $item['config'] ?? $plugin->defaultConfig(),
            'metrics' => [],
            'requiredPermission' => 'education.activities.use',
            'assignments' => $assignments,
        ];
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function assignActivity(Scope $scope, string $code, array $input, ?AuthenticatedIdentity $identity = null): array
    {
        Input::only($input, ['groupId', 'studentId', 'config']);
        $canonicalCode = Input::text($code, 60);
        if (!$this->plugins()->has($canonicalCode)) {
            throw new EducationError(404, 'not_found');
        }
        $groupId = empty($input['groupId']) ? null : Input::uuid($input['groupId']);
        $studentId = empty($input['studentId']) ? null : Input::uuid($input['studentId']);
        if (($groupId === null) === ($studentId === null)) {
            throw new EducationError(422, 'invalid_input');
        }
        if (isset($input['config']) && (!is_array($input['config']) || array_is_list($input['config']) && $input['config'] !== [])) {
            throw new EducationError(422, 'invalid_input');
        }
        $configValue = array_key_exists('config', $input) ? $input['config'] : [];
        $config = ActivityCode::toCanonicalConfig($this->plugins(), $canonicalCode, is_array($configValue) ? $configValue : []);

        $idObj = $this->identity($scope, $identity);
        $item = $this->runEngineCall(fn(): array => $this->engine()->bootstrapPluginActivity($idObj, $scope->organizationId, $canonicalCode));
        $created = $this->runEngineCall(fn(): array => $this->engine()->assignActivity(
            $idObj,
            $scope->organizationId,
            (string) $item['id'],
            [
                'targetType' => $studentId !== null ? 'student' : 'group',
                'targetId' => $studentId ?? $groupId,
                'configOverride' => $config,
            ],
        ));

        return EducationPage::activityAssignmentPayload([
            'id' => (string) ($created['id'] ?? ''),
            'activityId' => (string) ($created['activityId'] ?? $item['id']),
            'groupId' => $groupId,
            'groupName' => $groupId === null ? null : ($this->store->group($scope, $groupId)['name'] ?? null),
            'studentId' => $studentId,
            'studentPersonId' => $studentId === null ? null : ($this->store->student($scope, $studentId)['personId'] ?? null),
            'config' => $created['configOverride'] ?? $config,
            'opensAt' => $created['opensAt'] ?? null,
            'dueAt' => $created['dueAt'] ?? null,
            'completion' => null,
            'createdAt' => $created['createdAt'] ?? gmdate(DATE_ATOM),
            'activityCode' => $canonicalCode,
            'activityName' => (string) ($item['title'] ?? $this->plugins()->get($canonicalCode)->title()),
        ]);
    }

    /** @return array<string,mixed> */
    public function assignments(Scope $scope, int $offset, ?string $groupId = null): array
    {
        if ($groupId !== null) {
            $this->lessons->group($scope, $groupId);
        }
        $page = EducationPage::page($this->store->assignments($scope, $offset, $groupId), $offset);
        $students = [];
        foreach ($page['items'] as $row) {
            if ($row['studentId'] !== null && $row['studentPersonId'] !== null) {
                $id = (string) $row['studentId'];
                $students[$id] = ['id' => $id, 'personId' => (string) $row['studentPersonId']];
            }
        }
        $names = array_column(EducationPage::namedPeople($this->access, $scope, array_values($students)), 'name', 'id');
        $visible = [];
        foreach ($page['items'] as $row) {
            if ($row['studentId'] !== null || $row['studentPersonId'] !== null) {
                $id = (string) $row['studentId'];
                if (!isset($names[$id])) {
                    continue;
                }
                if ($groupId !== null) {
                    $row['studentName'] = $names[$id];
                }
            }
            $visible[] = EducationPage::activityAssignmentPayload($row);
        }
        $page['items'] = $visible;
        return $page;
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function groupActivityResults(Scope $scope, string $groupId, array $query, int $offset): array
    {
        $this->lessons->group($scope, $groupId);
        $code = Input::text($query['activity'] ?? null, 60);
        $definition = $this->store->activityDefinition($code) ?? throw new EducationError(404, 'not_found');
        $studentId = isset($query['studentId']) ? Input::uuid($query['studentId']) : null;
        [, , $start, $end] = $this->activityRange($scope, $query);
        $items = $this->store->groupActivityResults(
            $scope,
            $groupId,
            $code,
            $offset,
            isset($query['from']) || isset($query['to']) ? $start : null,
            isset($query['from']) || isset($query['to']) ? $end : null,
            $studentId,
        );
        $page = EducationPage::page($items, $offset);
        $page['items'] = array_values(array_filter(array_map(function (array $row) use ($scope): ?array {
            $personId = (string) $row['personId'];
            if (!$this->access->resourceAllowed($personId, 'attempt', (string) $row['id'])) {
                return null;
            }
            if (
                !$this->access->member($personId, $scope->organizationId)
                || !$this->access->resourceAllowed($personId, 'student', (string) $row['studentId'])
            ) {
                return null;
            }
            $name = $this->access->personName($personId);
            if ($name === null) {
                return null;
            }
            return [...$row, 'name' => $name];
        }, array_slice($items, 0, 50)), static fn(?array $row): bool => $row !== null));
        $page['activity'] = $definition['name'];
        return $page;
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    /** Homework calls this only inside its assignment/recipient state and attempt-limit locks. */
    public function startHomeworkAttempt(Scope $scope, string $code, array $input, ?AuthenticatedIdentity $identity = null): array
    {
        $this->assertActivityStudent($scope);
        return $this->mutations->run($scope, 'student_start_attempt', fn(): array => $this->startAttempt($scope, $code, $input, true, $identity));
    }

    /** @return array<string, mixed> */
    public function startAttempt(Scope $scope, string $code, array $input, bool $fromHomework = false, ?AuthenticatedIdentity $identity = null): array
    {
        $canonicalCode = Input::text($code, 60);
        if (!$this->plugins()->has($canonicalCode)) {
            throw new EducationError(404, 'not_found');
        }
        if (!$this->permissionsAllowed($scope, 'education.activities.use')) {
            throw new EducationError(403, 'access_denied');
        }

        $source = $input['source'] ?? 'browser';
        if (!in_array($source, ['browser', 'managed-device', 'native-app'], true)) {
            throw new EducationError(422, 'invalid_input');
        }

        $configInput = array_diff_key($input, array_flip(['source', 'assignmentId']));
        $canonicalFull = ActivityCode::toCanonicalConfig($this->plugins(), $canonicalCode, $configInput, true);
        $clientConfig = ActivityCode::toCanonicalConfig($this->plugins(), $canonicalCode, $configInput, false);
        unset($clientConfig['assessmentId'], $clientConfig['maxAttempts']);

        $assignmentId = isset($input['assignmentId']) ? Input::uuid($input['assignmentId']) : null;
        $idObj = $this->identity($scope, $identity);

        if ($assignmentId !== null) {
            $assigned = array_values(array_filter(
                $this->store->studentAssignments($scope),
                static fn(array $a): bool => $a['id'] === $assignmentId,
            ))[0] ?? null;
            if ($assigned === null || (string) ($assigned['activityCode'] ?? '') !== $canonicalCode) {
                throw new EducationError(404, 'not_found');
            }
            $isHomework = ($assigned['origin'] ?? 'learning') === 'homework';
            if ($isHomework && !$fromHomework) {
                $assignedCfg = Input::json($assigned['config']);
                if (!array_key_exists('minAccuracy', $configInput)) {
                    unset($assignedCfg['minAccuracy']);
                }
                if (!ActivityCode::sameConfig($this->plugins(), $canonicalCode, $assignedCfg, $configInput)) {
                    throw new EducationError(422, 'invalid_input');
                }
                throw new EducationError(409, 'use_homework_route');
            }
            if (!$isHomework && $fromHomework) {
                throw new EducationError(422, 'invalid_input');
            }
            if (!$fromHomework && !ActivityCode::sameConfig($this->plugins(), $canonicalCode, Input::json($assigned['config']), $configInput)) {
                throw new EducationError(422, 'invalid_input');
            }
            $activityId = (string) $assigned['activityId'];
        } else {
            $item = $this->runEngineCall(fn(): array => $this->engine()->bootstrapPluginActivity($idObj, $scope->organizationId, $canonicalCode));
            $activityId = (string) $item['id'];
        }

        /** @var array<string, mixed> $attempt */
        $attempt = $this->runEngineCall(fn(): array => $this->engine()->startAttempt($idObj, $scope->organizationId, $activityId, [
            'assignmentId' => $assignmentId,
            'config' => $clientConfig,
            'resumeActive' => false,
        ]));

        return $this->formatLegacyAttemptView($scope, $attempt, $source);
    }

    /** @return array<string, mixed> */
    public function finishAttempt(Scope $scope, string $attemptId, array $input, ?AuthenticatedIdentity $identity = null): array
    {
        $this->access->assertResource($scope, 'attempt', $attemptId);
        foreach (['score', 'passed', 'accuracy', 'wpm', 'cpm', 'correctChars', 'errors'] as $forbidden) {
            if (array_key_exists($forbidden, $input)) {
                throw new EducationError(422, 'invalid_input');
            }
        }

        $idObj = $this->identity($scope, $identity);
        $current = $this->ownedEngineAttempt($scope, $attemptId, $idObj);
        $pluginCode = (string) ($current['pluginCode'] ?? '');

        if (isset($input['activityCode'])) {
            if (!is_string($input['activityCode']) || $input['activityCode'] !== $pluginCode) {
                throw new EducationError(422, 'invalid_input');
            }
        }

        $submissionPayload = $this->buildCanonicalSubmission($pluginCode, ActivityPayload::assoc($input), $current);
        $stateStr = (string) ($current['state'] ?? 'IN_PROGRESS');
        if ($stateStr !== 'IN_PROGRESS') {
            if (in_array($stateStr, ['PENDING_REVIEW', 'EVALUATED', 'COMPLETED', 'EXPIRED'], true)) {
                $stored = ActivityPayload::assoc($current['answers'] ?? null);
                if ($this->sameNormalizedSubmission($pluginCode, $stored, $submissionPayload)) {
                    return $this->finishView($scope, $attemptId, $stateStr);
                }
            }
            throw new EducationError(409, 'attempt_finished');
        }

        $submitInput = [
            'revision' => (int) ($current['revision'] ?? 1),
            'submission' => $submissionPayload,
            // Keep identical concurrent Education finishes replayable through the same engine transition.
            'idempotencyKey' => $attemptId,
        ];
        if (isset($submissionPayload['telemetry']) && is_array($submissionPayload['telemetry'])) {
            $submitInput['telemetry'] = $submissionPayload['telemetry'];
        }

        $attempt = $this->runEngineCall(fn(): array => $this->engine()->submitAttempt($idObj, $scope->organizationId, $attemptId, $submitInput));
        return $this->finishView($scope, $attemptId, (string) $attempt['state']);
    }

    /** @return array<string, mixed> */
    private function finishView(Scope $scope, string $attemptId, string $state): array
    {
        return [
            'attemptId' => $attemptId,
            'state' => $state,
            'resultsPublished' => false,
            ...($this->activityView?->forAttempt($scope->organizationId, $attemptId, publishedOnly: true) ?? []),
        ];
    }

    /**
     * Validates and normalizes finish payloads into canonical plugin submission payloads.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $currentAttempt
     * @return array<string, mixed>
     */
    private function buildCanonicalSubmission(string $pluginCode, array $input, array $currentAttempt): array
    {
        if ($pluginCode === 'platform-typing') {
            Input::only($input, ['typed', 'typedText', 'elapsedSeconds', 'corrections', 'inputErrors', 'telemetry', 'revision', 'idempotencyKey', 'activityCode']);
            $typed = $input['typedText'] ?? $input['typed'] ?? null;
            if (!is_string($typed)) {
                throw new EducationError(422, 'invalid_input');
            }
            $exercise = ActivityPayload::assoc($currentAttempt['exercise'] ?? null);
            $config = ActivityPayload::assoc($currentAttempt['config'] ?? null);
            $configuredDuration = $exercise['timeLimitSeconds'] ?? $config['timeLimitSeconds'] ?? null;
            if (isset($input['elapsedSeconds']) && $input['elapsedSeconds'] !== $configuredDuration) {
                throw new EducationError(422, 'invalid_input');
            }
            $duration = $input['elapsedSeconds'] ?? 1;
            if ((!is_int($duration) && !is_float($duration)) || (float) $duration < 0) {
                throw new EducationError(422, 'invalid_input');
            }
            $telemetry = ActivityPayload::assoc($input['telemetry'] ?? null);
            $telemetry['backspaceCount'] = (int) ($telemetry['backspaceCount'] ?? $input['corrections'] ?? 0);
            $telemetry['inputErrors'] = (int) ($telemetry['inputErrors'] ?? $input['inputErrors'] ?? 0);

            return [
                'typedText' => $typed,
                'elapsedSeconds' => (float) $duration,
                'telemetry' => $telemetry,
            ];
        }

        if ($pluginCode === 'platform-logic') {
            Input::only($input, ['answers', 'revision', 'idempotencyKey', 'activityCode']);
            $answers = $input['answers'] ?? null;
            if (!is_array($answers)) {
                throw new EducationError(422, 'invalid_input');
            }
            $exercise = ActivityPayload::assoc($currentAttempt['exercise'] ?? null);
            $rounds = $exercise['rounds'] ?? null;
            $validOptions = [];
            if (is_array($rounds)) {
                foreach ($rounds as $round) {
                    $round = ActivityPayload::assoc($round);
                    $roundId = $round['id'] ?? null;
                    if (is_string($roundId)) {
                        $validOptions[$roundId] = ActivityPayload::stringList($round['options'] ?? null);
                    }
                }
            }
            $answersMap = [];
            if (array_is_list($answers)) {
                foreach ($answers as $item) {
                    $item = ActivityPayload::assoc($item);
                    $rid = $item['roundId'] ?? null;
                    $optionId = $item['optionId'] ?? null;
                    if (!is_string($rid) || !is_scalar($optionId)) {
                        throw new EducationError(422, 'invalid_input');
                    }
                    $opt = (string) $optionId;
                    if (isset($answersMap[$rid]) || !isset($validOptions[$rid]) || !in_array($opt, $validOptions[$rid], true)) {
                        throw new EducationError(422, 'invalid_input');
                    }
                    $answersMap[$rid] = $opt;
                }
            } else {
                foreach ($answers as $rid => $opt) {
                    if (!is_string($rid) || !is_scalar($opt)) {
                        throw new EducationError(422, 'invalid_input');
                    }
                    $optStr = (string) $opt;
                    if (!isset($validOptions[$rid]) || !in_array($optStr, $validOptions[$rid], true)) {
                        throw new EducationError(422, 'invalid_input');
                    }
                    $answersMap[$rid] = $optStr;
                }
            }

            return ['answers' => $answersMap];
        }

        return ['answers' => $input['answers'] ?? $input, ...$input];
    }

    /**
     * Checks whether a repeat submit payload matches the already-stored submission for idempotent replay.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $incoming
     */
    private function sameNormalizedSubmission(string $pluginCode, array $stored, array $incoming): bool
    {
        if ($pluginCode === 'platform-typing') {
            return (string) ($stored['typedText'] ?? '') === (string) ($incoming['typedText'] ?? '')
                && abs((float) ($stored['elapsedSeconds'] ?? 0) - (float) ($incoming['elapsedSeconds'] ?? 0)) < 0.001;
        }
        if ($pluginCode === 'platform-logic') {
            return ($stored['answers'] ?? []) === ($incoming['answers'] ?? []);
        }

        return $stored === $incoming;
    }

    /** @return array<string, mixed> */
    public function saveAttemptState(Scope $scope, string $id, array $input, ?AuthenticatedIdentity $identity = null): array
    {
        Input::only($input, ['version', 'state']);
        $version = Input::integer($input['version'] ?? null, 0, 2147483646);
        if (!is_array($input['state'] ?? null)) {
            throw new EducationError(422, 'invalid_input');
        }
        $this->access->assertResource($scope, 'attempt', $id);
        $state = $input['state'];
        $this->runEngineCall(fn(): array => $this->engine()->saveDraft(
            $this->identity($scope, $identity),
            $scope->organizationId,
            $id,
            [
                'revision' => $version + 1,
                'draftState' => $state,
                'answers' => $state,
            ],
        ));

        return $this->attemptView($scope, $id, $identity);
    }

    /** @return array<string, mixed> */
    public function revokeActivityAttempt(Scope $scope, string $id, array $input, ?AuthenticatedIdentity $identity = null): array
    {
        Input::only($input, []);
        $attempt = $this->runEngineCall(fn(): array => $this->engine()->invalidateAttempt(
            $this->identity($scope, $identity),
            $scope->organizationId,
            $id,
            'Revoked by teacher',
        ));
        $studentId = $this->achievements?->studentForAttemptHistory($scope->organizationId, $id) ?? '';

        return [
            'id' => $id,
            'studentId' => $studentId,
            'revokedAt' => $attempt['updatedAt'] ?? gmdate(DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> No private answer key, result evidence or account identity enters the running DTO. */
    public function attemptView(Scope $scope, string $id, ?AuthenticatedIdentity $identity = null): array
    {
        $this->access->assertResource($scope, 'attempt', $id);
        $attempt = $this->ownedEngineAttempt($scope, $id, $this->identity($scope, $identity));
        if (in_array((string) ($attempt['state'] ?? ''), ['CANCELLED', 'INVALIDATED'], true)) {
            throw new EducationError(409, 'attempt_revoked');
        }

        return $this->formatLegacyAttemptView($scope, $attempt);
    }

    /** @return array<string, mixed> */
    private function ownedEngineAttempt(Scope $scope, string $id, AuthenticatedIdentity $identity): array
    {
        $attempt = $this->runEngineCall(function () use ($scope, $id, $identity): array {
            try {
                return $this->engine()->getAttempt($identity, $scope->organizationId, $id);
            } catch (HttpError $error) {
                if ($error->reason === 'attempt_forbidden') {
                    throw new EducationError(404, 'not_found');
                }
                throw $error;
            }
        });
        if (($attempt['participantPersonId'] ?? null) !== $scope->personId) {
            throw new EducationError(404, 'not_found');
        }
        return $attempt;
    }

    /**
     * Adapts canonical ActivityEngineService attempt DTO to the Education attempt response contract.
     *
     * @param array<string, mixed> $attempt
     * @return array<string, mixed>
     */
    private function formatLegacyAttemptView(Scope $scope, array $attempt, string $source = 'browser'): array
    {
        $stateStr = (string) ($attempt['state'] ?? 'IN_PROGRESS');
        $status = match ($stateStr) {
            'EVALUATED', 'COMPLETED', 'EXPIRED' => 'finished',
            'CANCELLED', 'INVALIDATED' => 'revoked',
            default => 'running',
        };
        $cfg = is_array($attempt['config'] ?? null) ? $attempt['config'] : [];
        $answers = is_array($attempt['answers'] ?? null) ? $attempt['answers'] : [];
        $public = [
            'id' => (string) ($attempt['id'] ?? ''),
            'studentId' => (string) $scope->studentId,
            'activityId' => (string) ($attempt['activityId'] ?? ''),
            'activityCode' => (string) ($attempt['pluginCode'] ?? ''),
            'assignmentId' => $attempt['assignmentId'] ?? null,
            'status' => $status,
            'source' => $source,
            'contractVersion' => (int) ($attempt['versionNumber'] ?? 1),
            'startedAt' => $attempt['startedAt'] ?? null,
            'finishedAt' => $attempt['evaluatedAt'] ?? $attempt['submittedAt'] ?? null,
            'config' => $cfg,
            'state' => $answers === [] ? (object) [] : $answers,
            'stateVersion' => max(0, (int) ($attempt['revision'] ?? 1) - 1),
        ];

        $exercise = is_array($attempt['exercise'] ?? null) ? $attempt['exercise'] : [];
        if (isset($exercise['promptText']) && !isset($exercise['text'])) {
            $exercise['text'] = $exercise['promptText'];
        }

        $out = [
            'attempt' => $public,
            'exercise' => $exercise,
        ];
        if ($status === 'finished') {
            $id = (string) ($attempt['id'] ?? '');
            $out['result'] = $id !== '' ? $this->activityView?->forAttempt($scope->organizationId, $id, publishedOnly: true) : null;
        }

        return $out;
    }

    /** @return array{0:string,1:string,2:string,3:string,4:?string} */
    private function activityRange(Scope $scope, array $query): array
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone($scope->timezone));
        $from = Input::date($query['from'] ?? $now->modify('-30 days')->format('Y-m-d'));
        $to = Input::date($query['to'] ?? $now->format('Y-m-d'));
        [$start, $end] = Input::range($from, $to, $scope->timezone);
        $code = isset($query['activity']) ? Input::text($query['activity'], 60) : null;
        if ($code !== null && !$this->plugins()->has($code)) {
            throw new EducationError(404, 'not_found');
        }
        return [$from, $to, $start, $end, $code];
    }

    /** @return array<string,mixed> */
    public function studentActivityProgress(Scope $scope, array $query): array
    {
        [$from, $to, $start, $end, $code] = $this->activityRange($scope, $query);
        /** @var array<string,mixed> $progress */
        $progress = $this->achievements?->progressForStudent($scope->organizationId, (string) $scope->studentId, $start, $end, $code, fn(string $type, string $resource): bool => $this->access->resourceAllowed($scope->personId, $type, $resource)) ?? [];
        return [...$progress, 'from' => $from, 'to' => $to];
    }

    /** @return array<string,mixed> */
    public function groupActivityProgress(Scope $scope, string $id, array $query): array
    {
        $this->lessons->group($scope, $id);
        [$from, $to, $start, $end, $code] = $this->activityRange($scope, $query);
        $items = [];
        $offset = Input::page($query['offset'] ?? null);
        $selected = isset($query['studentId']) ? Input::uuid($query['studentId']) : null;
        $page = EducationPage::page($this->store->groupStudents($scope, $id, $offset, $selected), $offset);
        foreach (EducationPage::namedPeople($this->access, $scope, $page['items']) as $student) {
            $studentId = (string) $student['id'];
            $personId = (string) $student['personId'];
            $items[] = ['studentId' => $studentId, 'name' => $student['name'], ...($this->achievements?->progressForStudent($scope->organizationId, $studentId, $start, $end, $code, fn(string $type, string $resource): bool => $this->access->resourceAllowed($personId, $type, $resource) && $this->access->resourceAllowed($scope->personId, $type, $resource)) ?? [])];
        }
        $page['items'] = $items;
        return [...$page, 'from' => $from, 'to' => $to];
    }

    /** @return array<string,mixed> */
    public function attemptHistory(Scope $scope, int $offset): array
    {
        $items = $this->store->studentAttempts($scope, $offset);
        $page = EducationPage::page($items, $offset);
        $page['items'] = array_slice($items, 0, 50);
        return $page;
    }

    /** @return array<string,mixed> */
    public function typingHistory(Scope $scope, int $offset): array
    {
        $items = $this->store->studentTypingResults($scope, $offset);
        $page = EducationPage::page($items, $offset);
        $page['items'] = array_slice($items, 0, 50);
        $page['best'] = $this->store->bestTyping($scope);
        return $page;
    }

    public function assertActivityStudent(Scope $scope): void
    {
        if ($scope->studentId === null) {
            throw new EducationError(403, 'access_denied');
        }
        $student = $this->store->studentByAccount($scope->accountId, $scope->organizationId, $scope->personId);
        if ($student === null || $student['id'] !== $scope->studentId) {
            throw new EducationError(403, 'access_denied');
        }
    }

    private function engine(): ActivityEngineService
    {
        return $this->activityEngine ?? throw new RuntimeException('ActivityEngineService is required.');
    }

    private function plugins(): ActivityPluginRegistry
    {
        return $this->pluginRegistry ?? throw new RuntimeException('ActivityPluginRegistry is required.');
    }

    private function identity(Scope $scope, ?AuthenticatedIdentity $identity = null): AuthenticatedIdentity
    {
        return $identity ?? new AuthenticatedIdentity(
            $scope->actor(),
            $scope->personId,
            'scope',
            [],
            [],
            $scope->locale,
            $scope->timezone,
        );
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function runEngineCall(callable $call): mixed
    {
        try {
            return $call();
        } catch (HttpError $e) {
            $reason = match ($e->reason) {
                'revision_conflict' => 'state_conflict',
                'attempt_not_editable' => 'attempt_finished',
                'max_attempts_reached' => 'attempt_limit_reached',
                'attempt_not_found', 'activity_not_found', 'assignment_not_found' => 'not_found',
                'attempt_forbidden', 'activity_forbidden' => 'access_denied',
                default => $e->reason,
            };
            throw new EducationError($e->status, $reason);
        }
    }

    private function permissionsAllowed(Scope $scope, string $permission): bool
    {
        return $this->permissions->hasPermission($scope->accountId, $permission);
    }
}
