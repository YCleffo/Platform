<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Notification delivery settings, per-category channel preferences, and Web Push subscription registry.
 */
final readonly class NotificationPreferencesService
{
    public function __construct(
        private ConnectionInterface $db,
        private NotificationAccess $access,
        private RealtimeService $realtime,
    ) {}

    /** @return array<string, mixed> */
    public function deliverySettings(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $this->access->assertAccess($identity, $organizationId);
        $row = $this->db->createCommand(
            "SELECT to_char(quiet_start, 'HH24:MI') AS \"quietStart\", to_char(quiet_end, 'HH24:MI') AS \"quietEnd\",
                    timezone, display_toasts AS \"displayToasts\", vibrate,
                    COALESCE(notifications.quiet_until(delivery_settings, now()) > now(), false) AS quiet
             FROM notifications.delivery_settings
             WHERE account_id = CAST(:account AS uuid) AND organization_id = CAST(:org AS uuid)",
            [':account' => $identity->accountId, ':org' => $organizationId],
        )->queryOne();
        return is_array($row) ? [...$row, 'emailAvailable' => $this->emailAvailable()] : [
            'quietStart' => null, 'quietEnd' => null, 'timezone' => $identity->timezone ?? 'UTC',
            'displayToasts' => true, 'vibrate' => false, 'quiet' => false,
            'emailAvailable' => $this->emailAvailable(),
        ];
    }

    private function emailAvailable(): bool
    {
        $base = trim(getenv('NOTIFICATIONS_EMAIL_LINK_BASE') ?: '');
        return preg_match('#^https?://#i', $base) === 1;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateDeliverySettings(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $person = $this->access->assertAccess($identity, $organizationId);
        $start = $input['quietStart'] ?? null;
        $end = $input['quietEnd'] ?? null;
        $timezone = $input['timezone'] ?? null;
        $validTime = static fn(mixed $time): bool => is_string($time) && preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time) === 1;
        if ((($start !== null || $end !== null) && (!$validTime($start) || !$validTime($end) || $start === $end))
            || !is_string($timezone) || !in_array($timezone, \DateTimeZone::listIdentifiers(), true)
            || !is_bool($input['displayToasts'] ?? null) || !is_bool($input['vibrate'] ?? null)) {
            throw new HttpError(422, 'invalid_notification_preference');
        }
        $this->db->createCommand(
            'INSERT INTO notifications.delivery_settings
                (account_id, organization_id, quiet_start, quiet_end, timezone, display_toasts, vibrate)
             VALUES (CAST(:account AS uuid), CAST(:org AS uuid), CAST(:start AS time), CAST(:end AS time),
                 :timezone, :displayToasts, :vibrate)
             ON CONFLICT (account_id, organization_id) DO UPDATE SET quiet_start = EXCLUDED.quiet_start,
                quiet_end = EXCLUDED.quiet_end, timezone = EXCLUDED.timezone, display_toasts = EXCLUDED.display_toasts,
                vibrate = EXCLUDED.vibrate, updated_at = now()',
            [
                ':account' => $identity->accountId, ':org' => $organizationId, ':start' => $start, ':end' => $end,
                ':timezone' => $timezone, ':displayToasts' => $input['displayToasts'], ':vibrate' => $input['vibrate'],
            ],
        )->execute();
        $this->realtime->publish(
            organizationId: $organizationId,
            channel: 'user:' . $person,
            eventType: 'notification.settings.updated',
            payload: ['targetAccountId' => $identity->accountId],
            targetPersonIds: [$person],
        );
        return $this->deliverySettings($identity, $organizationId);
    }

    /**
     * Reports Web Push (VAPID) configuration and subscription state honestly.
     *
     * @return array{configured: bool, active: bool, status: string, vapidPublicKey: ?string, subscriptionCount: int, reason: ?string, previewMode: string}
     */
    public function pushStatus(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        return $this->buildPushStatus($identity->accountId, $orgId);
    }

    /** @return array{configured: bool, active: bool, status: string, vapidPublicKey: ?string, subscriptionCount: int, reason: ?string, previewMode: string} */
    public function buildPushStatus(string $accountId, string $orgId, ?string $subscriptionId = null): array
    {
        $subscriptionId = $subscriptionId !== null
            ? RealtimeService::assertUuid($subscriptionId, 'subscriptionId')
            : null;
        $countRaw = $this->db->createCommand(
            'SELECT count(*) FROM notifications.push_subscriptions
             WHERE account_id = CAST(:account AS uuid)
               AND organization_id = CAST(:org AS uuid)
               AND revoked_at IS NULL AND (CAST(:device AS uuid) IS NULL OR id = CAST(:device AS uuid))',
            [':account' => $accountId, ':org' => $orgId, ':device' => $subscriptionId],
        )->queryScalar();
        $subscriptionCount = is_numeric($countRaw) ? (int) $countRaw : 0;

        if (!WebPushDelivery::keysConfigured()) {
            return [
                'configured' => false,
                'active' => false,
                'status' => 'not_configured',
                'vapidPublicKey' => null,
                'subscriptionCount' => $subscriptionCount,
                'reason' => 'vapid_keys_not_configured',
                'previewMode' => WebPushDelivery::previewMode(),
            ];
        }

        $available = WebPushDelivery::available();
        return [
            'configured' => $available,
            'active' => $available && $subscriptionCount > 0,
            'status' => !$available ? 'delivery_unavailable' : ($subscriptionCount > 0 ? 'active' : 'unsubscribed'),
            'vapidPublicKey' => $available ? WebPushDelivery::publicKey() : null,
            'subscriptionCount' => $subscriptionCount,
            'reason' => $available ? null : 'web_push_delivery_unavailable',
            'previewMode' => WebPushDelivery::previewMode(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function preferences(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');

        $rows = $this->db->createCommand(
            'SELECT DISTINCT ON (category) category, in_app AS "inApp", realtime, web_push AS "webPush", email, sound
             FROM notifications.preferences
             WHERE account_id = CAST(:account AS uuid) AND organization_id IN (CAST(:org AS uuid), CAST(:zero AS uuid))
             ORDER BY category, (organization_id = CAST(:org AS uuid)) DESC',
            [':account' => $identity->accountId, ':org' => $orgId, ':zero' => NotificationAccess::ZERO_ORG],
        )->queryAll();

        $byCat = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $byCat[(string) $r['category']] = [
                'category' => (string) $r['category'],
                'inApp' => (bool) $r['inApp'],
                'realtime' => (bool) $r['realtime'],
                'webPush' => (bool) $r['webPush'],
                'email' => $r['category'] === 'security' || (bool) $r['email'],
                'sound' => (bool) $r['sound'],
            ];
        }

        $out = [];
        foreach (NotificationAccess::CATEGORIES as $cat) {
            $preference = $byCat[$cat] ?? [
                'category' => $cat,
                'inApp' => true,
                'realtime' => true,
                'webPush' => true,
                'email' => false,
                'sound' => true,
            ];
            $preference['email'] = $cat === 'security'
                || ($cat !== 'message' && $preference['email']);
            $out[] = $preference;
        }
        return $out;
    }

    /** @param array<string, mixed> $input */
    public function updatePreference(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $person = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $cat = is_string($input['category'] ?? null) && in_array($input['category'], NotificationAccess::CATEGORIES, true)
            ? $input['category']
            : throw new HttpError(422, 'invalid_category');

        foreach (['inApp', 'realtime', 'webPush', 'email', 'sound'] as $channel) {
            if (array_key_exists($channel, $input) && !is_bool($input[$channel])) {
                throw new HttpError(422, 'invalid_notification_preference');
            }
        }

        $this->db->createCommand(
            'WITH supplied AS (
                SELECT CAST(:inApp AS boolean) AS in_app, CAST(:realtime AS boolean) AS realtime,
                       CAST(:webPush AS boolean) AS web_push, CAST(:email AS boolean) AS email,
                       CAST(:sound AS boolean) AS sound
             )
             INSERT INTO notifications.preferences (account_id, organization_id, category, in_app, realtime, web_push, email, sound, updated_at)
             SELECT CAST(:account AS uuid), CAST(:org AS uuid), :cat,
                    COALESCE(s.in_app, inherited.in_app, true), COALESCE(s.realtime, inherited.realtime, true),
                    COALESCE(s.web_push, inherited.web_push, true), COALESCE(s.email, inherited.email, :defaultEmail),
                    COALESCE(s.sound, inherited.sound, true), now()
             FROM supplied s
             LEFT JOIN notifications.preferences inherited ON inherited.account_id = CAST(:account AS uuid)
                 AND inherited.organization_id = CAST(:zero AS uuid) AND inherited.category = :cat
             ON CONFLICT (account_id, organization_id, category) DO UPDATE SET
                in_app = COALESCE((SELECT in_app FROM supplied), preferences.in_app),
                realtime = COALESCE((SELECT realtime FROM supplied), preferences.realtime),
                web_push = COALESCE((SELECT web_push FROM supplied), preferences.web_push),
                email = COALESCE((SELECT email FROM supplied), preferences.email),
                sound = COALESCE((SELECT sound FROM supplied), preferences.sound),
                updated_at = now()',
            [
                ':account' => $identity->accountId,
                ':org' => $orgId,
                ':zero' => NotificationAccess::ZERO_ORG,
                ':cat' => $cat,
                ':defaultEmail' => $cat === 'security',
                ':inApp' => $input['inApp'] ?? null,
                ':realtime' => $input['realtime'] ?? null,
                ':webPush' => $input['webPush'] ?? null,
                ':email' => $cat === 'security' ? true : ($cat === 'message' ? false : ($input['email'] ?? null)),
                ':sound' => $input['sound'] ?? null,
            ],
        )->execute();

        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $person,
            eventType: 'notification.settings.updated',
            payload: ['targetAccountId' => $identity->accountId, 'category' => $cat],
            targetPersonIds: [$person],
        );

        return ['items' => $this->preferences($identity, $orgId)];
    }

    /** @param array<string, mixed> $input */
    public function registerPushSubscription(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rawEndpoint = $input['endpoint'] ?? null;
        $endpoint = is_string($rawEndpoint) ? trim($rawEndpoint) : '';
        if ($endpoint === '') {
            throw new HttpError(422, 'invalid_push_endpoint');
        }

        $key = $input['p256dh'] ?? null;
        $auth = $input['authSecret'] ?? null;
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{87}$/D', $key)
            || !is_string($auth) || !preg_match('/^[A-Za-z0-9_-]{22}$/D', $auth)) {
            throw new HttpError(422, 'invalid_push_keys');
        }
        if (!WebPushDelivery::available()) {
            throw new HttpError(503, 'web_push_delivery_unavailable');
        }
        if (WebPushDelivery::allowedHost($endpoint) === null) {
            throw new HttpError(422, 'invalid_push_endpoint');
        }

        $rawLabel = $input['deviceLabel'] ?? null;
        $label = is_string($rawLabel) ? mb_substr($rawLabel, 0, 120) : 'Browser';
        $id = $this->db->transaction(function () use ($identity, $orgId, $personId, $endpoint, $key, $auth, $label): string {
            // One browser endpoint can be enabled in several organizations of the same account.
            // Serialize reassignment before revoking registrations from the previous account.
            $this->db->createCommand(
                'SELECT pg_advisory_xact_lock(hashtextextended(:endpoint, 4729))',
                [':endpoint' => $endpoint],
            )->queryScalar();
            $this->db->createCommand(
                'UPDATE notifications.push_subscriptions SET revoked_at = now(), updated_at = now()
                 WHERE endpoint = :endpoint AND account_id <> CAST(:account AS uuid) AND revoked_at IS NULL',
                [':endpoint' => $endpoint, ':account' => $identity->accountId],
            )->execute();
            return (string) $this->db->createCommand(
                'INSERT INTO notifications.push_subscriptions (account_id, person_id, organization_id, endpoint, p256dh, auth_secret, device_label, revoked_at)
                 VALUES (CAST(:account AS uuid), CAST(:person AS uuid), CAST(:org AS uuid), :endpoint, :p256dh, :auth, :label, NULL)
                 ON CONFLICT (account_id, organization_id, endpoint) DO UPDATE SET
                    person_id = EXCLUDED.person_id,
                    p256dh = EXCLUDED.p256dh,
                    auth_secret = EXCLUDED.auth_secret,
                    device_label = EXCLUDED.device_label,
                    revoked_at = NULL, updated_at = now()
                 RETURNING id::text',
                [
                    ':account' => $identity->accountId,
                    ':person' => $personId,
                    ':org' => $orgId,
                    ':endpoint' => $endpoint,
                    ':p256dh' => $key,
                    ':auth' => $auth,
                    ':label' => $label,
                ],
            )->queryScalar();
        });

        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'notification.settings.updated',
            payload: ['targetAccountId' => $identity->accountId, 'push' => true],
            targetPersonIds: [$personId],
        );

        return ['id' => $id, 'registered' => true];
    }

    /** @return array{items: list<array<string, mixed>>} */
    public function pushSubscriptions(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rows = $this->db->createCommand(
            'SELECT id::text AS id, device_label AS "deviceLabel", created_at::text AS "createdAt",
                    updated_at::text AS "updatedAt", last_success_at::text AS "lastSuccessAt",
                    last_failure_at::text AS "lastFailureAt", last_failure_code AS "lastFailureCode"
             FROM notifications.push_subscriptions
             WHERE account_id = CAST(:account AS uuid) AND organization_id = CAST(:org AS uuid) AND revoked_at IS NULL
             ORDER BY updated_at DESC LIMIT 20',
            [':account' => $identity->accountId, ':org' => $orgId],
        )->queryAll();
        return ['items' => array_map(static fn(array $row): array => [
            'id' => (string) $row['id'],
            'deviceLabel' => (string) $row['deviceLabel'],
            'createdAt' => (string) $row['createdAt'],
            'updatedAt' => (string) $row['updatedAt'],
            'lastSuccessAt' => $row['lastSuccessAt'] === null ? null : (string) $row['lastSuccessAt'],
            'lastFailureAt' => $row['lastFailureAt'] === null ? null : (string) $row['lastFailureAt'],
            'lastFailureCode' => $row['lastFailureCode'] === null ? null : (string) $row['lastFailureCode'],
        ], $rows)];
    }

    public function revokePushSubscription(AuthenticatedIdentity $identity, string $organizationId, string $id): array
    {
        $person = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $subId = RealtimeService::assertUuid($id, 'id');
        $this->db->createCommand(
            'UPDATE notifications.push_subscriptions SET revoked_at = now(), updated_at = now()
             WHERE id = CAST(:id AS uuid) AND account_id = CAST(:account AS uuid)
               AND organization_id = CAST(:org AS uuid) AND revoked_at IS NULL',
            [':id' => $subId, ':account' => $identity->accountId, ':org' => $orgId],
        )->execute();
        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $person,
            eventType: 'notification.settings.updated',
            payload: ['targetAccountId' => $identity->accountId, 'push' => true],
            targetPersonIds: [$person],
        );
        return ['revoked' => true];
    }
}
