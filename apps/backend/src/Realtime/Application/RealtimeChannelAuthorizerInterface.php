<?php

declare(strict_types=1);

namespace App\Realtime\Application;

interface RealtimeChannelAuthorizerInterface
{
    public function canConnect(string $accountId, string $personId, string $sessionId, string $organizationId): bool;

    public function canSubscribe(string $accountId, string $personId, string $organizationId, string $channel): bool;

    /** @return array<string,list<string>> Current recipients by person and account. */
    public function roomEventRecipients(string $organization, string $room, ?string $message): array;

    public function visibleRoomList(string $accountId, string $personId, string $organizationId): string;

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    public function visibleResourceIds(string $accountId, string $personId, string $organizationId, string $type, array $ids): array;

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    public function visibleMessageIds(string $organizationId, string $personId, string $roomId, array $ids): array;

    /**
     * @param list<string> $personIds
     * @return list<string> People who let others see their presence.
     */
    public function visiblePresence(array $personIds): array;

    public function canReceiveChatEvents(string $accountId, string $organizationId): bool;

    public function canReceiveNotificationEvents(string $accountId, string $organizationId): bool;

    /** Additional permission for private Workspace updates on a shared channel. */
    public function canReceiveWorkspaceEvents(string $accountId, string $organizationId): bool;

    public function canReceiveActivityOrganizationEvents(string $accountId, string $organizationId): bool;
}
