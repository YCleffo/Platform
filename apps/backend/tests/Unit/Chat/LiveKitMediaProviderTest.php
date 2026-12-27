<?php

declare(strict_types=1);

namespace App\Tests\Unit\Chat;

use App\Chat\Application\Calls\MediaUnavailable;
use App\Chat\Infrastructure\LiveKitMediaProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LiveKitMediaProviderTest extends TestCase
{
    private const SECRET = 'synthetic-only-livekit-credential-32bytes';
    private const CALL = '01900000-0000-7000-abcd-000000000001';
    private const PARTICIPANT = '01900000-0000-7000-abcd-000000000002';

    private function provider(Response ...$responses): LiveKitMediaProvider
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($this->history));
        return new LiveKitMediaProvider(new Client(['handler' => $handler]), 'http://livekit:7880', 'calls_test', self::SECRET);
    }

    private array $history = [];

    private function claims(string $token): array
    {
        $parts = explode('.', $token);
        self::assertCount(3, $parts);
        foreach ($parts as $index => $part) {
            $parts[$index] = base64_decode(strtr($part, '-_', '+/'), true);
        }
        self::assertEquals(['typ' => 'JWT', 'alg' => 'HS256'], json_decode($parts[0], true, flags: JSON_THROW_ON_ERROR));
        $payload = substr($token, 0, strrpos($token, '.'));
        self::assertSame(hash_hmac('sha256', $payload, self::SECRET, true), $parts[2]);
        $claims = json_decode($parts[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('calls_test', $claims['iss']);
        self::assertLessThanOrEqual(45, $claims['exp'] - time());
        self::assertGreaterThan(time(), $claims['exp']);
        return $claims;
    }

    public function testParticipantCredentialHasOnlyMediaGrantsForOneRoom(): void
    {
        $provider = $this->provider();
        $media = $provider->credentials(self::CALL, self::PARTICIPANT, true);
        self::assertSame('/livekit', $media['endpoint']);
        self::assertSame('livekit', $media['provider']);
        $claims = $this->claims($media['token']);
        self::assertSame(self::PARTICIPANT, $claims['sub']);
        self::assertEquals([
            'roomJoin' => true,
            'room' => 'call-' . self::CALL,
            'canPublish' => true,
            'canSubscribe' => true,
            'canPublishData' => false,
            'canUpdateOwnMetadata' => false,
            'canPublishSources' => ['microphone', 'camera', 'screen_share', 'screen_share_audio'],
        ], $claims['video']);
        self::assertSame([], $this->history);
    }

    public function testParticipantWithoutVideoAccessCannotPublishCamera(): void
    {
        $media = $this->provider()->credentials(self::CALL, self::PARTICIPANT, false);
        $claims = $this->claims($media['token']);
        self::assertSame(self::PARTICIPANT, $claims['sub']);
        self::assertSame('call-' . self::CALL, $claims['video']['room']);
        self::assertTrue($claims['video']['canPublish']);
        self::assertTrue($claims['video']['canSubscribe']);
        self::assertSame(['microphone', 'screen_share', 'screen_share_audio'], $claims['video']['canPublishSources']);
        self::assertSame([], $this->history);
    }

    public function testRoomServiceUsesSeparateGrantsAndIdempotentCleanup(): void
    {
        $room = 'call-' . self::CALL;
        $provider = $this->provider(
            new Response(200, [], json_encode(['name' => $room], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode(['participants' => [['identity' => self::PARTICIPANT]]], JSON_THROW_ON_ERROR)),
            new Response(404, [], '{"code":"not_found"}'),
            new Response(404, [], '{"code":"not_found"}'),
        );
        $provider->open(self::CALL, 3);
        self::assertSame([self::PARTICIPANT], $provider->participants(self::CALL));
        $provider->remove(self::CALL, self::PARTICIPANT);
        $provider->close(self::CALL);

        foreach (['CreateRoom', 'ListParticipants', 'RemoveParticipant', 'DeleteRoom'] as $index => $method) {
            $transaction = $this->history[$index];
            $request = $transaction['request'];
            self::assertSame('http://livekit:7880/twirp/livekit.RoomService/' . $method, (string) $request->getUri());
            self::assertFalse($transaction['options']['allow_redirects']);
            $claims = $this->claims(substr($request->getHeaderLine('Authorization'), 7));
            $data = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $grant = in_array($index, [0, 3], true) ? ['roomCreate' => true] : ['roomAdmin' => true, 'room' => $room];
            self::assertEquals($grant, $claims['video']);
            self::assertArrayNotHasKey('sub', $claims);
            self::assertSame($room, $data['room'] ?? $data['name']);
            if ($method === 'CreateRoom') {
                self::assertSame(3, $data['max_participants']);
            }
            if ($method === 'RemoveParticipant') {
                self::assertSame(self::PARTICIPANT, $data['identity']);
                self::assertIsInt($data['revoke_token_ts']);
            }
        }
    }

    public function testProviderErrorsExposeOnlyTheStableApplicationCode(): void
    {
        foreach ([new Response(401, [], self::SECRET), new Response(200, [], '{"participants":[{}]}'),
            new Response(302, ['Location' => 'https://other.invalid'], '{}'), new Response(404, [], '{"code":"unknown"}')] as $response) {
            try {
                $this->provider($response)->participants(self::CALL);
                self::fail('Malformed or unauthorized response was accepted');
            } catch (MediaUnavailable $error) {
                self::assertSame('call_media_unavailable', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        }
    }

    public function testBadConfigurationFailsClosed(): void
    {
        foreach ([['http://user@livekit:7880', self::SECRET], ['http://livekit:7880', 'short']] as [$url, $secret]) {
            try {
                new LiveKitMediaProvider(new Client(), $url, 'calls_test', $secret);
                self::fail('Bad media configuration was accepted');
            } catch (RuntimeException $error) {
                self::assertSame('Invalid LiveKit configuration.', $error->getMessage());
            }
        }
    }
}
