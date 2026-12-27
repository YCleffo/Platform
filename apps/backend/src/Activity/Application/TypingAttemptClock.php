<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/** All writes run under the attempt lock, after membership, assignment, deadline and revision checks. */
final readonly class TypingAttemptClock
{
    public function __construct(private ConnectionInterface $db) {}

    /**
     * @param array<string,mixed> $row
     * @param array<array-key,mixed> $answers
     */
    public function update(string $attemptId, array $row, array $answers, ?string $action): void
    {
        $paused = $row['typing_paused_at'] !== null;
        $started = $row['typing_started_at'] !== null;
        if ($paused && $action !== 'resume') {
            throw new HttpError(409, 'typing_paused');
        }
        if ($action !== null && !$started) {
            throw new HttpError(409, 'typing_not_started');
        }
        if ($action === 'resume' && !$paused) {
            throw new HttpError(409, 'typing_not_paused');
        }
        if ($action === 'pause') {
            $this->db->createCommand(
                'UPDATE activity.attempts SET typing_paused_at=statement_timestamp(), expires_at=NULL WHERE id=CAST(:id AS uuid)',
                [':id' => $attemptId],
            )->execute();
            return;
        }

        $text = $answers['typedText'] ?? $answers['text'] ?? '';
        if (!$paused && ($started || !is_string($text) || $text === '')) {
            return;
        }
        $exercise = ActivityPayload::decodeObject((string) $row['exJson']);
        $limit = ($exercise['submode'] ?? 'time') === 'time' ? (int) ($exercise['timeLimitSeconds'] ?? 60) : 0;
        $this->db->createCommand(
            <<<'SQL'
            WITH timing AS (
                SELECT id, coalesce(typing_started_at, statement_timestamp()) AS first_key,
                    typing_pause_duration + coalesce(statement_timestamp() - typing_paused_at, interval '0 seconds') AS paused
                FROM activity.attempts WHERE id=CAST(:id AS uuid)
            )
            UPDATE activity.attempts a
            SET typing_started_at=t.first_key, typing_paused_at=NULL, typing_pause_duration=t.paused,
                typing_first_key_observed=CASE WHEN a.typing_started_at IS NULL THEN CAST(:single AS boolean)
                    ELSE a.typing_first_key_observed END,
                expires_at=CASE WHEN CAST(:duration AS integer)>0
                    THEN t.first_key + t.paused + make_interval(secs => CAST(:duration AS integer)) END
            FROM timing t WHERE a.id=t.id
            SQL,
            [':id' => $attemptId, ':duration' => $limit, ':single' => is_string($text) && preg_match('/\A\X\z/u', $text) === 1],
        )->execute();
    }

    /** @return array{typingClock:array{state:string,elapsedMs:int},expiresAt:?string} */
    public function snapshot(string $attemptId): array
    {
        $row = $this->db->createCommand(
            <<<'SQL'
            SELECT expires_at::text,
                CASE WHEN state <> 'IN_PROGRESS' THEN 'stopped'
                     WHEN typing_started_at IS NULL THEN 'waiting'
                     WHEN typing_paused_at IS NOT NULL THEN 'paused' ELSE 'running' END AS phase,
                greatest(0, floor(extract(epoch FROM (
                    least(expires_at, typing_paused_at, submitted_at,
                        CASE WHEN state='IN_PROGRESS' THEN statement_timestamp() ELSE updated_at END)
                    - typing_started_at - typing_pause_duration)) * 1000)) AS elapsed
            FROM activity.attempts WHERE id = CAST(:id AS uuid)
            SQL,
            [':id' => $attemptId],
        )->queryOne();
        if (!is_array($row)) {
            throw new HttpError(404, 'attempt_not_found');
        }
        return [
            'typingClock' => ['state' => (string) $row['phase'], 'elapsedMs' => (int) $row['elapsed']],
            'expiresAt' => is_string($row['expires_at']) ? $row['expires_at'] : null,
        ];
    }
}
