<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Activity\Infrastructure\Plugins\QuizActivityPlugin;
use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Settings\Application\SettingsService;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Attempt grading and review responsibilities of the Universal Activity Engine:
 * server evaluation, manual review, regrade, result publication and invalidation.
 */
final readonly class ActivityGradingService
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityAccess $access,
        private ActivityPluginRegistry $plugins,
        private RealtimeService $realtime,
        private NotificationsService $notifications,
        private ActivityAttemptRows $rows,
        private ActivityAttemptService $attempts,
        private ?SettingsService $settings = null,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function submitAttempt(AuthenticatedIdentity $identity, string $organizationId, string $attemptId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $attId = Uuid::assertAny($attemptId, 'attemptId');

        $rawRev = $input['revision'] ?? null;
        if (!is_numeric($rawRev) || (int) $rawRev < 1) {
            throw new HttpError(422, 'revision_required');
        }
        $expectedRev = (int) $rawRev;
        $rawSubmission = $input['submission'] ?? null;
        $rawAnswers = $input['answers'] ?? null;
        $rawTelemetry = $input['telemetry'] ?? null;

        $rawIdempotency = $input['idempotencyKey'] ?? null;
        $submissionFingerprint = is_string($rawIdempotency) && trim($rawIdempotency) !== ''
            ? hash('sha256', json_encode(self::canonicalizeSubmission($input), JSON_THROW_ON_ERROR))
            : null;

        $outcome = $this->db->transaction(function () use ($identity, $orgId, $attId, $personId, $expectedRev, $input, $rawSubmission, $rawAnswers, $rawTelemetry, $submissionFingerprint): string {
            $row = $this->db->createCommand(
                'SELECT a.state, a.revision, a.expires_at, a.typing_paused_at, a.activity_id::text AS "activityId",
                        a.assignment_id::text AS "assignmentId",
                        a.runtime_config::text AS "cfgJson", a.draft_state::text AS "exJson",
                        a.answers::text AS "ansJson", a.telemetry::text AS "telJson",
                        i.plugin_code AS "pluginCode", i.title,
                        v.passing_score_percent AS "passingScorePercent",
                        v.auto_publish_results AS "autoPublishResults"
                 FROM activity.attempts a
                 JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                 JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = a.activity_id
                 WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid) AND a.participant_person_id = CAST(:person AS uuid)
                 FOR UPDATE OF a',
                [':id' => $attId, ':org' => $orgId, ':person' => $personId],
            )->queryOne();

            if (!is_array($row)) {
                throw new HttpError(404, 'attempt_not_found');
            }
            $this->access->availability->lockEnabled($orgId, (string) $row['pluginCode'], $identity->accountId);
            if ((string) $row['state'] !== 'IN_PROGRESS') {
                if ($submissionFingerprint !== null) {
                    $fingerprint = $this->db->createCommand(
                        "SELECT metadata->>'submissionFingerprint' FROM activity.attempt_events
                         WHERE attempt_id = CAST(:id AS uuid) AND reason = 'attempt_submitted'
                         ORDER BY created_at DESC, id DESC LIMIT 1",
                        [':id' => $attId],
                    )->queryScalar();
                    if (is_string($fingerprint) && hash_equals($fingerprint, $submissionFingerprint)) {
                        return 'already_finalized';
                    }
                }
                throw new HttpError(409, 'attempt_already_finalized');
            }
            $this->access->assertAttemptAssignmentAccess($identity, $orgId, $row['assignmentId'] ?? null);
            if ($this->rows->expireLockedAttemptIfOverdue($orgId, $attId, $personId, $row, $identity->accountId)) {
                return 'expired';
            }
            if (($row['typing_paused_at'] ?? null) !== null) {
                throw new HttpError(409, 'typing_paused');
            }
            $currentRev = (int) $row['revision'];
            if ($expectedRev !== $currentRev) {
                throw new HttpError(409, 'revision_conflict');
            }

            $cfg = ActivityPayload::decodeObject((string) ($row['cfgJson'] ?? '{}'));
            $cfg['passingScorePercent'] = (int) ($row['passingScorePercent'] ?? $cfg['passingScorePercent'] ?? 60);
            $exercise = ActivityPayload::decodeObject((string) ($row['exJson'] ?? '{}'));
            $savedAnswers = ActivityPayload::decodeObject((string) ($row['ansJson'] ?? '{}'));
            $submission = is_array($rawSubmission)
                ? ActivityPayload::assoc($rawSubmission)
                : (is_array($rawAnswers) ? ['answers' => $rawAnswers] : array_diff_key($input, ['revision' => true, 'idempotencyKey' => true]));
            if (!isset($submission['answers']) && $savedAnswers !== []) {
                $submission['answers'] = $savedAnswers;
            }
            $telemetry = array_merge(
                ActivityPayload::decodeObject((string) ($row['telJson'] ?? '{}')),
                ActivityPayload::assoc($rawTelemetry),
            );

            $plugin = $this->plugins->get((string) $row['pluginCode']);
            if ($plugin instanceof QuizActivityPlugin) {
                // Only previously committed answers count. An empty or partial board cannot be submitted.
                if ($savedAnswers != ($submission['answers'] ?? null)
                    || count(ActivityPayload::assoc($savedAnswers['choices'] ?? null))
                        !== count(ActivityPayload::assoc($exercise['board'] ?? null))) {
                    throw new HttpError(409, 'quiz_incomplete');
                }
                $submission = ActivityPayload::draftSubmission($plugin->code(), $savedAnswers);
            }
            $exercise = $this->rows->measuredExercise($attId, $plugin->code(), $exercise);
            $eval = $plugin->evaluate($cfg, $exercise, $submission, $telemetry);
            if ($row['pluginCode'] === 'platform-typing') {
                $eval['metrics']['incentiveCurrency'] = TypingIncentive::award(
                    $this->settings?->getModuleSetting('activity', TypingIncentive::SETTING),
                    $eval,
                );
            }

            $nextState = $eval['requiresManualReview'] ? 'PENDING_REVIEW' : 'EVALUATED';
            $autoPublish = !$eval['requiresManualReview'] && ((bool) ($row['autoPublishResults'] ?? true));

            $this->db->createCommand(
                'UPDATE activity.attempts SET
                    state = :state,
                    revision = revision + 1,
                    answers = CAST(:ans AS jsonb),
                    telemetry = CAST(:tel AS jsonb),
                    evaluation = CAST(:ev AS jsonb),
                    raw_score = :raw,
                    max_score = :max,
                    percentage = :pct,
                    passed = :passed,
                    submitted_at = now(),
                    evaluated_at = CASE WHEN :isEvaluated THEN now() ELSE NULL END,
                    results_published_at = CASE WHEN :autoPublish THEN now() ELSE results_published_at END,
                    updated_at = now()
                 WHERE id = CAST(:id AS uuid)',
                [
                    ':state' => $nextState,
                    ':ans' => $submission === [] ? '{}' : json_encode($submission, JSON_THROW_ON_ERROR),
                    ':tel' => $telemetry === [] ? '{}' : json_encode($telemetry, JSON_THROW_ON_ERROR),
                    ':ev' => json_encode($eval, JSON_THROW_ON_ERROR),
                    ':raw' => $eval['rawScore'],
                    ':max' => $eval['maxScore'],
                    ':pct' => $eval['percentage'],
                    ':passed' => $eval['passed'],
                    ':isEvaluated' => !$eval['requiresManualReview'],
                    ':autoPublish' => $autoPublish,
                    ':id' => $attId,
                ],
            )->execute();

            $this->rows->recordTransition($attId, 'IN_PROGRESS', $nextState, $personId, 'attempt_submitted', [
                'rawScore' => $eval['rawScore'],
                'maxScore' => $eval['maxScore'],
                'percentage' => $eval['percentage'],
                'passed' => $eval['passed'],
                'autoPublished' => $autoPublish,
                'submissionFingerprint' => $submissionFingerprint,
            ]);

            $this->realtime->publish(
                organizationId: $orgId,
                channel: 'user:' . $personId,
                eventType: 'activity.attempt.' . strtolower($nextState),
                payload: ['attemptId' => $attId, 'activityId' => (string) $row['activityId'], 'state' => $nextState],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                targetPersonIds: [$personId],
                aggregateType: 'activity_attempt',
                aggregateId: $attId,
            );

            // Standalone typing and CPS practice are private progress.
            $private = $row['assignmentId'] === null && in_array($row['pluginCode'], ['platform-typing', 'platform-cps'], true);
            $recipient = $private ? null : $this->access->submissionRecipient($orgId, $attId);
            if ($recipient !== null && $recipient !== $personId) {
                $this->notifications->notify(
                    organizationId: $orgId,
                    personId: $recipient,
                    request: new NotificationRequest(
                        category: $row['pluginCode'] === 'platform-assessment' ? 'assessment' : 'activity',
                        kind: 'activity_submitted',
                        title: (string) $row['title'],
                        body: $eval['feedback'],
                        payload: $eval['requiresManualReview']
                            ? ['requiresManualReview' => true]
                            : ['score' => $eval['rawScore'], 'maxScore' => $eval['maxScore']],
                        resourceType: 'activity_attempt',
                        resourceId: $attId,
                        resourcePath: '/activities/attempts/' . $attId,
                        eventKey: 'activity:submitted:' . $attId,
                    ),
                );
            }

            $this->rows->projectResult($orgId, $attId);
            return 'submitted';
        });

        if ($outcome === 'expired') {
            throw new HttpError(409, 'attempt_expired');
        }

        if ($outcome === 'submitted') {
            $this->realtime->relayCommittedPending(50);
        }
        return $this->attempts->getAttempt($identity, $orgId, $attId);
    }

    /** @param array<string, mixed> $input */
    public function reviewAttempt(AuthenticatedIdentity $identity, string $organizationId, string $attemptId, array $input): array
    {
        $reviewerId = $this->access->assertAccess($identity, $organizationId, 'activity.review');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $attId = Uuid::assertAny($attemptId, 'attemptId');

        $hasRawScore = array_key_exists('rawScore', $input) && is_numeric($input['rawScore']);
        $rawQuestionReviews = is_array($input['questionReviews'] ?? null) ? $input['questionReviews'] : [];
        if (!$hasRawScore && $rawQuestionReviews === []) {
            throw new HttpError(422, 'raw_score_required');
        }
        $explicitRawScore = $hasRawScore ? (float) $input['rawScore'] : null;
        $notes = trim((string) ($input['reviewNotes'] ?? ''));
        $publish = array_key_exists('publish', $input) ? $input['publish'] : true;
        if (!is_bool($publish)) {
            throw new HttpError(422, 'invalid_publish');
        }
        $expectedRevision = $input['revision'] ?? null;

        /** @var array<string, array{pointsEarned?: float, comment?: string, correct?: bool}> $qReviewMap */
        $qReviewMap = [];
        foreach ($rawQuestionReviews as $key => $qr) {
            if (!is_array($qr)) {
                continue;
            }
            $questionId = $qr['questionId'] ?? null;
            $qid = is_string($questionId) && $questionId !== ''
                ? $questionId
                : (is_string($key) ? $key : '');
            if ($qid === '') {
                continue;
            }
            $entry = [];
            if (array_key_exists('pointsEarned', $qr)) {
                if (!is_numeric($qr['pointsEarned'])) {
                    throw new HttpError(422, 'invalid_score_bounds', meta: ['questionId' => $qid]);
                }
                $entry['pointsEarned'] = (float) $qr['pointsEarned'];
            }
            if (array_key_exists('comment', $qr) && is_string($qr['comment'])) {
                $entry['comment'] = trim($qr['comment']);
            }
            if (array_key_exists('correct', $qr) && is_bool($qr['correct'])) {
                $entry['correct'] = $qr['correct'];
            }
            $qReviewMap[$qid] = $entry;
        }

        $policy = $this->access->policy();

        $attempt = $this->db->transaction(function () use ($identity, $orgId, $attId, $reviewerId, $explicitRawScore, $qReviewMap, $notes, $publish, $policy, $expectedRevision): array {
            $row = $this->db->createCommand(
                'SELECT a.state, a.revision, a.participant_person_id::text AS "participantId", a.assignment_id::text AS "assignmentId",
                        a.raw_score AS "prevScore", a.max_score AS "maxScore", a.percentage AS "prevPct", a.passed AS "prevPassed",
                        a.evaluation::text AS "evJson", a.results_published_at IS NOT NULL AS published,
                        i.title, i.author_person_id::text AS "authorPersonId",
                        i.plugin_code AS "pluginCode",
                        v.passing_score_percent AS "passingScorePercent"
                 FROM activity.attempts a
                 JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                 JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = a.activity_id
                 WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)
                 FOR UPDATE OF a',
                [':id' => $attId, ':org' => $orgId],
            )->queryOne();
            if (!is_array($row)) {
                throw new HttpError(404, 'attempt_not_found');
            }
            $this->access->availability->lockEnabled($orgId, (string) $row['pluginCode']);
            $participantId = (string) $row['participantId'];
            $assignmentId = is_string($row['assignmentId']) && $row['assignmentId'] !== '' ? $row['assignmentId'] : null;
            $authorPersonId = is_string($row['authorPersonId']) && $row['authorPersonId'] !== '' ? $row['authorPersonId'] : null;

            if (!$this->access->participantActive($orgId, $participantId)
                || !$policy->canReviewParticipantAttempt($identity, $orgId, $participantId, $assignmentId, $authorPersonId)) {
                throw new HttpError(403, 'attempt_forbidden');
            }
            self::assertRevision($expectedRevision, (int) $row['revision']);
            if (!$publish && (bool) $row['published']) {
                throw new HttpError(409, 'results_already_published');
            }

            $prevState = (string) $row['state'];
            if (!in_array($prevState, ['SUBMITTED', 'PENDING_REVIEW', 'EVALUATED', 'COMPLETED', 'EXPIRED'], true)) {
                throw new HttpError(409, 'attempt_not_reviewable');
            }

            $eval = ActivityPayload::decodeObject((string) ($row['evJson'] ?? '{}'));
            $max = max(1.0, (float) ($row['maxScore'] ?? $eval['maxScore'] ?? 100));

            $questionOverrides = [];
            $pending = false;
            if ($qReviewMap !== [] && isset($eval['breakdown']) && is_array($eval['breakdown'])) {
                $sumEarned = 0.0;
                $sumMax = 0.0;
                $updatedBreakdown = [];
                foreach ($eval['breakdown'] as $b) {
                    if (!is_array($b)) {
                        continue;
                    }
                    $qid = (string) ($b['questionId'] ?? '');
                    $qMax = max(0.0, (float) ($b['maxPoints'] ?? 1.0));
                    $sumMax += $qMax;
                    if (isset($qReviewMap[$qid])) {
                        $override = $qReviewMap[$qid];
                        $pts = $override['pointsEarned'] ?? (float) ($b['pointsEarned'] ?? 0.0);
                        if ($pts < 0.0 || $pts > $qMax) {
                            throw new HttpError(422, 'invalid_score_bounds', meta: ['questionId' => $qid]);
                        }
                        $pts = round($pts, 2);
                        $b['pointsEarned'] = $pts;
                        $b['pendingReview'] = false;
                        $b['manuallyReviewed'] = true;
                        $b['correct'] = $override['correct'] ?? ($qMax > 0 ? $pts >= ($qMax - 0.001) : true);
                        $b['partial'] = $pts > 0.0 && $qMax > 0 && $pts < ($qMax - 0.001);
                        if (array_key_exists('comment', $override)) {
                            $b['comment'] = $override['comment'] !== '' ? $override['comment'] : null;
                        }
                        $questionOverrides[$qid] = [
                            'pointsEarned' => $pts,
                            'comment' => $b['comment'] ?? null,
                        ];
                    }
                    $sumEarned += (float) ($b['pointsEarned'] ?? 0.0);
                    $pending = $pending || !empty($b['pendingReview']);
                    $updatedBreakdown[] = $b;
                }
                $eval['breakdown'] = $updatedBreakdown;
                if ($sumMax > 0.0) {
                    $max = $sumMax;
                }
                $rawScore = $explicitRawScore ?? $sumEarned;
            } else {
                $rawScore = $explicitRawScore ?? (float) ($row['prevScore'] ?? 0.0);
            }

            if ($rawScore < 0.0 || $rawScore > $max) {
                throw new HttpError(422, 'invalid_score_bounds');
            }

            $score = round($rawScore, 2);
            $pct = round(($score / $max) * 100.0, 2);
            $passingScore = (float) ($row['passingScorePercent'] ?? 60);
            $passed = !$pending && $pct >= $passingScore;
            $nextState = $pending ? 'PENDING_REVIEW' : 'EVALUATED';
            $publish = !$pending && $publish;

            $eval['rawScore'] = $score;
            $eval['maxScore'] = round($max, 2);
            $eval['percentage'] = $pct;
            $eval['passed'] = $passed;
            $eval['requiresManualReview'] = $pending;
            $eval['manualTotal'] = !$pending && $explicitRawScore !== null;
            $eval['feedback'] = $notes !== '' ? $notes : "Reviewed: {$score} / {$max} ({$pct}%).";

            $this->db->createCommand(
                "UPDATE activity.attempts SET
                    state = :state,
                    revision = revision + 1,
                    raw_score = :raw,
                    max_score = :max,
                    percentage = :pct,
                    passed = :passed,
                    evaluation = CAST(:ev AS jsonb),
                    reviewer_person_id = CAST(:rev AS uuid),
                    review_notes = :notes,
                    evaluated_at = CASE WHEN :pending THEN NULL ELSE now() END,
                    results_published_at = CASE WHEN :pending THEN NULL WHEN :publish THEN COALESCE(results_published_at, now()) ELSE results_published_at END,
                    results_published_by_person_id = CASE WHEN :pending THEN NULL WHEN :publish THEN COALESCE(results_published_by_person_id, CAST(:rev AS uuid)) ELSE results_published_by_person_id END,
                    updated_at = now()
                 WHERE id = CAST(:id AS uuid)",
                [
                    ':state' => $nextState,
                    ':pending' => $pending,
                    ':raw' => $score,
                    ':max' => round($max, 2),
                    ':pct' => $pct,
                    ':passed' => $passed,
                    ':ev' => json_encode($eval, JSON_THROW_ON_ERROR),
                    ':rev' => $reviewerId,
                    ':notes' => $notes,
                    ':publish' => $publish,
                    ':id' => $attId,
                ],
            )->execute();

            $this->rows->recordTransition($attId, $prevState, $nextState, $reviewerId, 'manual_review', [
                'previousScore' => isset($row['prevScore']) ? (float) $row['prevScore'] : null,
                'newScore' => $score,
                'previousPercentage' => $row['prevPct'] !== null ? (float) $row['prevPct'] : null,
                'newPercentage' => $pct,
                'previousPassed' => $row['prevPassed'] !== null ? (bool) $row['prevPassed'] : null,
                'newPassed' => $passed,
                'questionOverrides' => $questionOverrides,
                'notes' => $notes,
                'published' => $publish,
            ]);

            $this->realtime->publish(
                organizationId: $orgId,
                channel: 'user:' . $participantId,
                eventType: 'activity.attempt.' . strtolower($nextState),
                payload: ['attemptId' => $attId, 'published' => $publish],
                actorAccountId: $identity->accountId,
                actorPersonId: $reviewerId,
                targetPersonIds: [$participantId],
                aggregateType: 'activity_attempt',
                aggregateId: $attId,
            );
            if ($publish) {
                $this->notifications->notify(
                    organizationId: $orgId,
                    personId: $participantId,
                    request: new NotificationRequest(
                        category: $row['pluginCode'] === 'platform-assessment' ? 'assessment' : 'activity',
                        kind: 'activity_evaluated',
                        title: (string) $row['title'],
                        resourceType: 'activity_attempt',
                        resourceId: $attId,
                        resourcePath: '/activities/attempts/' . $attId,
                        eventKey: 'activity:evaluated:' . $attId . ':' . ((int) $row['revision'] + 1),
                    ),
                );
            }
            $this->rows->projectResult($orgId, $attId);
            return $this->attempts->getAttempt($identity, $orgId, $attId);
        });

        $this->realtime->relayCommittedPending(50);
        return $attempt;
    }

    /**
     * Deterministically re-evaluates an attempt on the server, optionally preserving manual question overrides.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function regradeAttempt(AuthenticatedIdentity $identity, string $organizationId, string $attemptId, array $input = []): array
    {
        $reviewerId = $this->access->assertAccess($identity, $organizationId, 'activity.review');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $attId = Uuid::assertAny($attemptId, 'attemptId');
        $resetManual = ($input['resetManual'] ?? false) === true;
        $expectedRevision = $input['revision'] ?? null;

        $policy = $this->access->policy();
        $this->db->transaction(function () use ($identity, $orgId, $attId, $reviewerId, $resetManual, $policy, $expectedRevision): void {
            $row = $this->db->createCommand(
                'SELECT a.state, a.revision, a.participant_person_id::text AS "participantId", a.assignment_id::text AS "assignmentId",
                        a.runtime_config::text AS "cfgJson", a.draft_state::text AS "exJson",
                        a.answers::text AS "ansJson", a.telemetry::text AS "telJson", a.evaluation::text AS "evJson",
                        a.reviewer_person_id IS NOT NULL AS "reviewed",
                        a.raw_score AS "prevScore", a.max_score AS "prevMax", a.percentage AS "prevPct", a.passed AS "prevPassed",
                        CASE WHEN a.results_published_at IS NOT NULL THEN 1 ELSE 0 END AS "resultsPublished",
                        i.title, i.plugin_code AS "pluginCode", i.author_person_id::text AS "authorPersonId",
                        v.passing_score_percent AS "passingScorePercent"
                 FROM activity.attempts a
                 JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                 JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = a.activity_id
                 WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)
                 FOR UPDATE OF a',
                [':id' => $attId, ':org' => $orgId],
            )->queryOne();

            if (!is_array($row)) {
                throw new HttpError(404, 'attempt_not_found');
            }
            $this->access->availability->lockEnabled($orgId, (string) $row['pluginCode']);
            $participantId = (string) $row['participantId'];
            $assignmentId = is_string($row['assignmentId']) && $row['assignmentId'] !== '' ? $row['assignmentId'] : null;
            $authorPersonId = is_string($row['authorPersonId']) && $row['authorPersonId'] !== '' ? $row['authorPersonId'] : null;

            if (!$this->access->participantActive($orgId, $participantId)
                || !$policy->canReviewParticipantAttempt($identity, $orgId, $participantId, $assignmentId, $authorPersonId)) {
                throw new HttpError(403, 'attempt_forbidden');
            }

            $prevState = (string) $row['state'];
            if (!in_array($prevState, ['SUBMITTED', 'PENDING_REVIEW', 'EVALUATED', 'COMPLETED', 'EXPIRED'], true)) {
                throw new HttpError(409, 'attempt_not_reviewable');
            }

            self::assertRevision($expectedRevision, (int) $row['revision']);
            $cfg = ActivityPayload::decodeObject((string) ($row['cfgJson'] ?? '{}'));
            $cfg['passingScorePercent'] = (int) ($row['passingScorePercent'] ?? $cfg['passingScorePercent'] ?? 60);
            $exercise = ActivityPayload::decodeObject((string) ($row['exJson'] ?? '{}'));
            $submission = ActivityPayload::decodeObject((string) ($row['ansJson'] ?? '{}'));
            $telemetry = ActivityPayload::decodeObject((string) ($row['telJson'] ?? '{}'));
            $prevEval = ActivityPayload::decodeObject((string) ($row['evJson'] ?? '{}'));

            $plugin = $this->plugins->get((string) $row['pluginCode']);
            // Expiry keeps the original draft, even after subsequent manual review.
            if ($prevState === 'EXPIRED' || $plugin instanceof QuizActivityPlugin) {
                $submission = ActivityPayload::draftSubmission($plugin->code(), $submission);
            }
            $exercise = $this->rows->measuredExercise($attId, $plugin->code(), $exercise);
            $historical = false;
            $recorded = [];
            if ($plugin->code() === 'platform-typing') {
                // First grading establishes speed eligibility. A later change in
                // rate limits must not revoke a previously recorded measurement.
                $recorded = ActivityPayload::assoc($prevEval['metrics'] ?? null);
                // The flag is stored by every release that observes the first key. Without
                // it the result is older, even if it was graded after migration 013.
                $historical = !array_key_exists('speedMeasured', $recorded);
                $measured = ($exercise['_speedMeasured'] ?? false) === true && ($recorded['speedMeasured'] ?? null) === true;
                $automatic = ($row['reviewed'] ?? null) === false;
                $original = ['previousScore' => $row['prevScore'], 'previousPercentage' => $row['prevPct'], 'previousPassed' => $row['prevPassed']];
                if (!$automatic) {
                    // A review overwrites the score columns. The first one recorded
                    // the automatic result, unless a later regrade replaced its speed.
                    $original = $historical ? ActivityPayload::decodeObject((string) $this->db->createCommand(
                        "SELECT metadata::text FROM activity.attempt_events
                         WHERE attempt_id = CAST(:id AS uuid) AND reason = 'manual_review'
                         ORDER BY created_at, id LIMIT 1",
                        [':id' => $attId],
                    )->queryScalar()) : [];
                    if (isset($recorded['wpm']) && (float) $recorded['wpm'] !== (float) ($original['previousScore'] ?? -1)) {
                        $original = [];
                    }
                }
                $wpm = $recorded['wpm'] ?? $original['previousScore'] ?? null;
                if (($historical || $measured) && is_numeric($wpm)) {
                    // Education imports can keep WPM and accuracy only in the score columns.
                    $recorded['wpm'] = (float) $wpm;
                    $accuracy = $recorded['accuracy'] ?? $original['previousPercentage'] ?? null;
                    if (is_numeric($accuracy)) {
                        $recorded['accuracy'] = (float) $accuracy;
                    }
                    $exercise['_recordedSpeed'] = $recorded;
                    $passed = $resetManual ? ($original['previousPassed'] ?? null) : $row['prevPassed'];
                    if ($passed !== null) {
                        $exercise['_recordedPassed'] = (bool) $passed;
                    }
                }
            }
            $eval = $plugin->evaluate($cfg, $exercise, $submission, $telemetry);
            if ($row['pluginCode'] === 'platform-typing') {
                $eval['metrics']['incentiveCurrency'] = TypingIncentive::fromResult($prevEval);
            }

            $manualByQid = [];
            if (!$resetManual && isset($prevEval['breakdown']) && is_array($prevEval['breakdown'])) {
                foreach ($prevEval['breakdown'] as $pb) {
                    if (is_array($pb) && !empty($pb['manuallyReviewed']) && isset($pb['questionId'])) {
                        $manualByQid[(string) $pb['questionId']] = $pb;
                    }
                }
                if ($manualByQid !== []) {
                    $rawSum = 0.0;
                    $maxSum = 0.0;
                    $stillPending = false;
                    $merged = [];
                    foreach ($eval['breakdown'] as $nb) {
                        $qid = (string) ($nb['questionId'] ?? '');
                        if (isset($manualByQid[$qid])) {
                            $nb['pointsEarned'] = (float) ($manualByQid[$qid]['pointsEarned'] ?? 0.0);
                            $nb['pendingReview'] = false;
                            $nb['manuallyReviewed'] = true;
                            $nb['correct'] = $manualByQid[$qid]['correct'] ?? null;
                            $nb['comment'] = $manualByQid[$qid]['comment'] ?? null;
                        }
                        if (!empty($nb['pendingReview'])) {
                            $stillPending = true;
                        }
                        $rawSum += (float) ($nb['pointsEarned'] ?? 0.0);
                        $maxSum += (float) ($nb['maxPoints'] ?? 0.0);
                        $merged[] = $nb;
                    }
                    $eval['breakdown'] = $merged;
                    $eval['rawScore'] = round($rawSum, 2);
                    $eval['maxScore'] = round($maxSum, 2);
                    $eval['percentage'] = $maxSum > 0 ? round(($rawSum / $maxSum) * 100.0, 2) : 0.0;
                    $eval['requiresManualReview'] = $stillPending;
                    $eval['passed'] = !$stillPending && $eval['percentage'] >= (float) $cfg['passingScorePercent'];
                }
            }

            // Older evaluations only identified a whole-attempt override by the
            // reviewer and the absence of individual question overrides.
            $manualTotal = $prevEval['manualTotal'] ?? (!empty($row['reviewed']) && $manualByQid === [] && $prevState === 'EVALUATED');
            $eval['manualTotal'] = !$resetManual && $manualTotal && is_numeric($row['prevScore']);
            if ($eval['manualTotal']) {
                if ($historical) {
                    // The grade was given on the stored scale and evidence.
                    $eval['maxScore'] = (float) ($row['prevMax'] ?? $eval['maxScore']);
                    $eval['metrics'] = ['incentiveCurrency' => $eval['metrics']['incentiveCurrency']] + $recorded;
                }
                $eval['rawScore'] = (float) $row['prevScore'];
                $eval['percentage'] = $eval['maxScore'] > 0 ? round($eval['rawScore'] * 100 / $eval['maxScore'], 2) : 0.0;
                $eval['passed'] = $eval['percentage'] >= $cfg['passingScorePercent'];
                $eval['requiresManualReview'] = false;
                $eval['feedback'] = (string) ($prevEval['feedback'] ?? $eval['feedback']);
            }
            $nextState = $eval['requiresManualReview'] ? 'PENDING_REVIEW' : 'EVALUATED';

            $this->db->createCommand(
                'UPDATE activity.attempts SET
                    state = :state,
                    revision = revision + 1,
                    raw_score = :raw,
                    max_score = :max,
                    percentage = :pct,
                    passed = :passed,
                    evaluation = CAST(:ev AS jsonb),
                    evaluated_at = CASE WHEN :isEvaluated THEN now() ELSE NULL END,
                    results_published_at = CASE WHEN :isEvaluated THEN results_published_at ELSE NULL END,
                    results_published_by_person_id = CASE WHEN :isEvaluated THEN results_published_by_person_id ELSE NULL END,
                    updated_at = now()
                 WHERE id = CAST(:id AS uuid)',
                [
                    ':state' => $nextState,
                    ':raw' => $eval['rawScore'],
                    ':max' => $eval['maxScore'],
                    ':pct' => $eval['percentage'],
                    ':passed' => $eval['passed'],
                    ':ev' => json_encode($eval, JSON_THROW_ON_ERROR),
                    ':isEvaluated' => !$eval['requiresManualReview'],
                    ':id' => $attId,
                ],
            )->execute();

            $this->rows->recordTransition($attId, $prevState, $nextState, $reviewerId, 'regrade', [
                'previousScore' => $row['prevScore'] !== null ? (float) $row['prevScore'] : null,
                'newScore' => $eval['rawScore'],
                'previousPercentage' => $row['prevPct'] !== null ? (float) $row['prevPct'] : null,
                'newPercentage' => $eval['percentage'],
                'previousPassed' => $row['prevPassed'] !== null ? (bool) $row['prevPassed'] : null,
                'newPassed' => $eval['passed'],
                'resetManual' => $resetManual,
            ]);
            $wasPassed = in_array($row['prevPassed'], [true, 1, '1', 't'], true);
            $changed = $row['prevScore'] === null
                || abs((float) $row['prevScore'] - $eval['rawScore']) > 0.0001
                || $wasPassed !== $eval['passed'];
            if ($nextState === 'EVALUATED' && (int) $row['resultsPublished'] === 1 && $changed) {
                $this->notifications->notify(
                    organizationId: $orgId,
                    personId: $participantId,
                    request: new NotificationRequest(
                        category: $row['pluginCode'] === 'platform-assessment' ? 'assessment' : 'activity',
                        kind: 'activity_regraded',
                        title: (string) ($row['title'] ?? ''),
                        resourceType: 'activity_attempt',
                        resourceId: $attId,
                        resourcePath: '/activities/attempts/' . $attId,
                        eventKey: 'activity:regraded:' . $attId . ':' . number_format($eval['percentage'], 2, '.', ''),
                        groupKey: 'activity:' . $attId,
                    ),
                );
            }
            $this->rows->projectResult($orgId, $attId);
        });

        return $this->attempts->getAttempt($identity, $orgId, $attId);
    }

    /**
     * Publishes or unpublishes evaluated attempt results to the participant and guardians.
     *
     * @return array<string, mixed>
     */
    public function publishAttemptResults(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $attemptId,
        bool $publish = true,
        ?int $expectedRevision = null,
    ): array {
        $actorId = $this->access->assertAccess($identity, $organizationId, 'activity.review');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $attId = Uuid::assertAny($attemptId, 'attemptId');
        $policy = $this->access->policy();

        $attempt = $this->db->transaction(function () use ($identity, $orgId, $attId, $actorId, $publish, $policy, $expectedRevision): array {
            $row = $this->db->createCommand(
                'SELECT a.state, a.revision, a.participant_person_id::text AS "participantId", a.assignment_id::text AS "assignmentId",
                        a.raw_score AS "rawScore", a.percentage, a.passed,
                        a.results_published_at IS NOT NULL AS published, a.evaluated_at IS NOT NULL AS evaluated,
                        i.author_person_id::text AS "authorPersonId", i.title, i.plugin_code AS "pluginCode"
                 FROM activity.attempts a
                 JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                 WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)
                 FOR UPDATE OF a',
                [':id' => $attId, ':org' => $orgId],
            )->queryOne();

            if (!is_array($row)) {
                throw new HttpError(404, 'attempt_not_found');
            }
            $this->access->availability->lockEnabled($orgId, (string) $row['pluginCode']);
            $participantId = (string) $row['participantId'];
            $assignmentId = is_string($row['assignmentId']) && $row['assignmentId'] !== '' ? $row['assignmentId'] : null;
            $authorPersonId = is_string($row['authorPersonId']) && $row['authorPersonId'] !== '' ? $row['authorPersonId'] : null;

            if (!$this->access->participantActive($orgId, $participantId)
                || !$policy->canReviewParticipantAttempt($identity, $orgId, $participantId, $assignmentId, $authorPersonId)) {
                throw new HttpError(403, 'attempt_forbidden');
            }
            $state = (string) $row['state'];
            if (!in_array($state, ['EVALUATED', 'COMPLETED'], true) && !($state === 'EXPIRED' && (bool) $row['evaluated'])) {
                throw new HttpError(409, 'attempt_not_evaluated');
            }
            self::assertRevision($expectedRevision, (int) $row['revision']);
            if ((bool) $row['published'] === $publish) {
                return $this->attempts->getAttempt($identity, $orgId, $attId);
            }

            $this->db->createCommand(
                'UPDATE activity.attempts SET
                    revision = revision + 1,
                    results_published_at = CASE WHEN :publish THEN now() ELSE NULL END,
                    results_published_by_person_id = CASE WHEN :publish THEN CAST(:actor AS uuid) ELSE NULL END,
                    updated_at = now()
                 WHERE id = CAST(:id AS uuid)',
                [':publish' => $publish, ':actor' => $actorId, ':id' => $attId],
            )->execute();

            $this->rows->recordTransition(
                $attId,
                $state,
                $state,
                $actorId,
                $publish ? 'results_published' : 'results_unpublished',
                ['published' => $publish, 'percentage' => $row['percentage'] !== null ? (float) $row['percentage'] : null],
            );

            $this->realtime->publish(
                organizationId: $orgId,
                channel: 'user:' . $participantId,
                eventType: $publish ? 'activity.attempt.results_published' : 'activity.attempt.results_unpublished',
                payload: ['attemptId' => $attId],
                actorAccountId: $identity->accountId,
                actorPersonId: $actorId,
                targetPersonIds: [$participantId],
                aggregateType: 'activity_attempt',
                aggregateId: $attId,
            );
            $this->rows->projectResult($orgId, $attId);
            return $this->attempts->getAttempt($identity, $orgId, $attId);
        });

        $this->realtime->relayCommittedPending(50);
        return $attempt;
    }

    private static function assertRevision(mixed $expected, int $current): void
    {
        if ($expected === null) {
            return;
        }
        if (!is_int($expected) || $expected < 1) {
            throw new HttpError(422, 'invalid_revision');
        }
        if ($expected !== $current) {
            throw new HttpError(409, 'revision_conflict');
        }
    }

    /**
     * Invalidates (revokes) an attempt from teacher/reviewer context.
     *
     * @return array<string, mixed>
     */
    public function invalidateAttempt(AuthenticatedIdentity $identity, string $organizationId, string $attemptId, string $reason = ''): array
    {
        $actorPersonId = $this->access->assertAccess($identity, $organizationId, 'activity.review');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $attId = Uuid::assertAny($attemptId, 'attemptId');
        $policy = $this->access->policy();

        $this->db->transaction(function () use ($identity, $orgId, $attId, $actorPersonId, $reason, $policy): void {
            $row = $this->db->createCommand(
                'SELECT a.state, a.participant_person_id::text AS "participantId", a.assignment_id::text AS "assignmentId",
                        i.author_person_id::text AS "authorPersonId", i.plugin_code AS "pluginCode"
                 FROM activity.attempts a
                 JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                 WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)
                 FOR UPDATE OF a',
                [':id' => $attId, ':org' => $orgId],
            )->queryOne();
            if (!is_array($row)) {
                throw new HttpError(404, 'attempt_not_found');
            }
            $this->access->availability->lockEnabled($orgId, (string) $row['pluginCode']);
            $participantId = (string) $row['participantId'];
            $assignmentId = is_string($row['assignmentId']) && $row['assignmentId'] !== '' ? $row['assignmentId'] : null;
            $authorPersonId = is_string($row['authorPersonId']) && $row['authorPersonId'] !== '' ? $row['authorPersonId'] : null;

            if (!$this->access->participantActive($orgId, $participantId)
                || !$policy->canReviewParticipantAttempt($identity, $orgId, $participantId, $assignmentId, $authorPersonId)) {
                throw new HttpError(403, 'attempt_forbidden');
            }

            $prevState = (string) $row['state'];
            if (!in_array($prevState, ['CANCELLED', 'INVALIDATED'], true)) {
                $this->db->createCommand(
                    "UPDATE activity.attempts
                     SET state = 'INVALIDATED',
                         revision = revision + 1,
                         results_published_at = NULL,
                         results_published_by_person_id = NULL,
                         review_notes = CASE WHEN :notes <> '' THEN :notes ELSE review_notes END,
                         updated_at = now()
                     WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)",
                    [':notes' => trim($reason), ':id' => $attId, ':org' => $orgId],
                )->execute();

                $this->rows->recordTransition(
                    $attId,
                    $prevState,
                    'INVALIDATED',
                    $actorPersonId,
                    'attempt_invalidated',
                    ['reason' => trim($reason)],
                );
                $this->rows->projectResult($orgId, $attId);
            }
        });

        return $this->attempts->getAttempt($identity, $orgId, $attId);
    }

    private static function canonicalizeSubmission(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        return array_map(self::canonicalizeSubmission(...), $value);
    }
}
