<?php

declare(strict_types=1);

namespace App\Chat\Application\Calls;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Chat owns call state. Room mutations and call transitions take the same room lock.
 * Media requests run outside the transaction and are recoverable from the due queue.
 *
 * @psalm-type Member = array{
 *     person_id:string, status:string, role:string, muted:bool, account_id:?string, session_id:?string,
 *     client_key:?string, media_id:?string, stale:bool, revoked_at:?string
 * }
 * @psalm-type CallRow = array{
 *     id:string, organization_id:string, room_id:string, initiator_id:?string, client_key:?string,
 *     kind:string, group_call:bool, state:string, revision:int, title:?string, contextType:?string,
 *     contextId:?string, created_at:string, ring_until:string, connected_at:?string, ended_at:?string,
 *     end_reason:?string, media_closed_at:?string, expired:bool, members:array<string,Member>
 * }
 */
final readonly class CallStore
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return list<string> */
    public function currentIds(string $org, string $person): array
    {
        /** @var list<string> $ids */
        $ids = $this->db->createCommand(
            "SELECT c.id::text FROM chat.calls c JOIN chat.call_members m ON m.call_id = c.id
             WHERE c.organization_id = :org AND m.person_id = :person AND c.state IN ('ringing', 'active')
               AND (m.status IN ('joined', 'invited') OR (c.group_call AND c.state = 'active'))
             ORDER BY c.created_at DESC, c.id",
            [':org' => $org, ':person' => $person],
        )->queryColumn();
        return $ids;
    }

    /** @return array{room_type:string,contextType:?string,contextId:?string} */
    public function lockRoom(string $org, string $room): array
    {
        /** @var array{room_type:string,contextType:?string,contextId:?string}|false $row */
        $row = $this->db->createCommand(
            'SELECT room_type, context_type AS "contextType", context_id::text AS "contextId"
             FROM chat.rooms WHERE id = :room AND organization_id = :org FOR UPDATE',
            [':org' => $org, ':room' => $room],
        )->queryOne();
        if (!is_array($row)) {
            throw new HttpError(404, 'room_not_found');
        }
        return $row;
    }

    /** @return CallRow|null */
    public function load(string $id, ?string $org = null, bool $lock = false): ?array
    {
        $params = [':id' => $id];
        $filter = 'c.id = :id';
        if ($org !== null) {
            $filter .= ' AND c.organization_id = :org';
            $params[':org'] = $org;
        }
        if ($lock) {
            $room = $this->db->createCommand(
                'SELECT r.id FROM chat.rooms r JOIN chat.calls c ON c.room_id = r.id WHERE ' . $filter . ' FOR UPDATE OF r',
                $params,
            )->queryScalar();
            if ($room === null || $room === false) {
                return null;
            }
        }
        $row = $this->db->createCommand(
            "SELECT c.*, r.title, r.context_type AS \"contextType\", r.context_id::text AS \"contextId\",
                    c.ring_until <= clock_timestamp() AS expired,
                    (SELECT jsonb_agg(to_jsonb(member) ORDER BY member.since, member.person_id)::text
                     FROM (
                        SELECT m.person_id, m.status, rm.role, rm.joined_at AS since,
                               COALESCE(rm.muted_until > clock_timestamp(), false) AS muted,
                               m.account_id, m.session_id, m.client_key, m.media_id, m.revoked_at,
                               COALESCE(m.last_seen_at < clock_timestamp() - interval '40 seconds', false) AS stale
                        FROM chat.call_members m JOIN chat.members rm ON rm.room_id = m.room_id AND rm.person_id = m.person_id
                        WHERE m.call_id = c.id
                     ) member) AS roster
             FROM chat.calls c JOIN chat.rooms r ON r.id = c.room_id WHERE " . $filter,
            $params,
        )->queryOne();
        if (!is_array($row)) {
            return null;
        }
        $members = [];
        /** @var list<Member> $roster */
        $roster = json_decode((string) $row['roster'], true, flags: JSON_THROW_ON_ERROR);
        unset($row['roster']);
        foreach ($roster as $member) {
            $members[$member['person_id']] = $member;
        }
        $row['members'] = $members;
        /** @var CallRow $row */
        return $row;
    }

    /** @param list<string> $people */
    public function reserve(string $org, string $room, string $person, string $key, string $kind, bool $group, array $people): string
    {
        $existing = $this->db->createCommand(
            'SELECT id, kind FROM chat.calls WHERE room_id = :room AND initiator_id = :person AND client_key = :key',
            [':room' => $room, ':person' => $person, ':key' => $key],
        )->queryOne();
        if (is_array($existing)) {
            if ($existing['kind'] !== $kind) {
                throw new HttpError(409, 'call_key_conflict');
            }
            return (string) $existing['id'];
        }
        $id = $this->db->createCommand(
            "INSERT INTO chat.calls (organization_id, room_id, initiator_id, client_key, kind, group_call)
             VALUES (:org, :room, :person, :key, :kind, :group) ON CONFLICT DO NOTHING RETURNING id",
            [':org' => $org, ':room' => $room, ':person' => $person, ':key' => $key, ':kind' => $kind, ':group' => $group],
        )->queryScalar();
        if (!is_string($id)) {
            throw new HttpError(409, 'call_in_progress');
        }
        $this->db->createCommand(
            "INSERT INTO chat.call_members (call_id, room_id, person_id, status)
             SELECT :id, :room, person::uuid, 'invited' FROM jsonb_array_elements_text(CAST(:people AS jsonb)) person",
            [':id' => $id, ':room' => $room, ':people' => json_encode($people, JSON_THROW_ON_ERROR)],
        )->execute();
        return $id;
    }

    public function join(string $id, string $person, AuthenticatedIdentity $identity, string $key): void
    {
        // A person can answer two different rooms concurrently. Serialize only that person's claims.
        $this->db->createCommand('SELECT pg_advisory_xact_lock(hashtextextended(:person, 27))', [':person' => $person])->queryScalar();
        $busy = $this->db->createCommand(
            "SELECT 1 FROM chat.call_members WHERE person_id = :person AND status = 'joined'",
            [':person' => $person],
        )->queryScalar();
        if ($busy !== false && $busy !== null) {
            throw new HttpError(409, 'call_in_progress');
        }
        $this->db->createCommand(
            "UPDATE chat.call_members SET status = 'joined', account_id = :account, session_id = :session,
                    client_key = :key, media_id = uuidv7(), joined_at = clock_timestamp(), last_seen_at = clock_timestamp(),
                    left_at = NULL, revoked_at = NULL
             WHERE call_id = :id AND person_id = :person",
            [':id' => $id, ':person' => $person, ':account' => $identity->accountId, ':session' => $identity->sessionId, ':key' => $key],
        )->execute();
    }

    public function leave(string $id, string $person, string $status): void
    {
        $this->db->createCommand(
            'UPDATE chat.call_members SET status = :status, left_at = clock_timestamp()
             WHERE call_id = :id AND person_id = :person',
            [':id' => $id, ':person' => $person, ':status' => $status],
        )->execute();
    }

    /** @param list<string> $mediaIds */
    public function seen(string $id, array $mediaIds): void
    {
        if ($mediaIds !== []) {
            $this->db->createCommand(
                "UPDATE chat.call_members SET last_seen_at = clock_timestamp()
                 WHERE call_id = :id AND status = 'joined' AND media_id::text IN (
                    SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))
                 )",
                [':id' => $id, ':ids' => json_encode($mediaIds, JSON_THROW_ON_ERROR)],
            )->execute();
        }
    }

    public function advance(string $id, string $state, ?string $reason = null): void
    {
        if ($state === 'ended') {
            $this->db->createCommand(
                "UPDATE chat.call_members SET status = CASE WHEN status = 'joined' THEN 'left' ELSE 'missed' END,
                        left_at = clock_timestamp()
                 WHERE call_id = :id AND status IN ('joined', 'invited')",
                [':id' => $id],
            )->execute();
        }
        $this->db->createCommand(
            "UPDATE chat.calls SET state = CAST(:state AS text), revision = revision + 1,
                    ring_until = CASE WHEN state = 'opening' THEN clock_timestamp() + interval '45 seconds' ELSE ring_until END,
                    connected_at = CASE WHEN :state = 'active' THEN COALESCE(connected_at, clock_timestamp()) ELSE connected_at END,
                    ended_at = CASE WHEN :state = 'ended' THEN clock_timestamp() END,
                    end_reason = :reason, next_check_at = clock_timestamp()
             WHERE id = :id AND state <> 'ended'",
            [':id' => $id, ':state' => $state, ':reason' => $reason],
        )->execute();
    }

    /** @return list<string> */
    public function claimDue(int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->db->createCommand(
            "UPDATE chat.calls SET next_check_at = clock_timestamp() + interval '10 seconds'
             WHERE id IN (SELECT id FROM chat.calls WHERE media_closed_at IS NULL AND next_check_at <= clock_timestamp()
                          ORDER BY next_check_at, id LIMIT :limit FOR UPDATE SKIP LOCKED)
             RETURNING id::text",
            [':limit' => $limit],
        )->queryColumn();
        return $ids;
    }

    public function revoked(string $id, string $mediaId): void
    {
        $this->db->createCommand(
            "UPDATE chat.call_members SET revoked_at = clock_timestamp()
             WHERE call_id = :id AND media_id = :media AND status = 'left' AND revoked_at IS NULL",
            [':id' => $id, ':media' => $mediaId],
        )->execute();
    }

    /** @return list<string> */
    public function claimErased(int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->db->createCommand(
            "UPDATE chat.call_media_cleanup SET next_check_at = clock_timestamp() + interval '10 seconds'
             WHERE call_id IN (SELECT call_id FROM chat.call_media_cleanup WHERE next_check_at <= clock_timestamp()
                               ORDER BY next_check_at, call_id LIMIT :limit FOR UPDATE SKIP LOCKED)
             RETURNING call_id::text",
            [':limit' => $limit],
        )->queryColumn();
        return $ids;
    }

    public function forgetErased(string $id): void
    {
        $this->db->createCommand('DELETE FROM chat.call_media_cleanup WHERE call_id = :id', [':id' => $id])->execute();
    }

    public function closed(string $id): void
    {
        $this->db->createCommand(
            "UPDATE chat.calls SET media_closed_at = clock_timestamp()
             WHERE id = :id AND state = 'ended' AND media_closed_at IS NULL",
            [':id' => $id],
        )->execute();
    }
}
