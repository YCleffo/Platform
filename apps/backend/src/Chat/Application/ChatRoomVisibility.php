<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Api\Shared\Uuid;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Organization\Application\OrganizationMembershipProjection;
use App\Core\Organization\Application\OrganizationRepository;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Intersect Chat membership with the actual Core account and current domain rights before paging or delivery.
 */
final readonly class ChatRoomVisibility
{
    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
        private ChatContextPolicyInterface $policy,
        private ModuleRepository $modules,
    ) {}

    public function enabled(): bool
    {
        return $this->modules->findByCode('chat')?->enabled === true;
    }

    public function hasOtherOwner(string $organizationId, string $roomId, string $personId): bool
    {
        $owners = $this->db->createCommand(
            "SELECT person_id::text FROM chat.active_members WHERE organization_id = CAST(:org AS uuid)
               AND room_id = CAST(:room AS uuid) AND person_id <> CAST(:person AS uuid) AND role = 'owner'",
            [':org' => $organizationId, ':room' => $roomId, ':person' => $personId],
        )->queryColumn();
        return $owners !== [] && array_intersect(
            $owners,
            array_keys($this->participants($organizationId, $roomId, ['chat.use'])),
        ) !== [];
    }

    /**
     * Whether anyone else still belongs to the room. A suspended organization or a temporary processing block
     * hides the room from its members but does not take it away, unlike leaving the organization.
     */
    public function hasOtherMembers(string $organizationId, string $roomId, string $personId): bool
    {
        $members = OrganizationMembershipProjection::active($organizationId);
        return $this->db->createCommand(
            "SELECT EXISTS (SELECT 1 FROM chat.members m JOIN ({$members->sql}) o
                 ON o.organization_id = m.organization_id AND o.person_id = m.person_id
               WHERE m.organization_id = CAST(:org AS uuid) AND m.room_id = CAST(:room AS uuid)
                 AND m.person_id <> CAST(:person AS uuid) AND m.left_at IS NULL)",
            [...$members->params, ':org' => $organizationId, ':room' => $roomId, ':person' => $personId],
        )->queryScalar() === true;
    }

    /** @param list<string> $organizations */
    public function roomList(string $account, string $person, array $organizations): string
    {
        return '{' . implode(',', $this->visibleIds($account, $person, $organizations)) . '}';
    }

    /**
     * @param list<string> $organizations
     * @return list<string>
     */
    public function visibleIds(string $account, string $person, array $organizations): array
    {
        $rooms = [];
        foreach ($this->eligible($organizations, $person, null)['accounts'] as $room => $members) {
            if (in_array($account, $members[$person] ?? [], true)) {
                $rooms[] = $room;
            }
        }
        return $rooms;
    }

    public function allows(string $account, string $person, string $organization, string $room): bool
    {
        $allowed = $this->eligible([$organization], $person, $room)['accounts'];
        return in_array($account, $allowed[$room][$person] ?? [], true);
    }

    /**
     * @param list<string> $permissions
     * @return list<string>
     */
    public function otherParticipants(string $organization, string $room, string $actor, array $permissions): array
    {
        $participants = $this->participants($organization, $room, $permissions);
        if (!isset($participants[$actor])) {
            return [];
        }
        unset($participants[$actor]);
        return array_keys($participants);
    }

    /**
     * @param list<string> $permissions
     * @return array<string,list<string>> Eligible accounts by person.
     */
    public function participants(string $organization, string $room, array $permissions = [], ?string $message = null): array
    {
        return $this->eligible([$organization], null, $room, $permissions, $message)['accounts'][$room] ?? [];
    }

    /** @return array<string,array{name:string,accounts:list<string>}> */
    public function callParticipants(string $organization, string $room): array
    {
        $scope = $this->eligible([$organization], null, $room, ['realtime.connect'], requireWrite: true);
        $participants = [];
        foreach ($scope['accounts'][$room] ?? [] as $person => $accounts) {
            $participants[$person] = ['name' => $scope['names'][$person], 'accounts' => $accounts];
        }
        return $participants;
    }

    // An organization membership may become active again after the room was closed.
    // Personal archiving (m.archived_at) does not revoke access.
    private const OPEN_ROOM = 'JOIN chat.rooms r ON r.organization_id=m.organization_id AND r.id=m.room_id AND r.archived_at IS NULL';

    private const MESSAGE_VISIBLE = 'msg.deleted_at IS NULL AND NOT EXISTS (
        SELECT 1 FROM chat.message_deletions d WHERE d.message_id=msg.id AND d.person_id=m.person_id
    )';

    /**
     * Read-only projection for set operations after the caller has restricted the room list.
     * Keep message text and domain tables private to Chat.
     */
    public const MESSAGE_RECIPIENTS = 'SELECT m.organization_id, m.room_id, m.person_id, msg.id AS message_id, msg.created_at
        FROM chat.visible_messages msg
        JOIN chat.active_members m ON m.room_id=msg.room_id AND m.organization_id=msg.organization_id
        ' . self::OPEN_ROOM . ' WHERE ' . self::MESSAGE_VISIBLE;

    public function recipientDataAvailable(): bool
    {
        return $this->db->createCommand(
            "SELECT to_regclass('chat.active_members') IS NOT NULL
                AND to_regclass('chat.visible_messages') IS NOT NULL
                AND to_regclass('chat.message_deletions') IS NOT NULL",
        )->queryScalar() === true;
    }

    /**
     * Filter a replay batch in a room that has already passed the subscription check.
     * @param list<string> $ids
     * @return list<string>
     */
    public function visibleMessageIds(string $organization, string $person, string $room, array $ids): array
    {
        $ids = array_values(array_filter($ids, Uuid::isValid(...)));
        if ($ids === [] || !Uuid::isValid($room)) {
            return [];
        }
        /** @var list<string> $visible */
        $visible = $this->db->createCommand(
            'SELECT message_id::text FROM (' . self::MESSAGE_RECIPIENTS . ') recipients
             WHERE organization_id=CAST(:org AS uuid) AND room_id=CAST(:room AS uuid)
               AND person_id=CAST(:person AS uuid)
               AND message_id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)',
            [
                ':org' => $organization, ':room' => $room, ':person' => $person,
                ':ids' => json_encode($ids, JSON_THROW_ON_ERROR),
            ],
        )->queryColumn();
        return $visible;
    }

    /**
     * @param list<string>|string|null $room
     * @return list<array{room:string,person:string,name:string,matched:bool}>
     */
    public function directory(string $account, string $person, string $organization, array|string|null $room = null, ?string $pattern = null): array
    {
        $scope = $this->eligible([$organization], $person, $room, includePeers: true);
        $matches = $pattern === null ? [] : $this->organizations->grantedMembers(
            $organization,
            ['chat.use'],
            array_keys($scope['names']),
            namePattern: $pattern,
        );
        $directory = [];
        foreach ($scope['accounts'] as $id => $participants) {
            if (!in_array($account, $participants[$person] ?? [], true)) {
                continue;
            }
            foreach (array_keys($participants) as $participant) {
                $directory[] = [
                    'room' => $id,
                    'person' => $participant,
                    'name' => $scope['names'][$participant],
                    'matched' => isset($matches[$participant]),
                ];
            }
        }
        return $directory;
    }

    /**
     * @param list<string> $organizations
     * @param list<string> $permissions
     * @param list<string>|string|null $room
     * @return array{accounts:array<string,array<string,list<string>>>,names:array<string,string>}
     */
    private function eligible(
        array $organizations,
        ?string $person,
        array|string|null $room,
        array $permissions = [],
        ?string $message = null,
        bool $includePeers = false,
        bool $requireWrite = false,
    ): array {
        $available = $this->modules->accountFilter('chat');
        if ($organizations === [] || $person === '' || $available === null) {
            return ['accounts' => [], 'names' => []];
        }
        $sql = 'SELECT r.organization_id::text AS org, r.id::text AS room, m.person_id::text AS person,
                   r.context_type AS kind, r.context_id::text AS resource
            FROM chat.active_members m
            ' . self::OPEN_ROOM . '
            WHERE m.organization_id IN (SELECT jsonb_array_elements_text(CAST(:organizations AS jsonb))::uuid)';
        $params = [':organizations' => json_encode($organizations, JSON_THROW_ON_ERROR)];
        if ($requireWrite) {
            $sql .= ' AND m.can_write';
        }
        if ($person !== null) {
            $sql .= $includePeers
                ? ' AND EXISTS (SELECT 1 FROM chat.active_members own
                       WHERE own.organization_id=m.organization_id AND own.room_id=m.room_id AND own.person_id=CAST(:person AS uuid))'
                : ' AND m.person_id=CAST(:person AS uuid)';
            $params[':person'] = $person;
        }
        if (is_array($room)) {
            $sql .= ' AND m.room_id IN (SELECT jsonb_array_elements_text(CAST(:rooms AS jsonb))::uuid)';
            $params[':rooms'] = json_encode($room, JSON_THROW_ON_ERROR);
        } elseif ($room !== null) {
            $sql .= ' AND m.room_id=CAST(:room AS uuid)';
            $params[':room'] = $room;
        }
        if ($message !== null) {
            $sql .= ' AND EXISTS (
                SELECT 1 FROM chat.visible_messages msg
                WHERE msg.id=CAST(:message AS uuid) AND msg.organization_id=m.organization_id AND msg.room_id=m.room_id
                AND ' . self::MESSAGE_VISIBLE . '
            )';
            $params[':message'] = $message;
        }
        $byOrganization = [];
        /** @var array{org:string,room:string,person:string,kind:?string,resource:?string} $row */
        foreach ($this->db->createCommand($sql, $params)->queryAll() as $row) {
            $byOrganization[$row['org']][] = $row;
        }

        $allowed = [];
        $names = [];
        foreach ($byOrganization as $organization => $rows) {
            $people = array_values(array_unique(array_column($rows, 'person')));
            $directory = $this->organizations->grantedMembers($organization, ['chat.use', ...$permissions], $people);
            foreach ($directory as $id => $member) {
                $accounts = array_values(array_filter($member['accountIds'], static fn(string $account): bool => $available($account, $organization)));
                if ($accounts === []) {
                    unset($directory[$id]);
                } else {
                    $directory[$id]['accountIds'] = $accounts;
                }
            }
            $members = [];
            foreach ($rows as $item) {
                if (isset($directory[$item['person']])) {
                    $names[$item['person']] = $directory[$item['person']]['name'];
                    $members[] = [
                        'room' => $item['room'], 'person' => $item['person'],
                        'kind' => $item['kind'], 'resource' => $item['resource'],
                        'accounts' => $directory[$item['person']]['accountIds'],
                    ];
                }
            }
            $allowed += $this->policy->roomAccounts($organization, $members);
        }
        return ['accounts' => $allowed, 'names' => $names];
    }
}
