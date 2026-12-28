<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Module\Application\ModuleRepository;
use App\Core\Organization\Application\OrganizationMemberAvailability;
use App\Core\Privacy\Application\PrivacyResourceUsePolicy;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Security\Application\IdentifierDigestService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ChatOwnershipRecovery
{
    public function __construct(
        private ConnectionInterface $db,
        private OrganizationMemberAvailability $availability,
        private PrivacyResourceUsePolicy $privacy,
        private PermissionService $permissions,
        private ModuleRepository $modules,
        private IdentifierDigestService $digests,
    ) {}

    /** Organization membership must be established independently, even for superadmins. */
    public function assertAdministrator(string $org, string $account): void
    {
        if ($this->modules->findByCode('chat', $account, $org)?->enabled !== true) {
            throw new HttpError(404, 'module_unavailable');
        }
        foreach ($this->permissions->getRoles($account) as $role) {
            if (in_array($role->code, ['core.admin', 'core.superadmin'], true)) {
                return;
            }
        }
        throw new HttpError(403, 'access_denied');
    }

    public function canDelegate(string $role): bool
    {
        return in_array($role, ['admin', 'moderator'], true);
    }

    public function version(string $org, string $room, string $actor): ?string
    {
        $owner = $this->soleOwner($org, $room);
        return $owner !== null && $this->canRecover($org, $room, $owner)
            ? $this->revision($org, $room, $actor, $owner) : null;
    }

    /**
     * Every ownership decision calls this before locking the room: erasure locks a person first and their rooms second.
     * Returns the owner that must still be current once the room is locked.
     */
    public function lockPeople(string $org, string $room, string $actor, string $target): ?string
    {
        $owner = $this->soleOwner($org, $room);
        $this->availability->lock($org, $owner === null ? [$actor, $target] : [$actor, $owner, $target]);
        return $owner;
    }

    /** Called after locking the room. A stale recovery must never become a regular owner transfer. */
    public function resolve(string $org, string $room, string $actor, ?string $lockedOwner, string $version): string
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $version) !== 1) {
            throw new HttpError(422, 'invalid_ownership_recovery_version');
        }
        $owner = $this->soleOwner($org, $room);
        if ($owner === null || $owner !== $lockedOwner
            || !hash_equals($this->revision($org, $room, $actor, $owner), $version)
            || !$this->canRecover($org, $room, $owner)) {
            throw new HttpError(409, 'room_ownership_changed');
        }
        return $owner;
    }

    private function canRecover(string $org, string $room, string $owner): bool
    {
        // Departed owners are absent from chat.active_members. Their processing blocks still apply.
        return $this->availability->confirmedUnavailable($org, $owner)
            && $this->privacy->allowed($owner, 'chat.room', $room, 'chat')
            && $this->privacy->allowed($owner, 'education.thread', $room, 'chat');
    }

    private function soleOwner(string $org, string $room): ?string
    {
        // A disabled owner is absent from the visible directory. Count all current ownership records.
        $owners = $this->db->createCommand(
            "SELECT m.person_id::text FROM chat.members m
             JOIN chat.rooms r ON r.id = m.room_id AND r.organization_id = m.organization_id
             WHERE r.organization_id = :org AND r.id = :room AND r.archived_at IS NULL AND r.room_type <> 'direct'
               AND m.role = 'owner' AND m.left_at IS NULL LIMIT 2",
            [':org' => $org, ':room' => $room],
        )->queryColumn();
        return count($owners) === 1 ? (string) $owners[0] : null;
    }

    /** Optimistic concurrency only. The key stops a reader from confirming a guess at the inaccessible owner. */
    private function revision(string $org, string $room, string $actor, string $owner): string
    {
        return $this->digests->digest(implode(':', ['chat.ownership-recovery', $org, $room, $actor, $owner]));
    }
}
