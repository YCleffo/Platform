<?php

declare(strict_types=1);

namespace App\Chat\Infrastructure;

use App\Chat\Application\Calls\MediaProvider;
use App\Chat\Application\Calls\MediaUnavailable;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use SensitiveParameter;

/** LiveKit's RoomService and access grants are confined to this adapter. */
final readonly class LiveKitMediaProvider implements MediaProvider
{
    public function __construct(
        private ClientInterface $http,
        private string $origin,
        private string $key,
        #[SensitiveParameter]
        private string $secret,
    ) {
        if (!preg_match('~\Ahttps?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~D', $origin)
            || !preg_match('/\A[a-zA-Z0-9_-]{8,128}\z/D', $key)
            || !preg_match('/\A[^\s:]{32,512}\z/D', $secret)) {
            throw new \RuntimeException('Invalid LiveKit configuration.');
        }
    }

    public function open(string $callId, int $capacity): void
    {
        $name = $this->room($callId);
        $response = $this->request('CreateRoom', ['roomCreate' => true], [
            'name' => $name, 'max_participants' => $capacity, 'empty_timeout' => 60, 'departure_timeout' => 45,
        ]);
        if (($response['name'] ?? null) !== $name) {
            throw new MediaUnavailable();
        }
    }

    public function credentials(string $callId, string $mediaId, bool $canPublishCamera): array
    {
        return [
            'provider' => 'livekit',
            'endpoint' => '/livekit',
            'token' => $this->token([
                'roomJoin' => true,
                'room' => $this->room($callId),
                'canPublish' => true,
                'canSubscribe' => true,
                'canPublishData' => false,
                'canUpdateOwnMetadata' => false,
                'canPublishSources' => [
                    'microphone',
                    ...($canPublishCamera ? ['camera'] : []),
                    'screen_share',
                    'screen_share_audio',
                ],
            ], $mediaId),
        ];
    }

    public function participants(string $callId): array
    {
        $room = $this->room($callId);
        $result = $this->request('ListParticipants', ['roomAdmin' => true, 'room' => $room], ['room' => $room], true);
        $participants = $result['participants'] ?? [];
        if (!is_array($participants) || !array_is_list($participants)) {
            throw new MediaUnavailable();
        }
        $ids = [];
        foreach ($participants as $participant) {
            if (!is_array($participant) || !is_string($participant['identity'] ?? null)) {
                throw new MediaUnavailable();
            }
            $ids[] = (string) $participant['identity'];
        }
        return $ids;
    }

    public function remove(string $callId, string $mediaId): void
    {
        $room = $this->room($callId);
        $this->request('RemoveParticipant', ['roomAdmin' => true, 'room' => $room], [
            'room' => $room, 'identity' => $mediaId, 'revoke_token_ts' => time(),
        ], true);
    }

    public function close(string $callId): void
    {
        $this->request('DeleteRoom', ['roomCreate' => true], ['room' => $this->room($callId)], true);
    }

    private function room(string $callId): string
    {
        return 'call-' . $callId;
    }

    /** @param array<string, mixed> $grant */
    private function token(array $grant, ?string $subject = null): string
    {
        $now = time();
        $claims = ['iss' => $this->key, 'nbf' => $now - 2, 'exp' => $now + 45, 'video' => $grant];
        if ($subject !== null) {
            $claims['sub'] = $subject;
        }
        $payload = self::base64Url('{"alg":"HS256","typ":"JWT"}') . '.' . self::base64Url(json_encode($claims, JSON_THROW_ON_ERROR));
        return $payload . '.' . self::base64Url(hash_hmac('sha256', $payload, $this->secret, true));
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @param array<string, mixed> $grant
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function request(string $action, array $grant, array $data, bool $missingIsEmpty = false): array
    {
        try {
            $response = $this->http->request('POST', $this->origin . '/twirp/livekit.RoomService/' . $action, [
                'headers' => ['Authorization' => 'Bearer ' . $this->token($grant)],
                'json' => $data,
                'allow_redirects' => false,
                'http_errors' => false,
                'connect_timeout' => 1.0,
                'timeout' => 3.0,
            ]);
            $status = $response->getStatusCode();
            $body = json_decode((string) $response->getBody(), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($body) || array_is_list($body) && $body !== []) {
                throw new MediaUnavailable();
            }
            /** @var array<string,mixed> $body */
            if ($missingIsEmpty && $status === 404 && ($body['code'] ?? null) === 'not_found') {
                return [];
            }
            if ($status !== 200) {
                throw new MediaUnavailable();
            }
            return $body;
        } catch (GuzzleException|JsonException) {
            throw new MediaUnavailable();
        }
    }
}
