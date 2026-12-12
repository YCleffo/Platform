<?php

declare(strict_types=1);

namespace App\Realtime\Infrastructure;

use App\Activity\Application\ActivityAccess;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class DefaultRealtimeChannelAuthorizer implements RealtimeChannelAuthorizerInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        private ActivityAccess $activities,
    ) {}

    public function canSubscribe(string $accountId, string $personId, string $organizationId, string $channel): bool
    {
        if (!$this->organizations->activeMember($personId, $organizationId)) {
            return false;
        }
        if (!$this->permissions->hasPermission($accountId, 'realtime.connect')) {
            return false;
        }

        $parts = explode(':', $channel, 2);
        if (count($parts) !== 2) {
            return false;
        }
        [$prefix, $targetId] = $parts;
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $targetId) !== 1) {
            return false;
        }
        $targetId = strtolower($targetId);

        return match ($prefix) {
            'org' => strcasecmp($targetId, $organizationId) === 0,
            'user' => strcasecmp($targetId, $personId) === 0,
            'room' => $this->permissions->hasPermission($accountId, 'chat.use')
                && $this->isRoomMember($organizationId, $personId, $targetId),
            'assessment', 'activity' => $this->activities->canSubscribe($accountId, $organizationId, $personId, $targetId),
            default => false,
        };
    }

    private function isRoomMember(string $organizationId, string $personId, string $roomId): bool
    {
        $exists = $this->db->createCommand(
            'SELECT 1 FROM chat.active_members m
             JOIN chat.rooms r ON r.id = m.room_id AND r.organization_id = m.organization_id
             WHERE m.room_id = CAST(:room AS uuid)
               AND m.organization_id = CAST(:org AS uuid)
               AND m.person_id = CAST(:person AS uuid)
               AND m.left_at IS NULL',
            [':room' => $roomId, ':org' => $organizationId, ':person' => $personId],
        )->queryScalar();
        return $exists !== false;
    }
}
