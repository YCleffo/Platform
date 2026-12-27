<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Communication\Application\EmailService;
use App\Core\Communication\Application\QueueEmailCommand;
use Throwable;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Queues product notification email through the canonical communication outbox.
 *
 * Security email is owned by Core Auth and is never duplicated here.
 */
final readonly class NotificationEmailDelivery
{
    public function __construct(
        private ConnectionInterface $db,
        private EmailService $email,
    ) {}

    public function queue(
        string $notificationId,
        string $organizationId,
        string $personId,
        ?string $accountId,
        string $category,
        string $kind,
        string $title,
        string $body,
        ?string $resourcePath,
    ): void {
        $base = rtrim(trim(getenv('NOTIFICATIONS_EMAIL_LINK_BASE') ?: ''), '/');
        if ($base === '' || !preg_match('#^https?://#i', $base)) {
            return;
        }
        if ($category === 'security' || NotificationTypeRegistry::isSecurityKind($kind)
            || !NotificationTypeRegistry::allowsProductEmail($category)) {
            return;
        }

        $row = $this->db->createCommand(
            "SELECT a.id::text AS id, a.locale, i.value AS email
             FROM core.accounts a
             JOIN core.auth_identifiers i ON i.account_id = a.id
                AND i.identifier_type = 'email' AND i.verified_at IS NOT NULL
             JOIN core.organization_memberships m ON m.person_id = a.person_id
                AND m.organization_id = CAST(:org AS uuid) AND m.status = 'active' AND m.left_at IS NULL
             LEFT JOIN LATERAL (
                SELECT p.email FROM notifications.preferences p
                WHERE p.account_id = a.id AND p.category = :cat
                  AND p.organization_id IN (CAST(:org AS uuid), CAST(:zero AS uuid))
                ORDER BY (p.organization_id = CAST(:org AS uuid)) DESC
                LIMIT 1
             ) preference ON true
             WHERE a.person_id = CAST(:person AS uuid)
               AND a.status = 'active' AND a.disabled_at IS NULL AND a.archived_at IS NULL
               AND (CAST(:account AS uuid) IS NULL OR a.id = CAST(:account AS uuid))
               AND preference.email IS TRUE
             ORDER BY (a.id = CAST(:account AS uuid)) DESC NULLS LAST,
                      (i.is_primary IS TRUE) DESC, i.verified_at DESC, a.created_at
             LIMIT 1",
            [
                ':org' => $organizationId,
                ':person' => $personId,
                ':account' => $accountId,
                ':cat' => $category,
                ':zero' => NotificationAccess::ZERO_ORG,
            ],
        )->queryOne();
        if (!is_array($row)) {
            return;
        }

        $path = $resourcePath !== null && str_starts_with($resourcePath, '/') && !str_starts_with($resourcePath, '//')
            ? $resourcePath
            : '/notifications-center';
        $locale = (string) ($row['locale'] ?? 'en-US');
        try {
            // Yii creates a savepoint when notification delivery already owns the transaction.
            $this->db->transaction(fn() => $this->email->queue(new QueueEmailCommand(
                producerModule: 'core.notifications',
                recipientAddress: (string) $row['email'],
                recipientName: null,
                locale: $locale,
                templateCode: 'notifications.alert',
                variables: [
                    'title' => self::localizedTitle($kind, $title, $locale),
                    'body' => $body,
                    'actionUrl' => $base . $path,
                ],
                aggregateType: 'notification',
                aggregateId: $notificationId,
            )));
        } catch (Throwable) {
            // A mail backlog must not roll back the in-app notification or the business operation.
        }
    }

    private static function localizedTitle(string $kind, string $fallback, string $locale): string
    {
        $ru = str_starts_with(strtolower($locale), 'ru');
        $titles = [
            'storage_file_conflict' => ['Файл изменён в другом месте', 'File changed elsewhere'],
            'media_processing_completed' => ['Обработка медиа завершена', 'Media processing completed'],
            'media_processing_failed' => ['Не удалось обработать медиа', 'Media processing failed'],
            'classroom_session_needs_attention' => ['Сессия класса требует внимания', 'Classroom session needs attention'],
            'device_revoked' => ['Доступ устройства отозван', 'Device access revoked'],
            'parent_schedule_created' => ['Новое занятие в расписании', 'New lesson in the schedule'],
            'parent_schedule_changed' => ['Расписание изменилось', 'Schedule changed'],
        ];
        return isset($titles[$kind]) ? $titles[$kind][$ru ? 0 : 1] : $fallback;
    }
}
