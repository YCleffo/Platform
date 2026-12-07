<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Billing\Application\BillingNotificationFeed;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Infrastructure\Http\M2mBillingEventsController;
use ControlPlane\M2m\DeploymentCredentialService;
use ControlPlane\M2m\DeploymentScopePolicy;
use ControlPlane\M2m\DeploymentScopeRegistry;
use Symfony\Component\HttpFoundation\Request;

final class M2mBillingEventsTest extends DatabaseTestCase
{
    public function testFeedIsScopedCanonicalAndCursorPaged(): void
    {
        $account = $this->account('billing-feed-a');
        $other = $this->account('billing-feed-b');
        $deployment = $this->deployment($account);
        $service = $this->credentials();
        $withScope = $service->create($deployment, ['entitlements.read'], (new \DateTimeImmutable('+1 day'))->format(DATE_ATOM));
        $withoutScope = $service->create($deployment, ['usage.write'], (new \DateTimeImmutable('+1 day'))->format(DATE_ATOM));
        self::assertNotNull($withScope);
        self::assertNotNull($withoutScope);
        $controller = new M2mBillingEventsController($service, new DeploymentScopePolicy(),
            new BillingNotificationFeed($this->connection));
        $invoice = $this->uuid();
        $firstCursor = $this->event('invoice.issued', 'invoice', $invoice, $account, [
            'invoice_id' => $invoice, 'currency' => 'RUB', 'total_minor' => 12345,
            'secret_provider_token' => 'must-not-leak',
        ]);
        $this->event('payment.succeeded', 'payment', $this->uuid(), $other, [
            'amount_minor' => 5000, 'currency' => 'RUB',
        ]);
        $expiredCursor = $this->event('subscription.expired', 'subscription', $this->uuid(), $account, [
            'subscription_id' => $this->uuid(), 'grace_until' => '2026-12-31T23:59:59+00:00',
        ]);
        $this->event('invoice.some_future_event', 'invoice', $this->uuid(), $account, []);

        self::assertSame(401, $controller->list(Request::create('/api/m2m/billing/events'))->getStatusCode());
        self::assertSame(403, $controller->list($this->request($withoutScope, ['after' => '0']))->getStatusCode());
        self::assertSame(422, $controller->list($this->request($withScope, ['after' => 'bad']))->getStatusCode());

        $response = $controller->list($this->request($withScope, ['after' => '0', 'limit' => '100']));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $body = json_decode((string) $response->getContent(), true, 32, JSON_THROW_ON_ERROR);
        self::assertCount(2, $body['events']);
        self::assertSame('invoice.created', $body['events'][0]['event_type']);
        self::assertSame($invoice, $body['events'][0]['data']['invoice_id']);
        self::assertSame(12345, $body['events'][0]['data']['total_minor']);
        self::assertArrayNotHasKey('secret_provider_token', $body['events'][0]['data']);
        self::assertSame('subscription.expired', $body['events'][1]['event_type']);
        self::assertSame((string) $expiredCursor, $body['next_cursor']);
        self::assertSame((string) $firstCursor, $body['events'][0]['cursor']);

        $next = $controller->list($this->request($withScope, [
            'after' => (string) $firstCursor,
            'limit' => '1',
        ]));
        $nextBody = json_decode((string) $next->getContent(), true, 32, JSON_THROW_ON_ERROR);
        self::assertCount(1, $nextBody['events']);
        self::assertSame('subscription.expired', $nextBody['events'][0]['event_type']);
        self::assertSame((string) $expiredCursor, $nextBody['next_cursor']);

        $empty = $controller->list($this->request($withScope, ['after' => (string) $expiredCursor]));
        $emptyBody = json_decode((string) $empty->getContent(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([], $emptyBody['events']);
        self::assertSame((string) $expiredCursor, $emptyBody['next_cursor']);
    }

    private function credentials(): DeploymentCredentialService
    {
        return new DeploymentCredentialService($this->connection, new DeploymentScopeRegistry(),
            new DatabaseRateLimiter($this->connection,
                new TokenCodec('test-only-control-token-secret-at-least-32-chars')));
    }

    private function deployment(string $account): string
    {
        $id = $this->connection->fetchOne("INSERT INTO commercial.deployments
            (commercial_account_id, installation_id, mode, status)
            VALUES (?, uuidv7(), 'on_prem', 'active') RETURNING id", [$account]);
        self::assertIsString($id);
        return $id;
    }

    /** @param array<string, mixed> $payload */
    private function event(string $type, string $aggregateType, string $aggregateId, string $account,
        array $payload): int
    {
        $cursor = $this->connection->fetchOne("INSERT INTO commercial.outbox_events
            (event_type, aggregate_type, aggregate_id, payload)
            VALUES (?, ?, ?, CAST(? AS jsonb)) RETURNING id", [
            $type, $aggregateType, $aggregateId,
            json_encode(['commercial_account_id' => $account] + $payload, JSON_THROW_ON_ERROR),
        ]);
        self::assertIsNumeric($cursor);
        return (int) $cursor;
    }

    /** @param array<string, string> $query
     *  @param array{credential:array<string,mixed>,secret:string} $credential */
    private function request(array $credential, array $query): Request
    {
        return Request::create('/api/m2m/billing/events', 'GET', $query, [], [], [
            'HTTP_AUTHORIZATION' => 'Service ' . $credential['credential']['credentialId'] . '.' . $credential['secret'],
        ]);
    }
}
