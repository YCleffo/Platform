<?php

declare(strict_types=1);

namespace App\Tests\Unit\Realtime;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Auth\Application\ExternalSessionUnavailableException;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use App\Realtime\Application\RealtimeService;
use App\Realtime\Infrastructure\WebSocketServer;
use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;
use ReflectionMethod;
use ReflectionProperty;
use Yiisoft\Db\Connection\ConnectionInterface;

final class WebSocketAuthorizationTest extends TestCase
{
    private const ACCOUNT = '01950000-0000-7000-8000-000000000001';
    private const PERSON = '01950000-0000-7000-8000-000000000002';
    private const SESSION = '01950000-0000-7000-8000-000000000003';
    private const ORG = '01950000-0000-7000-8000-000000000004';

    public function testRevocationRejectsTheTicketAndStopsReconnects(): void
    {
        $this->assertHandshakeAndConnection(false, 401, 4001);
    }

    public function testIssuerOutageDropsQueuedDataAndPermitsReconnects(): void
    {
        $this->assertHandshakeAndConnection(true, 503, 1013);
    }

    private function assertHandshakeAndConnection(bool $unavailable, int $http, int $close): void
    {
        $access = $this->createMock(RealtimeChannelAuthorizerInterface::class);
        $access->method('canSubscribe')->willReturn(true);
        $access->expects(self::exactly(2))->method('canConnect')
            ->with(self::ACCOUNT, self::PERSON, self::SESSION, self::ORG)
            ->willReturnCallback(static function () use ($unavailable): bool {
                if ($unavailable) {
                    throw new ExternalSessionUnavailableException();
                }
                return false;
            });
        $service = new RealtimeService(
            $this->createStub(ConnectionInterface::class),
            $this->createStub(ClientInterface::class),
            $access,
            'test-only',
        );
        $identity = new AuthenticatedIdentity(self::ACCOUNT, self::PERSON, self::SESSION, [], [], null, null);
        $ticket = $service->issueWsTicket($identity, self::ORG)['ticket'];
        $server = new WebSocketServer($service, $access);
        (new ReflectionProperty($server, 'redisReady'))->setValue($server, true);
        $clients = new ReflectionProperty($server, 'clients');

        foreach ([false, true] as $connected) {
            $sockets = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertIsArray($sockets);
            [$socket, $peer] = $sockets;
            $cid = (int) $socket;
            stream_set_timeout($peer, 1);
            try {
                $clients->setValue($server, [$cid => [
                    'socket' => $socket,
                    'handshaked' => $connected,
                    'accountId' => self::ACCOUNT,
                    'personId' => self::PERSON,
                    'sessionId' => self::SESSION,
                    'org' => self::ORG,
                    'channels' => [],
                    'lastAuthCheckAt' => 0.0,
                    'writeBuffer' => 'queued-private-event',
                ]]);
                if ($connected) {
                    (new ReflectionMethod($server, 'reverifyConnectedClients'))->invoke($server, microtime(true));
                } else {
                    $headers = "GET /ws?ticket={$ticket} HTTP/1.1\r\nSec-WebSocket-Key: test";
                    (new ReflectionMethod($server, 'performHandshake'))->invoke($server, $cid, $headers);
                }
                self::assertSame([], $clients->getValue($server));
                $output = (string) stream_get_contents($peer);
                self::assertStringNotContainsString('queued-private-event', $output);
                self::assertStringContainsString($connected ? pack('n', $close) : "HTTP/1.1 {$http} ", $output);
                if ($unavailable) {
                    self::assertStringNotContainsString('session_revoked', $output);
                }
            } finally {
                if (is_resource($socket)) {
                    fclose($socket);
                }
                fclose($peer);
            }
        }
    }
}
