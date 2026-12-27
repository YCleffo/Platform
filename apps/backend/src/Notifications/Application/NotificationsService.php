<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Communication\Application\EmailService;
use App\Realtime\Application\RealtimeEvent;
use App\Realtime\Application\RealtimeService;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Public Notifications Center boundary. Delegates to focused inbox, delivery, and preference services.
 */
final readonly class NotificationsService
{
    public const CATEGORIES = NotificationAccess::CATEGORIES;

    private NotificationInboxService $inbox;
    private NotificationDeliveryService $delivery;
    private NotificationPreferencesService $preferences;

    public function __construct(
        ConnectionInterface $db,
        private NotificationAccess $access,
        RealtimeService $realtime,
        ?EmailService $email = null,
    ) {
        $this->preferences = new NotificationPreferencesService($db, $access, $realtime);
        $this->inbox = new NotificationInboxService($db, $access, $this->preferences, $realtime);
        $this->delivery = new NotificationDeliveryService(
            $db,
            $realtime,
            $this->inbox,
            $access,
            $email === null ? null : new NotificationEmailDelivery($db, $email),
        );
    }

    public function enabled(): bool
    {
        return $this->access->availability->enabled();
    }

    /** @param array<string, mixed> $query */
    public function listNotifications(AuthenticatedIdentity $identity, string $organizationId, array $query = [], ?string $studentId = null): array
    {
        return $this->inbox->listNotifications($identity, $organizationId, $query, $studentId);
    }

    /** @return list<array{id: string, kind: string, createdAt: string, readAt: ?string}> */
    public function familyNotices(AuthenticatedIdentity $identity): array
    {
        return $this->inbox->familyNotices($identity);
    }

    public function unreadCount(string $organizationId, string $personId, string $accountId): int
    {
        return $this->inbox->unreadCount($organizationId, $personId, $accountId);
    }

    public function inboxUnreadCount(AuthenticatedIdentity $identity, string $organizationId, ?string $studentId = null): int
    {
        return $this->inbox->inboxUnreadCount($identity, $organizationId, $studentId);
    }

    /** @param array<string, mixed> $payload */
    public function notify(
        string $organizationId,
        string $personId,
        string $category,
        string $kind,
        string $title,
        string $body = '',
        ?string $roomId = null,
        ?string $messageId = null,
        ?string $resourceType = null,
        ?string $resourceId = null,
        ?string $resourcePath = null,
        ?string $parentStudentId = null,
        ?string $eventKey = null,
        string $priority = 'normal',
        array $payload = [],
        ?string $accountId = null,
        ?string $groupKey = null,
        ?string $historyCreatedAt = null,
    ): ?array {
        return $this->delivery->notify($organizationId, $personId, $category, $kind, $title, $body, $roomId, $messageId, $resourceType, $resourceId, $resourcePath, $parentStudentId, $eventKey, $priority, $payload, $accountId, $groupKey, $historyCreatedAt);
    }

    /**
     * @param list<string> $personIds
     * @param array<string, mixed> $payload
     * @return list<RealtimeEvent>
     */
    public function notifyBatch(
        string $organizationId,
        array $personIds,
        string $category,
        string $kind,
        string $title,
        string $body = '',
        ?string $roomId = null,
        ?string $messageId = null,
        ?string $resourceType = null,
        ?string $resourceId = null,
        ?string $resourcePath = null,
        string $priority = 'normal',
        array $payload = [],
        ?string $eventKey = null,
        ?string $accountId = null,
        ?string $parentStudentId = null,
        ?string $groupKey = null,
    ): array {
        return $this->delivery->notifyBatch($organizationId, $personIds, $category, $kind, $title, $body, $roomId, $messageId, $resourceType, $resourceId, $resourcePath, $priority, $payload, $eventKey, $accountId, $parentStudentId, $groupKey);
    }

    /** @return list<RealtimeEvent> */
    public function notifyRoomMessage(
        string $organizationId,
        array $personIds,
        string $roomId,
        string $messageId,
        string $senderPersonId,
        string $title,
        string $preview,
    ): array {
        return $this->delivery->notifyRoomMessage($organizationId, $personIds, $roomId, $messageId, $senderPersonId, $title, $preview);
    }

    public function clearMessagePreview(string $organizationId, string $roomId, string $messageId): void
    {
        $this->delivery->clearMessagePreview($organizationId, $roomId, $messageId);
    }

    public function markRoomRead(
        string $organizationId,
        string $personId,
        string $roomId,
        string $messageId,
        string $messageCreatedAt,
        string $accountId,
    ): ?RealtimeEvent {
        return $this->delivery->markRoomRead($organizationId, $personId, $roomId, $messageId, $messageCreatedAt, $accountId);
    }

    public function markRead(AuthenticatedIdentity $identity, string $organizationId, string $id, ?string $studentId = null): array
    {
        return $this->inbox->markRead($identity, $organizationId, $id, $studentId);
    }

    public function markAllRead(AuthenticatedIdentity $identity, string $organizationId, ?string $category = null, ?string $studentId = null): array
    {
        return $this->inbox->markAllRead($identity, $organizationId, $category, $studentId);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{updated: int, ids: list<string>, unreadCount: int}
     */
    public function bulkRead(AuthenticatedIdentity $identity, string $organizationId, array $input, ?string $studentId = null): array
    {
        return $this->inbox->bulkRead($identity, $organizationId, $input, $studentId);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{archived: int, ids: list<string>, unreadCount: int}
     */
    public function bulkArchive(AuthenticatedIdentity $identity, string $organizationId, array $input, ?string $studentId = null): array
    {
        return $this->inbox->bulkArchive($identity, $organizationId, $input, $studentId);
    }

    public function resolvePushClick(AuthenticatedIdentity $identity, string $token): array
    {
        return $this->inbox->resolvePushClick($identity, $token);
    }

    public function deliverySettings(AuthenticatedIdentity $identity, string $organizationId): array
    {
        return $this->preferences->deliverySettings($identity, $organizationId);
    }

    /** @param array<string, mixed> $input */
    public function updateDeliverySettings(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        return $this->preferences->updateDeliverySettings($identity, $organizationId, $input);
    }

    public function pushStatus(AuthenticatedIdentity $identity, string $organizationId): array
    {
        return $this->preferences->pushStatus($identity, $organizationId);
    }

    public function preferences(AuthenticatedIdentity $identity, string $organizationId): array
    {
        return $this->preferences->preferences($identity, $organizationId);
    }

    /** @param array<string, mixed> $input */
    public function updatePreference(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        return $this->preferences->updatePreference($identity, $organizationId, $input);
    }

    /** @param array<string, mixed> $input */
    public function registerPushSubscription(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        return $this->preferences->registerPushSubscription($identity, $organizationId, $input);
    }

    public function pushSubscriptions(AuthenticatedIdentity $identity, string $organizationId): array
    {
        return $this->preferences->pushSubscriptions($identity, $organizationId);
    }

    public function revokePushSubscription(AuthenticatedIdentity $identity, string $organizationId, string $id): array
    {
        return $this->preferences->revokePushSubscription($identity, $organizationId, $id);
    }
}
