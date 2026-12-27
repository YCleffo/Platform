<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Chat\Application\Calls\CallService;
use App\Core\Auth\Application\AuthenticatedIdentity;

/**
 * Universal multi-tenant Chat Engine public boundary.
 *
 * This class is intentionally a thin delegation layer over focused application services.
 * It exists to keep the HTTP action and lateral consumers (Workspace, Education) on a
 * stable entry point while the cohesive services below own the behavior:
 *
 * - {@see ChatRoomService}        rooms, membership, context revocation, preferences
 * - {@see ChatMessageService}     sending, edits, deletion, receipts, pins, drafts
 * - {@see ChatMessageQueryService} message history and search
 * - {@see ChatDiscoveryService}   organizations and context contacts
 * - {@see CallService}            invitations, participation, media access and reconciliation
 * - {@see ChatAccess}             shared tenancy, permission, membership and context guard
 */
final readonly class ChatService
{
    public function __construct(
        private ChatRoomService $rooms,
        private ChatMessageService $messages,
        private ChatMessageQueryService $messageQueries,
        private ChatDiscoveryService $discovery,
        public CallService $calls,
    ) {}

    /** @param array<string, mixed> $query @return array<string, mixed> */
    public function listRooms(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        return $this->rooms->listRooms($identity, $organizationId, $query);
    }

    /** @return array<string, mixed> */
    public function getRoom(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $context = []): array
    {
        return $this->rooms->getRoom($identity, $organizationId, $roomId, $context);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createRoom(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        return $this->rooms->createRoom($identity, $organizationId, $input);
    }

    /** @param array<string, mixed> $query @return array<string, mixed> */
    public function listMessages(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $query = []): array
    {
        return $this->messageQueries->listMessages($identity, $organizationId, $roomId, $query);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function sendMessage(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        return $this->messages->sendMessage($identity, $organizationId, $roomId, $input);
    }

    /** @return array<string, mixed> */
    public function editMessage(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $messageId,
        string $newBody,
    ): array {
        return $this->messages->editMessage($identity, $organizationId, $roomId, $messageId, $newBody);
    }

    /** @return array{deleted: true, mode: string} */
    public function deleteMessage(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $messageId,
        string $mode = 'for_me',
    ): array {
        return $this->messages->deleteMessage($identity, $organizationId, $roomId, $messageId, $mode);
    }

    /** @return array{reacted: bool, reactions: list<array{emoji: string, count: int, reacted: bool}>} */
    public function toggleReaction(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $messageId,
        string $emoji,
    ): array {
        return $this->messages->toggleReaction($identity, $organizationId, $roomId, $messageId, $emoji);
    }

    /** @return array{read: true, lastReadMessageId: ?string} */
    public function markRead(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        ?string $lastSeenMessageId = null,
    ): array {
        return $this->messages->markRead($identity, $organizationId, $roomId, $lastSeenMessageId);
    }

    public function acknowledgeDelivery(AuthenticatedIdentity $identity, string $organizationId, string $roomId, string $messageId): array
    {
        return $this->messages->acknowledgeDelivery($identity, $organizationId, $roomId, $messageId);
    }

    /** @return array{roomId: string, pinnedMessageId: ?string, previousPinnedMessageId: ?string} */
    public function pinMessage(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        ?string $messageId,
        ?array $expected = null,
    ): array {
        return $this->messages->pinMessage($identity, $organizationId, $roomId, $messageId, $expected);
    }

    /** @param array<string, mixed> $input */
    public function saveDraft(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        return $this->messages->saveDraft($identity, $organizationId, $roomId, $input);
    }

    /** @return array{added: true, roomId: string, personId: string} */
    public function addMember(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $targetPersonId,
    ): array {
        return $this->rooms->addMember($identity, $organizationId, $roomId, $targetPersonId);
    }

    public function updateMember(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $targetPersonId,
        string $role,
    ): array {
        return $this->rooms->updateMember($identity, $organizationId, $roomId, $targetPersonId, $role);
    }

    /** @return array{removed: true, roomId: string, personId: string} */
    public function removeMember(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $targetPersonId,
    ): array {
        return $this->rooms->removeMember($identity, $organizationId, $roomId, $targetPersonId);
    }

    /** @return array{left: true, roomId: string, personId: string} */
    public function leaveRoom(AuthenticatedIdentity $identity, string $organizationId, string $roomId): array
    {
        return $this->rooms->leaveRoom($identity, $organizationId, $roomId);
    }

    public function recoveryVersion(AuthenticatedIdentity $identity, string $organizationId, string $roomId): array
    {
        return $this->rooms->recoveryVersion($identity, $organizationId, $roomId);
    }

    public function transferOwnership(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $targetPersonId,
        ?string $recoveryVersion = null,
        bool $asOrganizationAdmin = false,
    ): array {
        return $this->rooms->transferOwnership($identity, $organizationId, $roomId, $targetPersonId, $recoveryVersion, $asOrganizationAdmin);
    }

    public function deleteRoom(AuthenticatedIdentity $identity, string $organizationId, string $roomId, bool $confirmed): array
    {
        return $this->rooms->deleteRoom($identity, $organizationId, $roomId, $confirmed);
    }

    public function revokeContextAccess(
        string $organizationId,
        string $contextType,
        string $contextId,
        string $personId,
        string $actorAccountId,
        string $actorPersonId,
    ): void {
        $this->rooms->revokeContextAccess($organizationId, $contextType, $contextId, $personId, $actorAccountId, $actorPersonId);
    }

    /** @param array<string, mixed> $input */
    public function updateRoomPreferences(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        return $this->rooms->updateRoomPreferences($identity, $organizationId, $roomId, $input);
    }

    /** @return array<string, mixed> */
    public function searchMessages(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $queryText,
        ?string $roomId = null,
        array $query = [],
    ): array {
        return $this->messageQueries->searchMessages($identity, $organizationId, $queryText, $roomId, $query);
    }

    /** @return array{items: list<array{id: string, name: string}>, personId: string} */
    public function myOrganizations(AuthenticatedIdentity $identity, ?string $roomId = null): array
    {
        return $this->discovery->myOrganizations($identity, $roomId);
    }

    /** @return array{items: list<array<string, mixed>>, hasMore: bool, offset: int} */
    public function contacts(
        AuthenticatedIdentity $identity,
        string $organizationId,
        ?string $query = null,
        array $context = [],
    ): array {
        return $this->discovery->contacts($identity, $organizationId, $query, $context);
    }
}
