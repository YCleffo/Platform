<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Rbac\Application\PermissionService;
use App\Shared\Application\HttpError;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WebPushDelivery
{
    public function __construct(
        private ConnectionInterface $db,
        private PermissionService $permissions,
        private ?NotificationsService $notifications = null,
    ) {}

    public static function publicKey(): string
    {
        return self::env('WEB_PUSH_VAPID_PUBLIC_KEY');
    }

    public static function keysConfigured(): bool
    {
        return self::publicKey() !== '' && self::env('WEB_PUSH_VAPID_PRIVATE_KEY') !== '';
    }

    public static function available(): bool
    {
        if (!self::keysConfigured() || self::env('WEB_PUSH_ENABLED') !== '1' || self::env('WEB_PUSH_ALLOWED_HOSTS') === '') {
            return false;
        }

        try {
            VAPID::validate(self::credentials());
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function allowedHost(string $endpoint): ?string
    {
        if (strlen($endpoint) > 2048 || preg_match('/[\x00-\x20\x7F\\\\]/', $endpoint)) {
            return null;
        }
        $url = parse_url($endpoint);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https' || ($url['port'] ?? 443) !== 443
            || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])) {
            return null;
        }
        $host = strtolower($url['host'] ?? '');
        $allowed = array_map(trim(...), explode(',', strtolower(self::env('WEB_PUSH_ALLOWED_HOSTS'))));
        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && filter_var($host, FILTER_VALIDATE_IP) === false && in_array($host, $allowed, true) ? $host : null;
    }

    public function process(int $limit): int
    {
        if (!self::available()) {
            return 0;
        }
        $processed = 0;
        while ($processed < $limit) {
            $job = $this->claim();
            if ($job === null) {
                break;
            }
            $targets = [':notification' => $job['notificationId'], ':subscription' => $job['subscriptionId']];
            $subscription = $this->db->createCommand(
                "SELECT s.endpoint, s.p256dh, s.auth_secret AS auth, s.account_id::text AS account,
                        notifications.quiet_until(settings, now())::text AS \"quietUntil\",
                        COALESCE(preference.sound, true) AS sound, COALESCE(settings.vibrate, false) AS vibrate,
                        n.priority, d.click_token::text AS token, n.parent_student_id::text AS student,
                        s.organization_id::text AS organization, s.person_id::text AS person
                 FROM notifications.push_subscriptions s
                 JOIN notifications.items n ON n.id = CAST(:notification AS uuid)
                   AND n.organization_id = s.organization_id AND n.person_id = s.person_id
                 JOIN notifications.push_deliveries d ON d.notification_id = n.id AND d.subscription_id = s.id
                 JOIN core.accounts a ON a.id = s.account_id AND a.person_id = s.person_id
                    AND a.status = 'active' AND a.disabled_at IS NULL AND a.archived_at IS NULL
                 LEFT JOIN notifications.delivery_settings settings ON settings.account_id = a.id
                    AND settings.organization_id = n.organization_id
                 LEFT JOIN LATERAL (
                    SELECT p.web_push, p.sound FROM notifications.preferences p
                    WHERE p.account_id = s.account_id AND p.category = n.category
                      AND p.organization_id IN (n.organization_id, '00000000-0000-0000-0000-000000000000'::uuid)
                    ORDER BY (p.organization_id = n.organization_id) DESC LIMIT 1
                 ) preference ON true
                 JOIN core.organization_memberships m ON m.organization_id = n.organization_id
                   AND m.person_id = s.person_id AND m.status = 'active' AND m.left_at IS NULL
                 WHERE s.id = CAST(:subscription AS uuid) AND s.revoked_at IS NULL
                   AND n.archived_at IS NULL AND n.read_at IS NULL
                   AND n.created_at >= now() - interval '1 day'
                   AND (n.account_id IS NULL OR n.account_id = s.account_id)
                   AND (n.room_id IS NULL OR EXISTS (SELECT 1 FROM chat.active_members c
                       WHERE c.room_id = n.room_id AND c.organization_id = n.organization_id
                         AND c.person_id = n.person_id AND c.left_at IS NULL))
                   AND (n.message_id IS NULL OR EXISTS (
                       SELECT 1 FROM chat.visible_messages message
                       WHERE message.organization_id = n.organization_id AND message.room_id = n.room_id
                         AND message.id = n.message_id AND message.deleted_at IS NULL
                         AND NOT EXISTS (SELECT 1 FROM chat.message_deletions hidden
                             WHERE hidden.message_id = message.id AND hidden.person_id = n.person_id)
                   ))
                   AND COALESCE(preference.web_push, true)",
                $targets,
            )->queryOne();
            $sendable = is_array($subscription)
                && $this->permissions->hasPermission((string) $subscription['account'], 'notifications.use')
                && $this->canDeliverToAudience($subscription, $job['notificationId']);
            if (!$job['exhausted'] && $sendable && is_string($subscription['quietUntil'])) {
                $this->db->createCommand(
                    'UPDATE notifications.push_deliveries SET available_at = CAST(:quietUntil AS timestamptz),
                        attempts = attempts - 1, lease_token = NULL, lease_until = NULL
                     WHERE notification_id = CAST(:notification AS uuid) AND subscription_id = CAST(:subscription AS uuid)
                       AND lease_token = CAST(:lease AS uuid)',
                    [...$targets, ':quietUntil' => $subscription['quietUntil'], ':lease' => $job['leaseToken']],
                )->execute();
                $processed++;
                continue;
            }
            $outcome = match (true) {
                $job['exhausted'] => 'failed',
                is_array($subscription) && $sendable =>
                    self::send(
                        (string) $subscription['endpoint'],
                        (string) $subscription['p256dh'],
                        (string) $subscription['auth'],
                        (string) $subscription['token'],
                        (string) $subscription['priority'],
                        (bool) $subscription['sound'],
                        (bool) $subscription['vibrate'],
                    ),
                default => 'skipped',
            };
            if ($outcome === 'retry' && $job['attempts'] >= 5) {
                $outcome = 'failed';
            }
            $this->complete($targets, $job['leaseToken'], $job['attempts'], $outcome);
            $processed++;
        }
        return $processed;
    }

    /** @param array<string, mixed> $subscription */
    private function canDeliverToAudience(array $subscription, string $id): bool
    {
        $student = $subscription['student'];
        if (!is_string($student)) {
            return true;
        }
        if ($this->notifications === null) {
            return false;
        }
        $identity = new AuthenticatedIdentity((string) $subscription['account'], (string) $subscription['person'], '', [], [], null, null);
        try {
            $list = $this->notifications->listNotifications(
                $identity,
                (string) $subscription['organization'],
                ['id' => $id, 'limit' => 1],
                $student,
            );
            return $list['items'] !== [];
        } catch (HttpError) {
            return false;
        }
    }

    /** @return array{notificationId: string, subscriptionId: string, leaseToken: string, attempts: int, exhausted: bool}|null */
    private function claim(): ?array
    {
        $row = $this->db->createCommand(
            "WITH candidate AS (
                SELECT notification_id, subscription_id, attempts FROM notifications.push_deliveries
                WHERE closed_at IS NULL AND available_at <= now() AND (lease_until IS NULL OR lease_until <= now())
                ORDER BY available_at, notification_id, subscription_id LIMIT 1 FOR UPDATE SKIP LOCKED
             )
             UPDATE notifications.push_deliveries d SET
                attempts = LEAST(d.attempts + 1, 5), lease_token = uuidv7(), lease_until = now() + interval '60 seconds'
             FROM candidate c WHERE d.notification_id = c.notification_id AND d.subscription_id = c.subscription_id
             RETURNING d.notification_id::text AS \"notificationId\", d.subscription_id::text AS \"subscriptionId\",
                       d.lease_token::text AS \"leaseToken\", d.attempts, (c.attempts >= 5) AS exhausted",
        )->queryOne();
        return is_array($row) ? [
            'notificationId' => (string) $row['notificationId'],
            'subscriptionId' => (string) $row['subscriptionId'],
            'leaseToken' => (string) $row['leaseToken'],
            'attempts' => (int) $row['attempts'],
            'exhausted' => (bool) $row['exhausted'],
        ] : null;
    }

    /** @param array{':notification': string, ':subscription': string} $targets */
    private function complete(array $targets, string $lease, int $attempts, string $outcome): void
    {
        $this->db->transaction(function () use ($targets, $lease, $attempts, $outcome): void {
            $updated = $this->db->createCommand(
                "UPDATE notifications.push_deliveries SET lease_token = NULL, lease_until = NULL,
                    available_at = now() + CAST(:delay AS int) * interval '1 second',
                    closed_at = CASE WHEN CAST(:outcome AS text) IS NULL THEN NULL ELSE now() END, outcome = CAST(:outcome AS text)
                 WHERE notification_id = CAST(:notification AS uuid) AND subscription_id = CAST(:subscription AS uuid)
                   AND lease_token = CAST(:lease AS uuid)",
                [...$targets, ':lease' => $lease, ':delay' => 30 * (2 ** $attempts),
                    ':outcome' => $outcome === 'retry' ? null : $outcome],
            )->execute();
            if ($updated === 1 && $outcome === 'expired') {
                $this->db->createCommand(
                    'UPDATE notifications.push_subscriptions SET revoked_at = now()
                     WHERE endpoint = (SELECT endpoint FROM notifications.push_subscriptions WHERE id = CAST(:subscription AS uuid))
                       AND revoked_at IS NULL',
                    [':subscription' => $targets[':subscription']],
                )->execute();
            }
        });
    }

    private static function send(
        string $endpoint,
        string $key,
        string $auth,
        string $token,
        string $priority,
        bool $sound,
        bool $vibrate,
    ): string {
        $host = self::allowedHost($endpoint);
        if ($host === null) {
            return 'skipped';
        }
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        $address = null;
        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false) {
                    $address = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
                    break;
                }
            }
        }
        if ($address === null) {
            return 'retry';
        }

        try {
            $sender = new WebPush(['VAPID' => self::credentials()], ['TTL' => 3600], 8, [
                'handler' => HandlerStack::create(new CurlHandler()),
                'connect_timeout' => 4,
                'allow_redirects' => false,
                'proxy' => '',
                'curl' => [CURLOPT_RESOLVE => [$host . ':443:' . $address], CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_PROXY => ''],
            ]);
            $subscription = Subscription::create(['endpoint' => $endpoint, 'keys' => ['p256dh' => $key, 'auth' => $auth], 'contentEncoding' => 'aes128gcm']);
            // An OS notification may be shown on a locked device or after sign-out. Keep its payload generic.
            $payload = json_encode(['token' => $token, 'silent' => !$sound, 'vibrate' => $vibrate], JSON_THROW_ON_ERROR);
            $report = $sender->sendOneNotification($subscription, $payload, [
                'topic' => str_replace('-', '', $token),
                'urgency' => match ($priority) {
                    'urgent', 'high' => 'high',
                    'low' => 'low',
                    default => 'normal',
                },
            ]);
            if ($report->isSuccess()) {
                return 'sent';
            }
            if ($report->isSubscriptionExpired()) {
                return 'expired';
            }
            $status = $report->getResponse()?->getStatusCode();
            return $status === null || $status === 429 || $status >= 500 ? 'retry' : 'failed';
        } catch (\Throwable) {
            // Provider exceptions may contain endpoint credentials or subscription keys.
            return 'retry';
        }
    }

    /** @return array{subject: string, publicKey: string, privateKey: string} */
    private static function credentials(): array
    {
        return [
            'subject' => self::env('WEB_PUSH_VAPID_SUBJECT'),
            'publicKey' => self::publicKey(),
            'privateKey' => self::env('WEB_PUSH_VAPID_PRIVATE_KEY'),
        ];
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value)) {
            $value = $_ENV[$name] ?? '';
        }
        return is_string($value) ? trim($value) : '';
    }
}
