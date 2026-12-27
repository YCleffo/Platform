<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Organization\Application\OrganizationMemberAvailability;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ChatOwnershipRecovery
{
    public function __construct(private ConnectionInterface $db, private OrganizationMemberAvailability $availability) {}

    public function version(string $org, string $room, string $actor, string $role): ?string
    {
        if (!$this->authorized($role)) {
            return null;
        }
        $owner = $this->soleOwner($org, $room);
        return $owner !== null && $this->availability->confirmedUnavailable($org, $owner)
            ? $this->revision($org, $room, $actor, $owner) : null;
    }

    /** Called after locking the room. A stale recovery must never become a regular owner transfer. */
    public function resolve(string $org, string $room, string $actor, string $role, string $target, string $version): string
    {
        if (!$this->authorized($role)) {
            throw $role === 'owner'
                ? new HttpError(409, 'room_ownership_changed')
                : new HttpError(403, 'cannot_update_member');
        }
        if (preg_match('/\A[0-9a-f]{64}\z/', $version) !== 1) {
            throw new HttpError(422, 'invalid_ownership_recovery_version');
        }
        $owner = $this->soleOwner($org, $room);
        if ($owner === null || $this->revision($org, $room, $actor, $owner) !== $version) {
            throw new HttpError(409, 'room_ownership_changed');
        }
        $this->availability->lock($org, [$actor, $owner, $target]);
        if (!$this->availability->confirmedUnavailable($org, $owner)) {
            throw new HttpError(409, 'room_ownership_changed');
        }
        return $owner;
    }

    private function authorized(string $role): bool
    {
        return $role === 'admin';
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

    /** Optimistic concurrency only. Never disclose the inaccessible member's ID to the room. */
    private function revision(string $org, string $room, string $actor, string $owner): string
    {
        return hash('sha256', implode(':', [$org, $room, $actor, $owner]));
    }
}
