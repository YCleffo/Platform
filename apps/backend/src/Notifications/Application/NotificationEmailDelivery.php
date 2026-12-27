<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Account\Application\AccountReadProjection;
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
        private NotificationEmailContent $content,
    ) {}

    public function queue(
        string $notificationId,
        string $organizationId,
        string $personId,
        NotificationRequest $request,
    ): void {
        $this->queueBatch($organizationId, [strtolower($personId) => $notificationId], $request);
    }

    /** @param array<string,string> $notificationIds Newly inserted notification IDs by recipient person ID. */
    public function queueBatch(string $organizationId, array $notificationIds, NotificationRequest $request): void
    {
        if ($notificationIds === []) {
            return;
        }
        $base = rtrim(trim(getenv('NOTIFICATIONS_EMAIL_LINK_BASE') ?: ''), '/');
        if ($base === '' || !preg_match('#^https?://#i', $base)) {
            return;
        }
        if ($request->category === 'security' || NotificationTypeRegistry::isSecurityKind($request->kind)
            || !NotificationTypeRegistry::allowsProductEmail($request->category)) {
            return;
        }

        // Recheck current membership, address and channel after insertion, in the same statement.
        $addresses = AccountReadProjection::verifiedMemberEmails($organizationId, array_keys($notificationIds), $request->accountId);
        $rows = $this->db->createCommand(
            'SELECT DISTINCT ON (a.person_id) a.person_id::text, a.locale, a.email
             FROM (' . $addresses->sql . ') a
             JOIN LATERAL (
                SELECT p.email FROM notifications.preferences p
                WHERE p.account_id = a.id AND p.category = :cat
                  AND p.organization_id IN (CAST(:org AS uuid), CAST(:zero AS uuid))
                ORDER BY (p.organization_id = CAST(:org AS uuid)) DESC
                LIMIT 1
             ) preference ON preference.email IS TRUE
             ORDER BY a.person_id, a.email_rank',
            [
                ...$addresses->params,
                ':org' => $organizationId,
                ':cat' => $request->category,
                ':zero' => NotificationAccess::ZERO_ORG,
            ],
        )->queryAll();
        $recipients = array_column($rows, null, 'person_id');

        $path = $request->resourcePath !== null && str_starts_with($request->resourcePath, '/') && !str_starts_with($request->resourcePath, '//')
            ? $request->resourcePath
            : '/notifications-center';
        foreach ($notificationIds as $personId => $notificationId) {
            $row = $recipients[$personId] ?? null;
            if ($row === null) {
                continue;
            }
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
                        ...$this->content->format($request->kind, $request->title, $request->body, $locale, $request->payload),
                        'actionUrl' => $base . $path,
                    ],
                    aggregateType: 'notification',
                    aggregateId: $notificationId,
                )));
            } catch (Throwable) {
                // A mail backlog must not roll back the in-app notification or the business operation.
            }
        }
    }
}
