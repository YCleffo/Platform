<?php

declare(strict_types=1);

namespace App\Realtime\Infrastructure;

use App\Activity\Application\ActivityAccess;
use App\Activity\Application\Mafia\MafiaAccess;
use App\Chat\Application\ChatRoomVisibility;
use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Auth\Application\AuthenticationService;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Presence\Application\PresenceVisibilityPolicy;
use App\Core\Rbac\Application\PermissionService;
use App\DeviceManagement\Application\DeviceAccess;
use App\Core\Module\Application\ModuleRepository;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use App\Storage\Application\StorageAccess;
use Closure;

final readonly class DefaultRealtimeChannelAuthorizer implements RealtimeChannelAuthorizerInterface
{
    /**
     * @param (Closure(): DeviceAccess)|null $devices
     * @param (Closure(): StorageAccess)|null $storage
     * @param (Closure(): MafiaAccess)|null $games
     */
    public function __construct(
        private ChatRoomVisibility $chat,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        private ActivityAccess $activities,
        private AuthenticationService $authentication,
        private ModuleRepository $modules,
        private PresenceVisibilityPolicy $presence,
        private ?Closure $devices,
        private ?Closure $storage,
        private ?Closure $games = null,
    ) {}

    public function canConnect(string $accountId, string $personId, string $sessionId, string $organizationId): bool
    {
        return $organizationId !== ''
            && $this->authentication->sessionIsActiveFor($accountId, $personId, $sessionId)
            && $this->canSubscribe($accountId, $personId, $organizationId, 'org:' . $organizationId);
    }

    public function canSubscribe(string $accountId, string $personId, string $organizationId, string $channel): bool
    {
        if (!$this->organizations->activeMember($personId, $organizationId)) {
            return false;
        }
        if (!$this->modules->findByCode('realtime', $accountId, $organizationId)?->enabled
            || !$this->permissions->hasPermission($accountId, 'realtime.connect')) {
            return false;
        }

        $parts = explode(':', $channel, 2);
        if (count($parts) !== 2) {
            return false;
        }
        [$prefix, $targetId] = $parts;
        if (!Uuid::isAny($targetId)) {
            return false;
        }
        $targetId = strtolower($targetId);

        return match ($prefix) {
            'org' => strcasecmp($targetId, $organizationId) === 0,
            'user' => strcasecmp($targetId, $personId) === 0,
            'room' => $this->chat->allows($accountId, $personId, $organizationId, $targetId),
            'assessment', 'activity' => $this->activities->canSubscribe($accountId, $organizationId, $personId, $targetId),
            'game' => $this->games !== null && ($this->games)()->canSubscribe($accountId, $personId, $organizationId, $targetId),
            default => false,
        };
    }

    public function visiblePresence(array $personIds): array
    {
        return $this->presence->visiblePeople($personIds);
    }

    public function canReceiveChatEvents(string $accountId, string $organizationId): bool
    {
        return $this->modules->findByCode('chat', $accountId, $organizationId)?->enabled && $this->permissions->hasPermission($accountId, 'chat.use');
    }

    public function canReceiveNotificationEvents(string $accountId, string $organizationId): bool
    {
        return $this->modules->findByCode('notifications', $accountId, $organizationId)?->enabled && $this->permissions->hasPermission($accountId, 'notifications.use');
    }

    public function canReceiveWorkspaceEvents(string $accountId, string $organizationId): bool
    {
        return $this->modules->findByCode('workspace', $accountId, $organizationId)?->enabled
            && $this->permissions->hasPermission($accountId, 'workspace.use');
    }

    public function canReceiveActivityOrganizationEvents(string $accountId, string $organizationId): bool
    {
        return $this->modules->findByCode('activity', $accountId, $organizationId)?->enabled
            && $this->permissions->hasPermission($accountId, 'activity.use');
    }

    public function roomEventRecipients(string $organization, string $room, ?string $message): array
    {
        $available = $this->modules->accountFilter('realtime');
        if ($available === null) {
            return [];
        }
        $eligible = [];
        foreach ($this->chat->participants($organization, $room, ['realtime.connect'], $message) as $person => $accounts) {
            $allowed = array_values(array_filter($accounts, static fn(string $account): bool => $available($account, $organization)));
            if ($allowed !== []) {
                $eligible[$person] = $allowed;
            }
        }
        return $eligible;
    }

    public function visibleResourceIds(string $accountId, string $personId, string $organizationId, string $type, array $ids): array
    {
        $ids = array_values(array_filter($ids, Uuid::isValid(...)));
        if ($ids === []) {
            return [];
        }
        $viewer = new AuthenticatedIdentity($accountId, $personId, '', [], [], null, null);
        return match ($type) {
            'activity.assignment' => $this->activities->visibleAssignments($accountId, $personId, $organizationId, $ids),
            'activity.attempt' => $this->activities->visibleAttemptEvents($accountId, $personId, $organizationId, $ids),
            'device', 'classroom.session' => $this->devices === null ? []
                : ($this->devices)()->visibleResourceIds($viewer, $organizationId, $type, $ids),
            'storage.file' => $this->storage === null ? []
                : ($this->storage)()->visibleFileIds($viewer, $organizationId, $ids, includeDeleted: true),
            default => [],
        };
    }

    public function visibleMessageIds(string $organizationId, string $personId, string $roomId, array $ids): array
    {
        return $this->chat->visibleMessageIds($organizationId, $personId, $roomId, $ids);
    }

    public function visibleRoomList(string $accountId, string $personId, string $organizationId): string
    {
        return $this->chat->roomList($accountId, $personId, [$organizationId]);
    }
}
