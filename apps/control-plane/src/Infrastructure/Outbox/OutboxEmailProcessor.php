<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Outbox;

use ControlPlane\Privacy\ControlEmailPurpose;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

abstract readonly class OutboxEmailProcessor implements EmailEventProcessor
{
    private const MAX_ATTEMPTS = 5;
    private const LEASE_SECONDS = 60;

    protected const string TRANSPORT_FAILURE = 'transport_failure';

    /** @param non-empty-array<string, ControlEmailPurpose> $purposes Event type to approved purpose. */
    public function __construct(
        protected Connection $connection,
        private EmailTransport $transport,
        private string $messageIdDomain,
        private array $purposes,
    ) {
        if (preg_match('/^[a-z0-9.-]+$/i', $messageIdDomain) !== 1) {
            throw new \InvalidArgumentException('Invalid Message-ID domain.');
        }
    }

    /** Process at most one event; false means there was no eligible work. */
    public function processOne(): bool
    {
        $claim = $this->claim();
        if ($claim === null) {
            return false;
        }
        try {
            $message = $this->message($claim);
            if ($message !== null) {
                $this->transport->send(
                    $message['recipient'],
                    $message['subject'],
                    $message['text'],
                    $message['html'],
                    $message['message_id'],
                    ...$message['purpose']->transfer(),
                );
            }
            $this->connection->executeStatement(<<<'SQL'
UPDATE commercial.outbox_events
SET status = 'published', published_at = now(), locked_at = NULL, lock_token = NULL,
    last_error = NULL, payload = '{}'::jsonb
WHERE id = ? AND status = 'processing' AND lock_token = ?
SQL, [$claim['id'], $claim['lock_token']]);
        } catch (InvalidEmailEvent) {
            $this->fail($claim, true, 'invalid_event');
        } catch (\Throwable) {
            // Never persist/log a transport exception: it can contain credentials,
            // recipient data or message content.
            $this->fail($claim, false, static::TRANSPORT_FAILURE);
        }

        return true;
    }

    /** @return array<string, mixed>|null */
    private function claim(): ?array
    {
        return $this->connection->transactional(function (Connection $connection): ?array {
            $params = [array_keys($this->purposes), self::MAX_ATTEMPTS, self::LEASE_SECONDS];
            $types = [ArrayParameterType::STRING];
            $connection->executeStatement(<<<'SQL'
UPDATE commercial.outbox_events
SET status = 'dead', locked_at = NULL, lock_token = NULL, last_error = 'attempts_exhausted'
WHERE event_type IN (?) AND status IN ('failed','processing') AND attempts >= ?
  AND (status = 'failed' OR locked_at < now() - (? * interval '1 second'))
SQL, $params, $types);
            $row = $connection->fetchAssociative(<<<'SQL'
SELECT id, event_id, event_type, schema_version, payload, attempts
FROM commercial.outbox_events
WHERE event_type IN (?) AND attempts < ?
  AND ((status IN ('pending','failed') AND available_at <= now())
       OR (status = 'processing' AND locked_at < now() - (? * interval '1 second')))
ORDER BY available_at, id
FOR UPDATE SKIP LOCKED
LIMIT 1
SQL, $params, $types);
            if ($row === false) {
                return null;
            }
            $lockToken = Uuid::v7()->toRfc4122();
            $connection->executeStatement(<<<'SQL'
UPDATE commercial.outbox_events
SET status = 'processing', attempts = attempts + 1,
    locked_at = now(), lock_token = ?, last_error = NULL
WHERE id = ?
SQL, [$lockToken, $row['id']]);
            $row['lock_token'] = $lockToken;
            $row['attempts'] = (int) $row['attempts'] + 1;

            return $row;
        });
    }

    /** @param array<string, mixed> $claim
     *  @return array{recipient: string, subject: string, text: string, html: string, message_id: string, purpose: ControlEmailPurpose}|null
     */
    private function message(array $claim): ?array
    {
        $event = $claim['event_type'];
        if (!is_string($event) || !isset($this->purposes[$event])
            || (int) $claim['schema_version'] !== 1 || !is_string($claim['payload'])) {
            throw new InvalidEmailEvent();
        }
        $payload = json_decode($claim['payload'], true);
        if (!is_array($payload)) {
            throw new InvalidEmailEvent();
        }
        $message = $this->render($payload, $event);
        return $message === null ? null : [
            'message_id' => (string) $claim['event_id'] . '@' . $this->messageIdDomain,
            'purpose' => $this->purposes[$event],
        ] + $message;
    }

    /**
     * @param array<mixed> $payload
     * @return array{recipient:string,subject:string,text:string,html:string}|null Null consumes an obsolete notice without sending.
     */
    abstract protected function render(array $payload, string $event): ?array;

    final protected static function locale(mixed $locale): string
    {
        return is_string($locale) && str_starts_with($locale, 'ru') ? 'ru' : 'en';
    }

    final protected static function tokenQueryUrl(string $url, string $token): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . 'token=' . rawurlencode($token);
    }

    protected function retryDelay(int $attempt): int
    {
        return min(3600, 30 * (2 ** max(0, $attempt - 1)));
    }

    /** @param array<string, mixed> $claim */
    private function fail(array $claim, bool $permanent, string $code): void
    {
        $dead = $permanent || (int) $claim['attempts'] >= self::MAX_ATTEMPTS;
        $delay = $this->retryDelay((int) $claim['attempts']);
        $this->connection->executeStatement(<<<'SQL'
UPDATE commercial.outbox_events
SET status = ?, available_at = now() + (? * interval '1 second'),
    locked_at = NULL, lock_token = NULL, last_error = ?
WHERE id = ? AND status = 'processing' AND lock_token = ?
SQL, [$dead ? 'dead' : 'failed', $dead ? 0 : $delay, $code, $claim['id'], $claim['lock_token']]);
    }
}
