<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Billing\Application\BillingNotificationFeed;
use ControlPlane\Billing\Application\BillingNotificationRecipient;
use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Infrastructure\Http\M2mBillingEventsController;
use ControlPlane\M2m\DeploymentCredentialService;
use ControlPlane\M2m\DeploymentScopePolicy;
use ControlPlane\M2m\DeploymentScopeRegistry;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\HttpFoundation\Request;

final class M2mBillingEventsTest extends InvoiceTestCase
{
    public function testOwnerAndRecipientCanInspectOnlyTheirOwnDesignations(): void
    {
        [$owner, $account] = $this->invoiceContext('owner-recipient', currency: 'RUB');
        [$otherOwner, $other] = $this->invoiceContext('foreign-recipient', currency: 'RUB');
        $this->connection->executeStatement("UPDATE commercial.commercial_accounts SET status = 'active' WHERE id IN (?, ?)", [$account, $other]);
        $service = new BillingNotificationRecipient($this->connection, new AccountAuthorization($this->connection));
        self::assertSame(['items' => [], 'has_more' => false], $service->forOwner($otherOwner, $other, 0));
        $deployment = $this->deployment($account);
        $this->deployment($other);
        $rows = $service->forOwner($owner, $account, 0)['items'];
        self::assertCount(1, $rows);
        self::assertSame('none', $rows[0]['status']);
        $installation = (string) $rows[0]['installation_id'];
        $org = $this->uuid();
        $user = $this->uuid();
        $id = $service->grant($owner, $account, $deployment, $org, $user, $installation);
        $credentials = $this->credentials();
        $controller = new M2mBillingEventsController($credentials, new DeploymentScopePolicy(),
            new BillingNotificationFeed($this->connection, $service), $service);
        self::assertSame(401, $controller->recipientStatus(Request::create('/api/m2m/billing/recipient/status', 'POST'))->getStatusCode());
        $request = function (bool $canManage) use ($credentials, $deployment, $installation, $user, $org): Request {
            $credential = $credentials->create($deployment, $canManage ? ['entitlements.read', 'usage.write'] : ['entitlements.read'],
                (new \DateTimeImmutable('+1 day'))->format(DATE_ATOM));
            self::assertNotNull($credential);
            return Request::create('/api/m2m/billing/recipient/status', 'POST', [], [], [], [
                'HTTP_AUTHORIZATION' => 'Service ' . $credential['credential']['credentialId'] . '.' . $credential['secret'],
                'CONTENT_TYPE' => 'application/json',
            ], json_encode(['installation_id' => $installation, 'organization_id' => $org, 'account_id' => $user], JSON_THROW_ON_ERROR));
        };
        self::assertSame(403, $controller->recipientStatus($request(false))->getStatusCode());
        $response = $controller->recipientStatus($request(true));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['proposal' => ['binding_id' => $id, 'confirmed' => false]],
            json_decode((string) $response->getContent(), true, 32, JSON_THROW_ON_ERROR));
        self::assertSame('pending', $service->forOwner($owner, $account, 0)['items'][0]['status']);
        self::assertNull($service->proposal($deployment, $this->uuid(), $org, $user));
        self::assertNull($service->proposal($deployment, $installation, $org, $this->uuid()));
        self::assertSame(['binding_id' => $id, 'confirmed' => false], $service->proposal($deployment, $installation, $org, $user));
        try {
            $service->grant($owner, $account, $deployment, $org, $this->uuid(), $installation);
            self::fail('A stale nomination overwrote the current choice.');
        } catch (\DomainException) {
            self::assertSame($id, $service->forOwner($owner, $account, 0)['items'][0]['binding_id']);
        }
        self::assertTrue($service->confirm($deployment, $installation, $id, $org, $user));
        self::assertSame(['binding_id' => $id, 'confirmed' => true], $service->proposal($deployment, $installation, $org, $user));
        self::assertTrue($service->revokeLocal($deployment, $installation, $id, $org, $user));
        self::assertNull($service->proposal($deployment, $installation, $org, $user));
        self::assertSame('none', $service->forOwner($owner, $account, 0)['items'][0]['status']);
        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $service->forOwner($otherOwner, $account, 0);
    }

    public function testFeedIsScopedCanonicalAndCursorPaged(): void
    {
        [$owner, $account, $profile, , , $subscription] = $this->invoiceContext('billing-feed-a', currency: 'RUB');
        [$otherOwner, $other, $otherProfile, , , $otherSubscription] = $this->invoiceContext('billing-feed-b', currency: 'RUB');
        $this->connection->executeStatement("UPDATE commercial.commercial_accounts SET status = 'active' WHERE id IN (?, ?)", [$account, $other]);
        $deployment = $this->deployment($account);
        $otherDeployment = $this->deployment($other);
        $installation = $this->connection->fetchOne('SELECT installation_id FROM commercial.deployments WHERE id = ?', [$deployment]);
        self::assertIsString($installation);
        $coreOrg = $this->uuid();
        $coreAccount = $this->uuid();
        $bindings = new BillingNotificationRecipient($this->connection, new AccountAuthorization($this->connection));
        $service = $this->credentials();
        $withScope = $service->create($deployment, ['entitlements.read'], (new \DateTimeImmutable('+1 day'))->format(DATE_ATOM));
        $withoutScope = $service->create($deployment, ['usage.write'], (new \DateTimeImmutable('+1 day'))->format(DATE_ATOM));
        self::assertNotNull($withScope);
        self::assertNotNull($withoutScope);
        $controller = new M2mBillingEventsController($service, new DeploymentScopePolicy(),
            new BillingNotificationFeed($this->connection, $bindings), $bindings);
        $invoice = $this->insertDraftInvoice($account, $subscription, $profile, currency: 'RUB');
        $otherInvoice = $this->insertDraftInvoice($other, $otherSubscription, $otherProfile, currency: 'RUB');
        $this->event('invoice.issued', 'invoice', $invoice, $account, ['total_minor' => 1]);
        $binding = $bindings->grant($owner, $account, $deployment, $coreOrg, $coreAccount);
        self::assertSame($binding, $bindings->grant($owner, $account, $deployment, $coreOrg, $coreAccount));
        $otherBinding = $bindings->grant($otherOwner, $other, $otherDeployment, $this->uuid(), $this->uuid());
        self::assertNull($bindings->active($deployment));
        self::assertFalse($bindings->confirm($deployment, $installation, $otherBinding, $coreOrg, $coreAccount));
        self::assertFalse($bindings->confirm($deployment, $installation, $binding, $this->uuid(), $coreAccount));
        self::assertTrue($bindings->confirm($deployment, $installation, $binding, $coreOrg, $coreAccount));
        $firstCursor = $this->event('invoice.issued', 'invoice', $invoice, $account, [
            'invoice_id' => $invoice, 'currency' => 'RUB', 'total_minor' => 12345,
            'secret_provider_token' => 'must-not-leak',
        ]);
        $this->event('invoice.issued', 'invoice', $otherInvoice, $other, ['total_minor' => 5000, 'currency' => 'RUB']);
        // A conflicting account hint must never become authority for an aggregate from another account.
        $this->event('invoice.issued', 'invoice', $otherInvoice, $account, ['total_minor' => 5000, 'currency' => 'RUB']);
        // Older expiry producers wrote all three facts for one exhausted subscription.
        $this->event('subscription.dunning_exhausted', 'subscription', $subscription, $account, ['subscription_id' => $subscription]);
        $this->event('subscription.renewal_failed_or_expired', 'subscription', $subscription, $account, ['subscription_id' => $subscription]);
        $expiredCursor = $this->event('subscription.expired', 'subscription', $subscription, $account, [
            'subscription_id' => $subscription, 'grace_until' => '2026-12-31T23:59:59+00:00',
        ]);
        $this->event('invoice.some_future_event', 'invoice', $this->uuid(), $account, []);

        self::assertSame(401, $controller->list(Request::create('/api/m2m/billing/events'))->getStatusCode());
        self::assertSame(403, $controller->list($this->request($withoutScope, ['after' => '0']))->getStatusCode());
        $invalidCursor = $controller->list($this->request($withScope, ['after' => 'bad']));
        self::assertSame(422, $invalidCursor->getStatusCode());
        self::assertSame([
            'code' => 'invalid_cursor', 'message' => 'Check the event cursor and page size.',
        ], json_decode((string) $invalidCursor->getContent(), true, 8, JSON_THROW_ON_ERROR)['error']);
        $legacy = $controller->list($this->request($withScope, ['recipient_contract' => 'legacy']));
        self::assertSame([], json_decode((string) $legacy->getContent(), true, 32, JSON_THROW_ON_ERROR)['events']);

        $response = $controller->list($this->request($withScope, ['after' => '0', 'limit' => '100']));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $body = json_decode((string) $response->getContent(), true, 32, JSON_THROW_ON_ERROR);
        self::assertCount(2, $body['events']);
        self::assertSame($binding, $body['recipient']['binding_id']);
        self::assertSame($coreOrg, $body['recipient']['organization_id']);
        self::assertSame($coreAccount, $body['recipient']['account_id']);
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

        $bindings->revokeOwner($owner, $account, $deployment, $binding);
        self::assertNull($bindings->active($deployment));
        self::assertSame([], (new BillingNotificationFeed($this->connection, $bindings))->page($deployment, 0, 100)['events']);
    }

    public function testNormalEndIsNotAChargeFailureButActualCollectionFailureIsReported(): void
    {
        [$owner, $account, , , , $subscription] = $this->invoiceContext('billing-feed-expiration', currency: 'RUB');
        $activation = $this->activatePaid($account, $subscription, new \DateTimeImmutable('-1 day'), $this->uuid());
        $authorization = new AccountAuthorization($this->connection);
        (new \ControlPlane\Subscription\Application\DisableSubscriptionAutoRenewal($this->connection, $authorization))
            ->disable($owner, $account, $subscription, 'billing-feed-expiration-disable', $this->uuid());
        $deployment = $this->deployment($account);
        $installation = $this->connection->fetchOne('SELECT installation_id FROM commercial.deployments WHERE id = ?', [$deployment]);
        self::assertIsString($installation);
        $coreOrg = $this->uuid();
        $coreAccount = $this->uuid();
        $bindings = new BillingNotificationRecipient($this->connection, $authorization);
        $binding = $bindings->grant($owner, $account, $deployment, $coreOrg, $coreAccount);
        self::assertTrue($bindings->confirm($deployment, $installation, $binding, $coreOrg, $coreAccount));
        (new \ControlPlane\Subscription\Application\ExpireSubscription($this->connection))
            ->expire($account, $subscription, new \DateTimeImmutable($activation['current_period_end']), $this->uuid());

        $feed = new BillingNotificationFeed($this->connection, $bindings);
        $page = $feed->page($deployment, 0, 100);
        self::assertSame(['subscription.expired'], array_column($page['events'], 'event_type'));

        $this->event('subscription.renewal_collection_failed', 'subscription', $subscription, $account, ['subscription_id' => $subscription]);
        $page = $feed->page($deployment, (int) $page['next_cursor'], 100);
        self::assertSame(['payment.failed'], array_column($page['events'], 'event_type'));
    }

    public function testCursorBarrierDoesNotPassALowerIdStillBeingWritten(): void
    {
        $first = DriverManager::getConnection($this->connection->getParams());
        $later = DriverManager::getConnection($this->connection->getParams());
        $eventId = $this->uuid();
        $laterId = $this->uuid();
        $first->beginTransaction();
        try {
            $sql = "INSERT INTO commercial.outbox_events (event_id, event_type, aggregate_type, aggregate_id, payload)
                        VALUES (?, 'fixture.order', 'fixture', uuidv7(), '{}'::jsonb) RETURNING id";
            $lower = (int) $first->fetchOne($sql, [$eventId]);
            $higher = (int) $later->fetchOne($sql, [$laterId]);
            self::assertGreaterThan($lower, $higher);
            self::assertFalse($this->connection->fetchOne('SELECT id FROM commercial.outbox_events WHERE event_id = ?', [$eventId]));
            $this->expectDatabaseRejection(fn() => BillingNotificationRecipient::lockOutbox($this->connection));
            $first->commit();
            BillingNotificationRecipient::lockOutbox($this->connection);
            self::assertSame([$lower, $higher], array_map(intval(...), $this->connection->fetchFirstColumn(
                'SELECT id FROM commercial.outbox_events WHERE event_id IN (?, ?) ORDER BY id', [$eventId, $laterId],
            )));
        } finally {
            if ($first->isTransactionActive()) {
                $first->rollBack();
            }
            // Release the reader's SHARE lock before deleting our exact fixture rows.
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $later->executeStatement('DELETE FROM commercial.outbox_events WHERE event_id IN (?, ?)', [$eventId, $laterId]);
            $first->close();
            $later->close();
        }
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
        return Request::create('/api/m2m/billing/events', 'GET', $query + ['recipient_contract' => '1'], [], [], [
            'HTTP_AUTHORIZATION' => 'Service ' . $credential['credential']['credentialId'] . '.' . $credential['secret'],
        ]);
    }
}
