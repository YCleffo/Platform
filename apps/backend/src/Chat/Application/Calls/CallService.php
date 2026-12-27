<?php

declare(strict_types=1);

namespace App\Chat\Application\Calls;

use App\Chat\Application\ChatAccess;
use App\Chat\Application\ChatAfterCommit;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Auth\Application\AuthenticationService;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeEvent;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Closure;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * @psalm-import-type CallRow from CallStore
 * @psalm-type Directory = array<string,array{name:string,accounts:list<string>}>
 * @psalm-type Change = array{call:CallRow,events:list<RealtimeEvent>}
 */
final readonly class CallService
{
    private const MAX_PARTICIPANTS = 24;

    public function __construct(
        private ConnectionInterface $db,
        private CallStore $store,
        private ChatAccess $access,
        private AuthenticationService $auth,
        private RealtimeService $realtime,
        private NotificationsService $notifications,
        private ChatAfterCommit $afterCommit,
        private ?MediaProvider $media,
        private \App\Core\Settings\Application\OptionalFeatureAccess $features,
    ) {}

    public function enabled(): bool
    {
        return $this->media !== null;
    }

    private function allows(AuthenticatedIdentity $identity, string $org, string $kind): bool
    {
        return $this->enabled() && $this->features->allows('chat.calls', $org, $identity->accountId)
            && $this->features->allows('chat.calls.' . $kind, $org, $identity->accountId);
    }

    private function assertAvailable(AuthenticatedIdentity $identity, string $org, string $kind): void
    {
        if (!$this->allows($identity, $org, $kind)) {
            throw new HttpError(404, 'calls_disabled');
        }
    }

    /**
     * @param array<string,mixed> $context
     * @return array{enabled:bool,items:list<array<string,mixed>>}
     */
    public function list(AuthenticatedIdentity $identity, string $org, array $context = []): array
    {
        $person = $this->authorize($identity, $org);
        $items = [];
        $enabled = $this->allows($identity, $org, 'audio') || $this->allows($identity, $org, 'video');
        if ($enabled) {
            foreach ($this->store->currentIds($org, $person) as $id) {
                $call = null;
                try {
                    $call = $this->get($identity, $org, $id, $context);
                } catch (HttpError $e) {
                    if ($e->status !== 404) {
                        throw $e;
                    }
                    continue;
                }
                if ($call !== null && $call['state'] !== 'ended' && ($call['state'] !== 'ringing' || !$call['expired'])) {
                    $items[] = $call;
                }
            }
        }
        return ['enabled' => $enabled, 'items' => $items];
    }

    /**
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public function get(AuthenticatedIdentity $identity, string $org, string $id, array $context = []): array
    {
        $person = $this->authorize($identity, $org);
        $call = $this->load($org, $id);
        $this->assertAvailable($identity, $org, $call['kind']);
        $directory = $this->directory($identity, $person, $call, $context);
        return $this->snapshot($call, $person, $directory);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function start(AuthenticatedIdentity $identity, string $org, string $room, array $input): array
    {
        $person = $this->authorize($identity, $org);
        $media = $this->provider();
        $room = RealtimeService::assertUuid($room, 'roomId');
        $key = $this->uuid($input, 'clientKey');
        $kind = $input['kind'] ?? null;
        if (!in_array($kind, ['audio', 'video'], true)) {
            throw new HttpError(422, 'invalid_call_kind');
        }
        $this->assertAvailable($identity, $org, $kind);
        /** @var CallRow $call */
        $call = $this->db->transaction(function () use ($identity, $org, $room, $person, $key, $kind, $input): array {
            $r = $this->store->lockRoom($org, $room);
            $this->access->assertContext($r, $input);
            $member = $this->access->assertRoomMember($identity, $org, $room);
            if (!$member['canWrite']) {
                throw new HttpError(403, 'access_denied');
            }
            $directory = $this->access->visibility->callParticipants($org, $room);
            $group = $r['room_type'] !== 'direct' && $r['contextType'] !== 'student';
            if (!in_array($identity->accountId, $directory[$person]['accounts'] ?? [], true)
                || count($directory) < 2 || (!$group && count($directory) !== 2)) {
                throw new HttpError(409, 'call_no_recipients');
            }
            if (count($directory) > self::MAX_PARTICIPANTS) {
                throw new HttpError(409, 'call_too_large');
            }
            $id = $this->store->reserve($org, $room, $person, $key, $kind, $group, array_keys($directory));
            $call = $this->load($org, $id);
            if ($call['state'] === 'opening' && $call['members'][$person]['status'] === 'invited') {
                $this->store->join($id, $person, $identity, $key);
                $call = $this->load($org, $id);
            }
            $this->assertClaim($call, $person, $identity, $key);
            return $call;
        });

        if ($call['state'] === 'opening') {
            try {
                $media->open($call['id'], count($call['members']));
            } catch (MediaUnavailable) {
                $this->completeOpening($call, false);
                throw new HttpError(503, 'call_media_unavailable');
            }
            $this->completeOpening($call, true);
        }
        return $this->ticket($identity, $org, $call['id'], $key, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function join(AuthenticatedIdentity $identity, string $org, string $id, array $input): array
    {
        $person = $this->authorize($identity, $org);
        $this->provider();
        $key = $this->uuid($input, 'clientKey');
        $this->change(function () use ($identity, $org, $id, $person, $key, $input): array {
            $call = $this->load($org, $id, true);
            $directory = $this->directory($identity, $person, $call, $input);
            $this->assertAvailable($identity, $org, $call['kind']);
            $member = $call['members'][$person];
            if ($call['state'] === 'ended' || ($call['state'] === 'ringing' && $call['expired'])) {
                throw new HttpError(409, 'call_ended');
            }
            if ($member['status'] === 'joined') {
                $this->assertClaim($call, $person, $identity, $key);
                return ['call' => $call, 'events' => []];
            }
            if ($member['status'] !== 'invited' && (!$call['group_call'] || $call['state'] !== 'active')) {
                throw new HttpError(409, 'call_not_invited');
            }
            if ($member['status'] === 'left' && ($member['revoked_at'] === null
                || $member['client_key'] === $key || $member['media_id'] !== ($input['previousMediaId'] ?? null))) {
                throw new HttpError(409, 'call_claim_conflict');
            }
            $this->store->join($call['id'], $person, $identity, $key);
            return $this->advance($call, $directory, 'active');
        });
        return $this->ticket($identity, $org, $id, $key, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function respond(AuthenticatedIdentity $identity, string $org, string $id, string $action, array $input): array
    {
        $person = $this->authorize($identity, $org);
        $this->provider();
        $call = $this->change(function () use ($identity, $org, $id, $person, $action, $input): array {
            $call = $this->load($org, $id, true);
            $directory = $this->directory($identity, $person, $call, $input);
            $member = $call['members'][$person];
            if ($call['state'] === 'ended') {
                return ['call' => $call, 'events' => []];
            }
            if ($action === 'decline') {
                if ($member['status'] === 'declined') {
                    return ['call' => $call, 'events' => []];
                }
                if ($member['status'] !== 'invited') {
                    throw new HttpError(409, 'call_not_invited');
                }
                $this->store->leave($call['id'], $person, 'declined');
                $call['members'][$person]['status'] = 'declined';
                return $this->afterDeparture($call, $directory, 'declined');
            }
            if ($action === 'leave' && $member['media_id'] !== $this->uuid($input, 'mediaId')) {
                throw new HttpError(409, 'call_claim_conflict');
            }
            if ($action === 'leave' && $member['status'] === 'left') {
                return ['call' => $call, 'events' => []];
            }
            if ($member['status'] !== 'joined' || $member['account_id'] !== $identity->accountId
                || $member['session_id'] !== $identity->sessionId) {
                throw new HttpError(403, 'access_denied');
            }
            if ($action === 'end') {
                if (!$this->canEnd($call, $person)) {
                    throw new HttpError(403, 'access_denied');
                }
                return $this->advance($call, $directory, 'ended', $call['state'] === 'ringing' ? 'cancelled' : 'hangup');
            }
            if ($action !== 'leave') {
                throw new HttpError(422, 'invalid_call_action');
            }
            $this->store->leave($call['id'], $person, 'left');
            $call['members'][$person]['status'] = 'left';
            return $this->afterDeparture($call, $directory, $call['state'] === 'ringing' ? 'cancelled' : 'hangup');
        });
        $this->release($call);
        return $this->get($identity, $org, $id, $input);
    }

    /** Reconcile media presence and long-lived access even when a client disappears without hanging up. */
    public function processDue(int $limit): int
    {
        $media = $this->provider();
        $erased = $this->store->claimErased($limit);
        foreach ($erased as $id) {
            try {
                $media->close($id);
                $this->store->forgetErased($id);
            } catch (MediaUnavailable) {
                // Preserve the opaque ID until the next successful provider response.
            }
        }
        $ids = $this->store->claimDue($limit);
        foreach ($ids as $id) {
            $before = $this->store->load($id);
            if ($before === null) {
                continue;
            }
            if ($before['state'] === 'ended') {
                $this->release($before);
                continue;
            }
            if ($before['state'] === 'opening') {
                if ($before['expired']) {
                    $this->completeOpening($before, false);
                }
                continue;
            }
            try {
                $connected = $media->participants($id);
            } catch (MediaUnavailable) {
                // A failed observation is not a departure. The last confirmed presence has a finite lease.
                $connected = [];
            }
            $call = $this->change(function () use ($before, $connected): array {
                $call = $this->store->load($before['id'], $before['organization_id'], true);
                if ($call === null || $before['revision'] !== $call['revision']) {
                    $call ??= $before;
                    return ['call' => $call, 'events' => []];
                }
                return $this->reconcile($call, $connected);
            });
            $this->release($call, $connected);
        }
        return count($ids) + count($erased);
    }

    /**
     * @param CallRow $call
     * @param list<string> $connected
     * @return Change
     */
    private function reconcile(array $call, array $connected): array
    {
        $directory = $this->access->visibility->callParticipants($call['organization_id'], $call['room_id']);
        $this->store->seen($call['id'], $connected);
        $reason = null;
        $missed = [];
        foreach ($call['members'] as $person => $member) {
            if ($member['status'] === 'invited') {
                if (isset($directory[$person]) && !$call['expired']) {
                    continue;
                }
                if (isset($directory[$person])) {
                    $missed[] = $person;
                    $reason ??= 'timeout';
                } else {
                    $reason = 'access_revoked';
                }
                $this->store->leave($call['id'], $person, 'missed');
                $call['members'][$person]['status'] = 'missed';
                continue;
            }
            if ($member['status'] !== 'joined') {
                continue;
            }
            $allowed = in_array($member['account_id'], $directory[$person]['accounts'] ?? [], true)
                && $this->auth->sessionIsActiveFor($member['account_id'], $person, (string) $member['session_id']);
            if ($allowed && (!$member['stale'] || in_array($member['media_id'], $connected, true))) {
                continue;
            }
            $reason = $allowed ? 'disconnected' : 'access_revoked';
            $this->store->leave($call['id'], $person, 'left');
            $call['members'][$person]['status'] = 'left';
        }
        if ($reason === null) {
            return ['call' => $call, 'events' => []];
        }
        return $this->afterDeparture($call, $directory, $reason, $missed);
    }

    /**
     * @param CallRow $call
     * @param Directory $directory
     * @param list<string> $missed
     * @return Change
     */
    private function afterDeparture(array $call, array $directory, string $reason, array $missed = []): array
    {
        $counts = array_count_values(array_column($call['members'], 'status'));
        $joined = $counts['joined'] ?? 0;
        $invited = $counts['invited'] ?? 0;
        if ($joined === 0 || ($joined === 1 && $invited === 0)) {
            return $this->advance($call, $directory, 'ended', $reason, $missed);
        }
        return $this->advance($call, $directory, $call['state'], missed: $missed);
    }

    /** @param CallRow $opening */
    private function completeOpening(array $opening, bool $ready): void
    {
        $call = $this->change(function () use ($opening, $ready): array {
            $call = $this->load($opening['organization_id'], $opening['id'], true);
            if ($call['state'] !== 'opening') {
                return ['call' => $call, 'events' => []];
            }
            $directory = $this->access->visibility->callParticipants($call['organization_id'], $call['room_id']);
            if ($call['initiator_id'] === null) {
                throw new \DomainException('An opening call requires its initiator.');
            }
            $initiator = $call['members'][$call['initiator_id']];
            $allowed = in_array($initiator['account_id'], $directory[$call['initiator_id']]['accounts'] ?? [], true)
                && $this->auth->sessionIsActiveFor($initiator['account_id'], $call['initiator_id'], (string) $initiator['session_id']);
            if (!$ready || !$allowed || $call['expired']) {
                $this->store->advance($call['id'], 'ended', $allowed ? 'unavailable' : 'access_revoked');
                return ['call' => $this->load($call['organization_id'], $call['id']), 'events' => []];
            }
            return $this->advance($call, $directory, 'ringing');
        });
        if ($call['state'] === 'ended') {
            $this->release($call);
        }
    }

    /**
     * @param Closure():Change $operation
     * @return CallRow
     */
    private function change(Closure $operation): array
    {
        /** @var Change $result */
        $result = $this->db->transaction($operation);
        $this->afterCommit->push($result['events']);
        return $result['call'];
    }

    /**
     * @param CallRow $call
     * @param Directory $directory
     * @param list<string> $missed
     * @return Change
     */
    private function advance(array $call, array $directory, string $state, ?string $reason = null, array $missed = []): array
    {
        $this->store->advance($call['id'], $state, $reason);
        $updated = $this->load($call['organization_id'], $call['id']);
        $specs = [];
        $recipients = [];
        foreach ($call['members'] as $person => $member) {
            if (!isset($directory[$person])) {
                continue;
            }
            $specs[] = [
                'organizationId' => $call['organization_id'],
                'channel' => 'user:' . $person,
                'eventType' => 'chat.call.updated',
                'payload' => ['callId' => $call['id'], 'roomId' => $call['room_id'], 'revision' => $updated['revision']],
                'targetPersonIds' => [$person],
                'aggregateType' => 'chat_call',
                'aggregateId' => $call['id'],
            ];
            $unanswered = $member['status'] === 'invited' && in_array($reason, ['cancelled', 'hangup'], true);
            if (!$member['muted'] && ($unanswered || in_array($person, $missed, true))) {
                $recipients[] = $person;
            }
        }
        $events = $this->realtime->publishBatch($specs);
        if ($recipients !== []) {
            $room = $call['room_id'];
            $name = $directory[$call['initiator_id'] ?? '']['name'] ?? '';
            $notifications = $this->notifications->notifyBatch(
                organizationId: $call['organization_id'],
                personIds: $recipients,
                request: new NotificationRequest(
                    category: 'message',
                    kind: 'chat_call_missed',
                    title: $call['title'] ?: $name,
                    body: $name,
                    roomId: $room,
                    resourceType: 'chat_room',
                    resourceId: $room,
                    resourcePath: '/chat/' . $room,
                    payload: ['roomId' => $room, 'callId' => $call['id'], 'kind' => $call['kind']],
                    eventKey: 'chat:call:' . $call['id'],
                    groupKey: 'message:' . $room,
                ),
            );
            array_push($events, ...$notifications);
        }
        return ['call' => $updated, 'events' => $events];
    }

    /**
     * @param CallRow $call
     * @param list<string> $connected
     */
    private function release(array $call, array $connected = []): void
    {
        $media = $this->provider();
        try {
            if ($call['state'] === 'ended') {
                if ($call['media_closed_at'] === null) {
                    $media->close($call['id']);
                    $this->store->closed($call['id']);
                }
                return;
            }
            foreach ($call['members'] as $member) {
                $id = $member['media_id'];
                if ($id === null) {
                    continue;
                }
                if ($member['status'] === 'left' && $member['revoked_at'] === null) {
                    $media->remove($call['id'], $id);
                    $this->store->revoked($call['id'], $id);
                }
                $connected = array_diff($connected, [$id]);
            }
            foreach ($connected as $unexpected) {
                $media->remove($call['id'], $unexpected);
            }
        } catch (MediaUnavailable) {
            // The durable due queue retries unconfirmed cleanup after a crash or provider outage.
        }
    }

    /**
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function ticket(AuthenticatedIdentity $identity, string $org, string $id, string $key, array $context): array
    {
        $person = $this->authorize($identity, $org);
        return $this->db->transaction(function () use ($identity, $person, $org, $id, $key, $context): array {
            $call = $this->load($org, $id, true);
            $directory = $this->directory($identity, $person, $call, $context);
            $this->assertAvailable($identity, $org, $call['kind']);
            $this->assertClaim($call, $person, $identity, $key);
            if ($call['state'] === 'opening' || ($call['state'] === 'ringing' && $call['expired'])) {
                throw new HttpError(409, 'call_not_ready');
            }
            return [
                'call' => $this->snapshot($call, $person, $directory),
                'media' => $this->provider()->credentials(
                    $call['id'],
                    (string) $call['members'][$person]['media_id'],
                    canPublishCamera: $call['kind'] === 'video' || $this->allows($identity, $org, 'video'),
                ),
            ];
        });
    }

    private function provider(): MediaProvider
    {
        return $this->media ?? throw new HttpError(404, 'calls_disabled');
    }

    private function authorize(AuthenticatedIdentity $identity, string $org): string
    {
        $person = $this->access->assertAccess($identity, $org, 'chat.use');
        $this->access->assertPermission($identity, 'realtime.connect');
        if (!$this->auth->sessionIsActiveFor($identity->accountId, $person, $identity->sessionId)) {
            throw new HttpError(403, 'access_denied');
        }
        return $person;
    }

    /** @return CallRow */
    private function load(string $org, string $id, bool $lock = false): array
    {
        return $this->store->load(RealtimeService::assertUuid($id, 'callId'), $org, $lock)
            ?? throw new HttpError(404, 'call_not_found');
    }

    /**
     * @param CallRow $call
     * @param array<string,mixed> $context
     * @return Directory
     */
    private function directory(AuthenticatedIdentity $identity, string $person, array $call, array $context): array
    {
        $this->access->assertContext($call, $context);
        $directory = $this->access->visibility->callParticipants($call['organization_id'], $call['room_id']);
        if (!isset($call['members'][$person]) || !in_array($identity->accountId, $directory[$person]['accounts'] ?? [], true)
            || ($call['state'] === 'opening' && $call['initiator_id'] !== $person)) {
            throw new HttpError(404, 'call_not_found');
        }
        return $directory;
    }

    /** @param CallRow $call */
    private function assertClaim(array $call, string $person, AuthenticatedIdentity $identity, string $key): void
    {
        if ($call['state'] === 'ended') {
            throw new HttpError(409, 'call_ended');
        }
        $member = $call['members'][$person];
        if ($member['status'] !== 'joined' || $member['account_id'] !== $identity->accountId
            || $member['session_id'] !== $identity->sessionId || $member['client_key'] !== $key) {
            throw new HttpError(409, 'call_claim_conflict');
        }
    }

    /** @param CallRow $call */
    private function canEnd(array $call, string $person): bool
    {
        $member = $call['members'][$person];
        return $member['status'] === 'joined' && ($call['initiator_id'] === $person
            || in_array($member['role'], ['owner', 'admin', 'moderator'], true));
    }

    /**
     * @param CallRow $call
     * @param Directory $directory
     * @return array<string,mixed>
     */
    private function snapshot(array $call, string $person, array $directory): array
    {
        $participants = [];
        foreach ($call['members'] as $id => $member) {
            if (!isset($directory[$id])) {
                continue;
            }
            $participants[] = [
                'personId' => $id,
                'name' => $directory[$id]['name'],
                'status' => $member['status'],
                'mediaId' => $member['status'] === 'joined' || $id === $person ? $member['media_id'] : null,
            ];
        }
        $self = $call['members'][$person];
        return [
            'id' => $call['id'],
            'roomId' => $call['room_id'],
            'roomTitle' => $call['title'],
            'contextType' => $call['contextType'],
            'contextId' => $call['contextId'],
            'kind' => $call['kind'],
            'group' => $call['group_call'],
            'state' => $call['state'],
            'revision' => $call['revision'],
            'initiatorId' => isset($directory[$call['initiator_id'] ?? '']) ? $call['initiator_id'] : null,
            'createdAt' => $call['created_at'],
            'ringUntil' => $call['ring_until'],
            'expired' => $call['expired'],
            'connectedAt' => $call['connected_at'],
            'endedAt' => $call['ended_at'],
            'endReason' => $call['end_reason'],
            'myStatus' => $self['status'],
            'muted' => $self['muted'],
            'canEnd' => $this->canEnd($call, $person),
            'participants' => $participants,
        ];
    }

    /** @param array<string,mixed> $input */
    private function uuid(array $input, string $field): string
    {
        $value = $input[$field] ?? null;
        return RealtimeService::assertUuid(is_string($value) ? $value : '', $field);
    }
}
