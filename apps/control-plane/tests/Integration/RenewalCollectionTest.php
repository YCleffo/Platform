<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Billing\Application\CollectRenewalInvoice;
use ControlPlane\Billing\Application\ProcessRenewalDunning;
use ControlPlane\Payment\Application\PaymentCreator;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\ProviderPayment;
use ControlPlane\Payment\Provider\ProviderPaymentFailure;
use ControlPlane\Payment\Provider\ProviderPaymentMethod;
use ControlPlane\Payment\Provider\ProviderPaymentRequest;
use ControlPlane\Subscription\Application\ExpireSubscription;
use ControlPlane\Tests\Support\FakePaymentProviderGateway;
use PHPUnit\Framework\Attributes\DataProvider;

final class RenewalCollectionTest extends RenewalTestCase
{
    public function testInitialAutomaticCollectionKeepsOneFinancialIdentity(): void
    {
        [, $account, , $renewal] = $this->activeWithSavedCard('renewal-initial');
        $gateway = new FakePaymentProviderGateway();
        $result = $this->collectionIdentity($this->collector($gateway)->collect(
            $renewal,
            $this->uuid(),
            new \DateTimeImmutable('2026-02-15T10:00:00Z'),
        ));

        self::assertCount(1, $gateway->createCalls);
        [$providerAccount, $request] = $gateway->createCalls[0];
        self::assertSame($account, $this->connection->fetchOne('SELECT commercial_account_id FROM commercial.payments WHERE id=?', [$result['payment_id']]));
        self::assertSame('card-renewal-initial', $request->providerPaymentMethodId);
        self::assertFalse($request->savePaymentMethod);
        self::assertSame($providerAccount->id, $this->connection->fetchOne('SELECT provider_account_id FROM commercial.payment_attempts WHERE id=?', [$result['attempt_id']]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.payments WHERE invoice_id=?', [$renewal]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.payment_attempts WHERE payment_id=?', [$result['payment_id']]));
        self::assertSame(1, (int) $this->connection->fetchOne(
            "SELECT count(*) FROM commercial.outbox_events WHERE event_type='invoice.issued' AND aggregate_type='invoice' AND aggregate_id=?",
            [$renewal],
        ));
    }

    public function testFreeRenewalSettlesOnceWithoutAStoredMethodOrPastDueTransition(): void
    {
        [, $account, $profile] = $this->readyAccount('renewal-free');
        [$plan, $price] = $this->planPrice('renewal-free-plan', status: 'draft');
        $this->connection->executeStatement('UPDATE commercial.plan_prices SET amount_minor=0 WHERE id=?', [$price]);
        $this->connection->executeStatement("UPDATE commercial.plans SET status='published', published_at=now() WHERE id=?", [$plan]);
        $subscription = $this->draftSubscription($account, $profile, [$price]);
        $this->activatePaid($account, $subscription, new \DateTimeImmutable('2000-01-15T10:00:00Z'), $this->uuid());
        $renewal = $this->renewalIssuer()->issue($account, $subscription, $this->uuid());
        $gateway = new FakePaymentProviderGateway();
        $collector = $this->collector($gateway);
        $boundary = new \DateTimeImmutable($renewal['service_period_start']);
        self::assertSame(0, $collector->collectDue($boundary->modify('-1 second'), 10, $this->uuid()));
        self::assertSame(0, $this->dunning($collector)->process($boundary, 10, $this->uuid())['past_due']);
        self::assertSame(1, $collector->collectDue($boundary, 10, $this->uuid()));
        self::assertSame(0, $collector->collectDue($boundary, 10, $this->uuid()));
        self::assertSame([], $gateway->createCalls);
        self::assertSame(['succeeded'], $this->connection->fetchFirstColumn('SELECT status FROM commercial.payments WHERE invoice_id=? AND amount_minor=0', [$renewal['id']]));
        self::assertSame('paid', $this->connection->fetchOne('SELECT status FROM commercial.invoices WHERE id=?', [$renewal['id']]));
        self::assertSame('succeeded', $this->connection->fetchOne('SELECT state FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal['id']]));
        self::assertSame($renewal['service_period_end'], $this->connection->fetchOne('SELECT current_period_end FROM commercial.subscriptions WHERE id=?', [$subscription]));
    }

    public function testNoMethodTransitionIsDurableAndDoesNotSpam(): void
    {
        [, $account, $subscription] = $this->activeRenewable('renewal-no-method', 'RUB');
        $renewal = $this->renewalIssuer()->issue($account, $subscription, $this->uuid());
        $gateway = new FakePaymentProviderGateway();
        $collector = $this->collector($gateway);

        $collector->collect($renewal['id'], $this->uuid());
        $collector->collect($renewal['id'], $this->uuid());
        self::assertSame('payment_method_required', $this->connection->fetchOne('SELECT state FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal['id']]));
        self::assertSame(0, count($gateway->createCalls));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='subscription.payment_method_required' AND aggregate_id=?", [$renewal['id']]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.payments WHERE invoice_id=?', [$renewal['id']]));
    }

    public function testMismatchedRenewalResponseCannotBindAnotherChargeToAnUnresolvedAttempt(): void
    {
        [, , , $invoice] = $this->activeWithSavedCard('renewal-mismatch');
        $gateway = new FakePaymentProviderGateway();
        $gateway->createResponse = new ProviderPayment('foreign-charge', 'pending', false, 1000, 'RUB',
            ['invoice_id' => $invoice, 'payment_id' => $this->uuid(), 'attempt_id' => $this->uuid()], null, null);
        $collector = $this->collector($gateway);
        try {
            $collector->collect($invoice, $this->uuid());
            self::fail('A different attempt must not be accepted.');
        } catch (\DomainException) {
            $request = $gateway->createCalls[0][1];
            self::assertNull($this->connection->fetchOne('SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$request->attemptId]));
        }
        $gateway->lookupPages = ['' => ['ids' => ['actual-charge'], 'cursor' => null]];
        $gateway->payments['actual-charge'] = new ProviderPayment('actual-charge', 'pending', false, 1000, 'RUB',
            ['invoice_id' => $invoice, 'payment_id' => $request->paymentId, 'attempt_id' => $request->attemptId], null, null);
        self::assertSame(1, $this->yooKassaReconciliation($gateway)->reconcile(10, $this->uuid())['pending']);
        self::assertSame('actual-charge', $this->connection->fetchOne('SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$request->attemptId]));
        self::assertCount(1, $gateway->createCalls);
    }

    public function testUnknownRenewalOutsideProviderWindowNeverReissuesCreate(): void
    {
        [, $account, , $renewal] = $this->activeWithSavedCard('renewal-expired-key');
        $gateway = new FakePaymentProviderGateway();
        $gateway->createFailure = \ControlPlane\Payment\Provider\PaymentProviderException::uncertain('transport_timeout');
        $collector = $this->collector($gateway);
        $first = $this->collectionIdentity($collector->collect($renewal, $this->uuid()));
        $created = new \DateTimeImmutable((string) $this->connection->fetchOne('SELECT created_at FROM commercial.payment_attempts WHERE id=?', [$first['attempt_id']]));
        $afterWindow = $created->modify('+25 hours');
        $second = $collector->collect($renewal, $this->uuid(), $afterWindow);
        self::assertCount(1, $gateway->createCalls);
        self::assertSame('reconciliation_required', $second['state']);
        self::assertSame($first, $this->collectionIdentity($second));
        self::assertSame(['pending'], $this->connection->fetchFirstColumn('SELECT status FROM commercial.payment_attempts WHERE payment_id=?', [$first['payment_id']]));

        $this->attemptBinder()->bind($first['attempt_id'], 'late-reference');
        $gateway->payments['late-reference'] = new ProviderPayment('late-reference', 'pending', false, 1000, 'RUB',
            ['invoice_id' => $renewal, 'payment_id' => $first['payment_id'], 'attempt_id' => $first['attempt_id']], null, null);
        self::assertSame('pending', $collector->collect($renewal, $this->uuid(), $afterWindow)['state']);
        self::assertCount(1, $gateway->createCalls);
        self::assertCount(1, $gateway->getCalls);
        self::assertSame($account, $this->connection->fetchOne('SELECT commercial_account_id FROM commercial.payments WHERE id=?', [$first['payment_id']]));
    }

    public function testRenewalUsesTheObservedProviderPaymentInsteadOfRepeatingCreate(): void
    {
        [, , , $invoice] = $this->activeWithSavedCard('renewal-observed');
        $gateway = new FakePaymentProviderGateway();
        $gateway->createFailure = PaymentProviderException::uncertain();
        $collector = $this->collector($gateway);
        $first = $this->collectionIdentity($collector->collect($invoice, $this->uuid()));
        $gateway->payments['early-renewal'] = new ProviderPayment('early-renewal', 'waiting_for_capture', false, 1000, 'RUB',
            ['invoice_id' => $invoice, 'payment_id' => $first['payment_id'], 'attempt_id' => $first['attempt_id']], null, null);
        try {
            $this->yooKassaWebhook($gateway)->receive('{"type":"notification","event":"payment.succeeded","object":{"id":"early-renewal"}}', 'application/json', $this->uuid());
            self::fail('The renewal still needs confirmation.');
        } catch (PaymentProviderException $error) {
            self::assertSame('provider_state_not_final', $error->errorCode);
        }
        self::assertSame('pending', $collector->collect($invoice, $this->uuid())['state']);
        self::assertCount(1, $gateway->createCalls);
        self::assertSame(['early-renewal', 'early-renewal'], array_column($gateway->getCalls, 1));
    }

    public function testUncertainCreateReusesAttemptAndProviderRequestKey(): void
    {
        [, $account, , $renewal] = $this->activeWithSavedCard('renewal-uncertain');
        $gateway = new FakePaymentProviderGateway();
        $gateway->createFailure = \ControlPlane\Payment\Provider\PaymentProviderException::uncertain('transport_timeout');
        $collector = $this->collector($gateway);
        $first = $this->collectionIdentity($collector->collect($renewal, $this->uuid(), new \DateTimeImmutable('2026-02-15T10:00:00Z')));
        $key = $this->connection->fetchOne('SELECT provider_request_key FROM commercial.payment_attempts WHERE id=?', [$first['attempt_id']]);

        self::assertSame(0, $collector->collectDue(new \DateTimeImmutable('2026-02-15T10:00:29Z'), 10, $this->uuid()));
        self::assertSame(1, $collector->collectDue(new \DateTimeImmutable('2026-02-15T10:00:31Z'), 10, $this->uuid()));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.payments WHERE invoice_id=?', [$renewal]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.payment_attempts a JOIN commercial.payments p ON p.id=a.payment_id WHERE p.invoice_id=?', [$renewal]));
        self::assertSame($key, $gateway->createCalls[1][1]->providerRequestKey);
        self::assertSame($first['attempt_id'], $gateway->createCalls[1][1]->attemptId);
        self::assertNotFalse($this->connection->fetchOne('SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$first['attempt_id']]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT attempt_count FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT network_retry_count FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal]));
    }

    public function testRejectionAfterAnUnknownResultFollowsDunningOnlyWhenTheProviderHasNoPayment(): void
    {
        [, , , $renewal] = $this->activeWithSavedCard('renewal-late-rejection');
        $gateway = new FakePaymentProviderGateway();
        $collector = $this->collector($gateway);
        $now = new \DateTimeImmutable('2026-02-15T10:00:00Z');
        $gateway->createFailure = PaymentProviderException::uncertain();
        $started = $this->collectionIdentity($collector->collect($renewal, $this->uuid(), $now));
        $attempt = fn (): array|false => $this->connection->fetchAssociative('SELECT status, failure_code, reconciliation_status FROM commercial.payment_attempts WHERE id=?', [$started['attempt_id']]);

        $gateway->createFailure = PaymentProviderException::definitive('provider_rejected');
        $gateway->lookupPages = ['' => ['ids' => ['yk-first-request'], 'cursor' => null]];
        $collector->collect($renewal, $this->uuid(), $now->modify('+1 minute'));
        self::assertSame(['status' => 'pending', 'failure_code' => null, 'reconciliation_status' => 'pending_reconciliation'], $attempt());
        self::assertSame('collecting', $this->collectionState($renewal)['state']);

        $gateway->createFailure = PaymentProviderException::definitive('provider_rejected');
        $gateway->lookupPages = [];
        $collector->collect($renewal, $this->uuid(), $now->modify('+2 minutes'));
        self::assertSame(['status' => 'failed', 'failure_code' => 'provider_rejected', 'reconciliation_status' => null], $attempt());
        $state = $this->collectionState($renewal);
        self::assertSame(['retry_wait', 1, 'provider_rejected'], [$state['state'], (int) $state['attempt_count'], $state['last_failure_code']]);
        self::assertCount(1, array_unique(array_map(static fn (array $call): string => $call[1]->providerRequestKey, $gateway->createCalls)));
    }

    public function testPaymentMethodRequiredRestoresOnceWhenNewDefaultCardAppears(): void
    {
        [, , , $renewal] = $this->activeWithSavedCard('renewal-restored');
        $saved = $this->connection->fetchAssociative("SELECT id,commercial_account_id,provider_account_id,created_from_payment_attempt_id FROM commercial.saved_payment_methods WHERE provider_method_reference='card-renewal-restored'");
        self::assertIsArray($saved);
        $this->connection->executeStatement("UPDATE commercial.saved_payment_methods SET status='disabled',is_default=false,disabled_at=now(),updated_at=now() WHERE id=?", [$saved['id']]);
        $gateway = new FakePaymentProviderGateway();
        $collector = $this->collector($gateway);
        self::assertSame('no_payment_method', $collector->collect($renewal, $this->uuid())['state']);

        $this->connection->executeStatement("INSERT INTO commercial.saved_payment_methods (commercial_account_id,provider_account_id,provider_method_reference,method_type,status,is_default,created_from_payment_attempt_id) VALUES (?, ?, 'card-renewal-restored-new', 'bank_card', 'active', true, ?)", [$saved['commercial_account_id'], $saved['provider_account_id'], $saved['created_from_payment_attempt_id']]);
        $this->dunning($collector)->process(new \DateTimeImmutable('2026-02-15T10:00:00Z'), 10, $this->uuid());
        $this->dunning($collector)->process(new \DateTimeImmutable('2026-02-15T10:00:01Z'), 10, $this->uuid());

        self::assertCount(1, $gateway->createCalls);
        self::assertSame('card-renewal-restored-new', $gateway->createCalls[0][1]->providerPaymentMethodId);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='subscription.payment_method_restored' AND aggregate_id=?", [$renewal]));
        self::assertSame('collecting', $this->connection->fetchOne('SELECT state FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal]));
    }

    public function testCollectionStateRejectsCrossSubscriptionIdentity(): void
    {
        [, $accountA, $subscriptionA] = $this->activeRenewable('renewal-integrity-a', 'RUB');
        [, $accountB, $subscriptionB] = $this->activeRenewable('renewal-integrity-b', 'RUB');
        $invoiceA = $this->renewalIssuer()->issue($accountA, $subscriptionA, $this->uuid());
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement(
            "INSERT INTO commercial.renewal_collection_states (invoice_id,commercial_account_id,subscription_id,state) VALUES (?, ?, ?, 'ready')",
            [$invoiceA['id'], $accountB, $subscriptionB],
        ));
    }

    public function testGraceExpiryExhaustsCollectionAndUsesExistingExpirationLifecycle(): void
    {
        [, $account, $subscription] = $this->activeRenewable('renewal-exhaustion', 'RUB');
        $renewal = $this->renewalIssuer()->issue($account, $subscription, $this->uuid());
        $gateway = new FakePaymentProviderGateway();
        $collector = $this->collector($gateway);
        $collector->collect($renewal['id'], $this->uuid(), new \DateTimeImmutable('2026-02-15T10:00:00Z'));
        $dunning = $this->dunning($collector);
        $dunning->process(new \DateTimeImmutable('2026-02-15T10:00:00Z'), 10, $this->uuid());
        $report = $dunning->process(new \DateTimeImmutable('2026-02-15T11:00:01Z'), 10, $this->uuid());

        self::assertSame(1, $report['exhausted']);
        self::assertSame('exhausted', $this->connection->fetchOne('SELECT state FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal['id']]));
        self::assertSame('expired', $this->connection->fetchOne('SELECT status FROM commercial.subscriptions WHERE id=?', [$subscription]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='subscription.dunning_exhausted' AND aggregate_id=?", [$subscription]));
    }

    public function testTerminalRetryUsesSamePaymentAndNewAttemptIdentity(): void
    {
        [, , , $renewal] = $this->activeWithSavedCard('renewal-terminal');
        $gateway = new FakePaymentProviderGateway();
        $gateway->createCancellation = new ProviderPaymentFailure(ProviderPaymentFailure::RETRYABLE, 'insufficient_funds');
        $collector = $this->collector($gateway);
        $first = $this->collectionIdentity($collector->collect($renewal, $this->uuid(), new \DateTimeImmutable('2026-02-15T10:00:00Z')));
        $firstKey = $this->connection->fetchOne('SELECT provider_request_key FROM commercial.payment_attempts WHERE id=?', [$first['attempt_id']]);
        self::assertSame('retry_wait', $this->connection->fetchOne('SELECT state FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT attempt_count FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal]));

        $report = $this->dunning($collector)->process(new \DateTimeImmutable('2026-02-15T10:01:01Z'), 10, $this->uuid());
        $attempts = $this->connection->fetchAllAssociative('SELECT id, provider_request_key, payment_id FROM commercial.payment_attempts WHERE payment_id=? ORDER BY created_at,id', [$first['payment_id']]);
        self::assertSame(1, $report['started']);
        self::assertCount(2, $attempts);
        self::assertSame($attempts[0]['payment_id'], $attempts[1]['payment_id']);
        self::assertNotSame($first['attempt_id'], $attempts[1]['id']);
        self::assertNotSame($firstKey, $attempts[1]['provider_request_key']);
    }

    public function testCancelledProviderAttemptAndDunningCommitTogetherAndReplayOnce(): void
    {
        [, , , $renewal] = $this->activeWithSavedCard('renewal-terminal-atomic');
        $gateway = new FakePaymentProviderGateway();
        $now = new \DateTimeImmutable('2026-02-15T10:00:00Z');
        $started = $this->collectionIdentity($this->collector($gateway)->collect($renewal, $this->uuid(), $now));
        $provider = $gateway->createCalls[0][0];
        $providerId = (string) $this->connection->fetchOne(
            'SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$started['attempt_id']],
        );
        $cancelled = new ProviderPayment(
            $providerId, 'canceled', false, 1000, 'RUB',
            ['payment_id' => $started['payment_id'], 'attempt_id' => $started['attempt_id'], 'invoice_id' => $renewal],
            null, null, failure: new ProviderPaymentFailure(ProviderPaymentFailure::RETRYABLE, 'insufficient_funds'),
        );
        $processor = $this->authoritativeProcessor();
        $this->connection->executeStatement(<<<'SQL'
CREATE FUNCTION pg_temp.fail_renewal_failure_update() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'fixture interruption between attempt and dunning'; END;
$$
SQL);
        $this->connection->executeStatement(<<<'SQL'
CREATE TRIGGER fixture_fail_renewal_failure_update BEFORE UPDATE ON commercial.renewal_collection_states
FOR EACH ROW EXECUTE FUNCTION pg_temp.fail_renewal_failure_update()
SQL);
        try {
            $processor->process($provider, $cancelled, $this->uuid(), $now);
            self::fail('The failed dunning write must abort the terminal attempt.');
        } catch (\Doctrine\DBAL\Exception\DriverException $error) {
            self::assertStringContainsString('fixture interruption between attempt and dunning', $error->getMessage());
        } finally {
            $this->connection->executeStatement('DROP TRIGGER fixture_fail_renewal_failure_update ON commercial.renewal_collection_states');
        }
        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM commercial.payment_attempts WHERE id=?', [$started['attempt_id']]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT attempt_count FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal]));

        $processor->process($provider, $cancelled, $this->uuid(), $now);
        $processor->process($provider, $cancelled, $this->uuid(), $now->modify('+20 seconds'));
        self::assertSame('cancelled', $this->connection->fetchOne('SELECT status FROM commercial.payment_attempts WHERE id=?', [$started['attempt_id']]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT attempt_count FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal]));
        self::assertSame(1, (int) $this->connection->fetchOne(
            "SELECT count(*) FROM commercial.outbox_events WHERE event_type='subscription.renewal_collection_failed' AND payload->>'attempt_id'=?",
            [$started['attempt_id']],
        ));
    }

    public function testPastDueAndAuthoritativeSettlementRecoverBilling(): void
    {
        [, $account, $subscription, $renewal] = $this->activeWithSavedCard('renewal-recovery');
        $gateway = new FakePaymentProviderGateway();
        $collector = $this->collector($gateway);
        $started = $this->collectionIdentity($collector->collect($renewal, $this->uuid(), new \DateTimeImmutable('2026-02-15T10:00:00Z')));
        $this->dunning($collector)->process(new \DateTimeImmutable('2026-02-15T10:00:01Z'), 10, $this->uuid());
        $this->dunning($collector)->process(new \DateTimeImmutable('2026-02-15T10:00:02Z'), 10, $this->uuid());
        self::assertSame('past_due', $this->connection->fetchOne('SELECT billing_status FROM commercial.subscriptions WHERE id=?', [$subscription]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='subscription.past_due' AND aggregate_id=?", [$subscription]));

        $providerId = (string) $this->connection->fetchOne('SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$started['attempt_id']]);
        $gateway->payments[$providerId] = new ProviderPayment($providerId, 'succeeded', true, 1000, 'RUB',
            ['payment_id' => $started['payment_id'], 'attempt_id' => $started['attempt_id'], 'invoice_id' => $renewal], null,
            new \DateTimeImmutable('2026-02-15T10:00:02Z'));
        $this->yooKassaReconciliation($gateway)->reconcile(10, $this->uuid());

        $subscriptionRow = $this->connection->fetchAssociative('SELECT status,billing_status,past_due_since,grace_until,current_period_start FROM commercial.subscriptions WHERE id=?', [$subscription]);
        self::assertIsArray($subscriptionRow);
        self::assertSame('active', $subscriptionRow['status']);
        self::assertSame('current', $subscriptionRow['billing_status']);
        self::assertNull($subscriptionRow['past_due_since']);
        self::assertNull($subscriptionRow['grace_until']);
        self::assertSame('2026-02-15', (new \DateTimeImmutable($subscriptionRow['current_period_start']))->format('Y-m-d'));
        self::assertSame('succeeded', $this->connection->fetchOne('SELECT state FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='subscription.billing_recovered' AND aggregate_id=?", [$subscription]));
        self::assertSame($account, $this->connection->fetchOne('SELECT commercial_account_id FROM commercial.payments WHERE id=?', [$started['payment_id']]));
    }

    public function testLateSettlementAfterExpirationDoesNotResurrectSubscription(): void
    {
        [, , $subscription, $renewal] = $this->activeWithSavedCard('renewal-late');
        $gateway = new FakePaymentProviderGateway();
        $collector = $this->collector($gateway);
        $started = $this->collectionIdentity($collector->collect($renewal, $this->uuid(), new \DateTimeImmutable('2026-02-15T10:00:00Z')));
        $dunning = $this->dunning($collector);
        $dunning->process(new \DateTimeImmutable('2026-02-15T10:00:00Z'), 10, $this->uuid());
        $dunning->process(new \DateTimeImmutable('2026-02-15T11:00:01Z'), 10, $this->uuid());
        self::assertSame('expired', $this->connection->fetchOne('SELECT status FROM commercial.subscriptions WHERE id=?', [$subscription]));

        $providerId = (string) $this->connection->fetchOne('SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$started['attempt_id']]);
        $gateway->payments[$providerId] = new ProviderPayment($providerId, 'succeeded', true, 1000, 'RUB',
            ['payment_id' => $started['payment_id'], 'attempt_id' => $started['attempt_id'], 'invoice_id' => $renewal], null,
            new \DateTimeImmutable('2026-02-15T11:00:02Z'));
        $this->yooKassaReconciliation($gateway)->reconcile(10, $this->uuid());

        self::assertSame('paid', $this->connection->fetchOne('SELECT status FROM commercial.invoices WHERE id=?', [$renewal]));
        self::assertSame('expired', $this->connection->fetchOne('SELECT status FROM commercial.subscriptions WHERE id=?', [$subscription]));
        self::assertSame('exhausted', $this->connection->fetchOne('SELECT state FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='subscription.renewal_late_settlement' AND aggregate_id=?", [$subscription]));
    }

    public function testWebhookSettlementUsesTheSameBillingRecoveryPath(): void
    {
        [, , $subscription, $renewal] = $this->activeWithSavedCard('renewal-webhook-recovery');
        $gateway = new FakePaymentProviderGateway();
        $collector = $this->collector($gateway);
        $started = $this->collectionIdentity($collector->collect($renewal, $this->uuid(), new \DateTimeImmutable('2026-02-15T10:00:00Z')));
        $this->dunning($collector)->process(new \DateTimeImmutable('2026-02-15T10:00:01Z'), 10, $this->uuid());
        $providerId = (string) $this->connection->fetchOne('SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$started['attempt_id']]);
        $gateway->payments[$providerId] = new ProviderPayment($providerId, 'succeeded', true, 1000, 'RUB',
            ['payment_id' => $started['payment_id'], 'attempt_id' => $started['attempt_id'], 'invoice_id' => $renewal], null,
            new \DateTimeImmutable('2026-02-15T10:00:02Z'));
        $body = json_encode(['type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => $providerId]], JSON_THROW_ON_ERROR);
        $this->yooKassaWebhook($gateway)->receive($body, 'application/json', $this->uuid());

        self::assertSame('paid', $this->connection->fetchOne('SELECT status FROM commercial.invoices WHERE id=?', [$renewal]));
        self::assertSame('succeeded', $this->connection->fetchOne('SELECT state FROM commercial.renewal_collection_states WHERE invoice_id=?', [$renewal]));
        self::assertSame('current', $this->connection->fetchOne('SELECT billing_status FROM commercial.subscriptions WHERE id=?', [$subscription]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='subscription.billing_recovered' AND aggregate_id=?", [$subscription]));
    }

    #[DataProvider('savedMethodFailureCases')]
    public function testOnlyAuthoritativeMethodInvalidityDisablesSavedCard(string $suffix, ProviderPaymentFailure $failure, string $expectedStatus): void
    {
        [, , , $renewal] = $this->activeWithSavedCard('renewal-method-' . $suffix);
        $gateway = new FakePaymentProviderGateway();
        $started = $this->collectionIdentity($this->collector($gateway)->collect($renewal, $this->uuid(), new \DateTimeImmutable('2026-02-15T10:00:00Z')));
        $providerId = (string) $this->connection->fetchOne('SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$started['attempt_id']]);
        $gateway->payments[$providerId] = new ProviderPayment($providerId, 'canceled', false, 1000, 'RUB',
            ['payment_id' => $started['payment_id'], 'attempt_id' => $started['attempt_id'], 'invoice_id' => $renewal], null, null,
            new ProviderPaymentMethod('card-renewal-method-' . $suffix, 'bank_card', true), $failure);
        $this->yooKassaReconciliation($gateway)->reconcile(10, $this->uuid());
        self::assertSame($expectedStatus, $this->connection->fetchOne('SELECT status FROM commercial.saved_payment_methods WHERE provider_method_reference=?', ['card-renewal-method-' . $suffix]));
    }

    /** @return iterable<string,array{string,ProviderPaymentFailure,string}> */
    public static function savedMethodFailureCases(): iterable
    {
        yield 'normal decline remains usable' => ['decline', new ProviderPaymentFailure(ProviderPaymentFailure::RETRYABLE, 'insufficient_funds'), 'active'];
        yield 'expired card becomes unusable' => ['expired', new ProviderPaymentFailure(ProviderPaymentFailure::PAYMENT_METHOD_INVALID, 'expired_card', true), 'provider_unusable'];
    }

    public function testUnexpectedFailureOfOneInvoiceDoesNotStopTheBatch(): void
    {
        [, , $brokenSubscription, $broken] = $this->activeWithSavedCard('renewal-batch-broken');
        [, , , $healthy] = $this->activeWithSavedCard('renewal-batch-healthy');
        $gateway = new FakePaymentProviderGateway();
        $gateway->onCreate = static function (ProviderPaymentRequest $request) use ($broken): void {
            if ($request->invoiceId === $broken) throw new \RuntimeException('worker crashed after the request was sent');
        };
        $collector = $this->collector($gateway);
        $now = new \DateTimeImmutable('2026-02-15T10:00:00Z');

        $this->expectIncompleteBatch(fn () => $collector->collectDue($now, 10, $this->uuid()), 1);

        self::assertSame([$broken, $healthy], array_map(static fn (array $call): string => $call[1]->invoiceId, $gateway->createCalls));
        self::assertNotFalse($this->connection->fetchOne('SELECT a.provider_payment_id FROM commercial.payment_attempts a JOIN commercial.payments p ON p.id=a.payment_id WHERE p.invoice_id=? AND a.provider_payment_id IS NOT NULL', [$healthy]));
        $state = $this->collectionState($broken);
        self::assertSame('collecting', $state['state']);
        self::assertSame(0, (int) $state['attempt_count']);
        self::assertSame(1, (int) $state['network_retry_count']);
        self::assertSame('collection_interrupted', $state['last_failure_code']);
        self::assertFalse($this->connection->fetchOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', ['renewal-execution:' . $brokenSubscription]),
            'The session lock must be free after the failure.');

        $gateway->onCreate = null;
        self::assertSame(2, $collector->collectDue($now->modify('+31 seconds'), 10, $this->uuid()));
        $keys = array_values(array_unique(array_map(static fn (array $call): string => $call[1]->providerRequestKey,
            array_filter($gateway->createCalls, static fn (array $call): bool => $call[1]->invoiceId === $broken))));
        self::assertCount(1, $keys, 'An unknown result must be resolved with the original provider key.');
    }

    public function testFailingInvoiceGivesWayToOthersAndBacksOff(): void
    {
        [, , , $broken] = $this->activeWithSavedCard('renewal-starve-broken');
        [, , , $healthy] = $this->activeWithSavedCard('renewal-starve-healthy');
        $gateway = new FakePaymentProviderGateway();
        $gateway->onCreate = static function (ProviderPaymentRequest $request) use ($broken): void {
            if ($request->invoiceId === $broken) throw new \RuntimeException('persistent failure');
        };
        $collector = $this->collector($gateway);
        $now = new \DateTimeImmutable('2026-02-15T10:00:00Z');
        $this->expectIncompleteBatch(fn () => $collector->collectDue($now, 1, $this->uuid()), 1);
        self::assertSame(1, $collector->collectDue($now->modify('+1 hour'), 1, $this->uuid()));
        self::assertSame($healthy, $gateway->createCalls[1][1]->invoiceId);

        $delays = [];
        for ($i = 0; $i < 9; ++$i) {
            $due = new \DateTimeImmutable((string) $this->collectionState($broken)['next_attempt_at']);
            $this->expectIncompleteBatch(fn () => $collector->collectDue($due, 10, $this->uuid()), 1);
            $delays[] = (new \DateTimeImmutable((string) $this->collectionState($broken)['next_attempt_at']))->getTimestamp() - $due->getTimestamp();
        }
        self::assertSame([60, 120, 240, 480, 960, 1920, 3600, 3600, 3600], $delays);
    }

    public function testFailureBeforeTheProviderCallIsDeferredToo(): void
    {
        [, , , $broken] = $this->activeWithSavedCard('renewal-prepare-broken');
        [, , , $healthy] = $this->activeWithSavedCard('renewal-prepare-healthy');
        $this->rejectWrites('payments', 'invoice_id', $broken);
        $gateway = new FakePaymentProviderGateway();
        $now = new \DateTimeImmutable('2026-02-15T10:00:00Z');

        $this->expectIncompleteBatch(fn () => $this->collector($gateway)->collectDue($now, 10, $this->uuid()), 1);

        self::assertSame([$healthy], array_map(static fn (array $call): string => $call[1]->invoiceId, $gateway->createCalls));
        $state = $this->collectionState($broken);
        self::assertSame('ready', $state['state']);
        self::assertSame(1, (int) $state['network_retry_count']);
        self::assertSame($now->getTimestamp() + 30, (new \DateTimeImmutable((string) $state['next_attempt_at']))->getTimestamp());
        self::assertSame(0, $this->collector($gateway)->collectDue($now->modify('+29 seconds'), 10, $this->uuid()));
    }

    public function testUnsupportedSavedMethodWaitsForTheCustomerInsteadOfFailing(): void
    {
        [, , $subscription, $renewal] = $this->activeWithSavedCard('renewal-unsupported');
        $gateway = new FakePaymentProviderGateway();
        $gateway->methods = ['sbp' => false];
        $collector = $this->collector($gateway);
        $dunning = $this->dunning($collector);
        $now = new \DateTimeImmutable('2026-02-15T10:00:00Z');

        self::assertSame(1, $collector->collectDue($now, 10, $this->uuid()));
        self::assertSame('payment_method_required', $this->collectionState($renewal)['state']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.payments WHERE invoice_id=?', [$renewal]));
        // The fixture runs in one transaction with a constant now(); move the state past the method's last change.
        $stateIsNewer = fn () => $this->connection->executeStatement("UPDATE commercial.renewal_collection_states SET updated_at=now() + interval '1 second' WHERE invoice_id=?", [$renewal]);
        $stateIsNewer();
        self::assertSame(0, $dunning->process($now->modify('+1 minute'), 10, $this->uuid())['selected']);
        $this->connection->executeStatement("UPDATE commercial.subscriptions SET grace_until=grace_until + interval '1 day' WHERE id=?", [$subscription]);
        self::assertSame(1, $dunning->process($now->modify('+1 hour'), 10, $this->uuid())['payment_method_required']);
        $stateIsNewer();
        self::assertSame(0, $dunning->process($now->modify('+1 hour 1 minute'), 10, $this->uuid())['selected']);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='subscription.payment_method_required' AND aggregate_id=?", [$renewal]));

        $this->connection->executeStatement("UPDATE commercial.saved_payment_methods SET updated_at=now() + interval '2 seconds' WHERE provider_method_reference='card-renewal-unsupported'");
        $gateway->methods = null;
        self::assertSame(1, $dunning->process($now->modify('+1 hour 2 minutes'), 10, $this->uuid())['started']);
        self::assertSame('collecting', $this->collectionState($renewal)['state']);
        self::assertCount(1, $gateway->createCalls);
    }

    public function testDunningFailureDoesNotStopOtherRetriesOrExhaustion(): void
    {
        [, , , $broken] = $this->activeWithSavedCard('renewal-dunning-broken');
        [, , , $healthy] = $this->activeWithSavedCard('renewal-dunning-healthy');
        [, $account, $abandoned] = $this->activeRenewable('renewal-dunning-abandoned', 'RUB');
        $this->renewalIssuer()->issue($account, $abandoned, $this->uuid());
        $gateway = new FakePaymentProviderGateway();
        $collector = $this->collector($gateway);
        $now = new \DateTimeImmutable('2026-02-15T10:00:00Z');
        foreach ([$broken, $healthy] as $renewal) {
            $gateway->createCancellation = new ProviderPaymentFailure(ProviderPaymentFailure::RETRYABLE, 'insufficient_funds');
            $collector->collect($renewal, $this->uuid(), $now);
        }
        $this->dunning($collector)->process($now, 10, $this->uuid());
        $this->connection->executeStatement("UPDATE commercial.subscriptions SET grace_until=past_due_since WHERE id=?", [$abandoned]);
        $gateway->onCreate = static function (ProviderPaymentRequest $request) use ($broken): void {
            if ($request->invoiceId === $broken) throw new \RuntimeException('persistent failure');
        };

        $this->expectIncompleteBatch(fn () => $this->dunning($collector)->process($now->modify('+61 seconds'), 10, $this->uuid()), 1);

        self::assertSame([$broken, $healthy, $broken, $healthy], array_map(static fn (array $call): string => $call[1]->invoiceId, $gateway->createCalls));
        self::assertSame(1, (int) $this->collectionState($broken)['attempt_count']);
        self::assertSame('expired', $this->connection->fetchOne('SELECT status FROM commercial.subscriptions WHERE id=?', [$abandoned]));
    }

    public function testPendingCollectionIsPolledInTurn(): void
    {
        [, , , $pending] = $this->activeWithSavedCard('renewal-poll-pending');
        [, , , $fresh] = $this->activeWithSavedCard('renewal-poll-fresh');
        $gateway = new FakePaymentProviderGateway();
        $collector = $this->collector($gateway);
        $now = new \DateTimeImmutable('2026-02-15T10:00:00Z');
        self::assertSame(1, $collector->collectDue($now, 1, $this->uuid()));
        self::assertSame(1, $collector->collectDue($now->modify('+1 minute'), 1, $this->uuid()));
        self::assertSame([$pending, $fresh], array_map(static fn (array $call): string => $call[1]->invoiceId, $gateway->createCalls));
        self::assertSame(1, $collector->collectDue($now->modify('+2 minutes'), 1, $this->uuid()));
        self::assertCount(1, $gateway->getCalls);
    }

    /** @return array<string,mixed> */
    private function collectionState(string $invoiceId): array
    {
        $state = $this->connection->fetchAssociative('SELECT * FROM commercial.renewal_collection_states WHERE invoice_id=?', [$invoiceId]);
        self::assertIsArray($state);
        return $state;
    }

    /** @return array{string,string,string,string} */
    private function activeWithSavedCard(string $suffix): array
    {
        [$owner, $account, $profile, , , $subscription] = $this->invoiceContext($suffix, 1, 'month', 'RUB');
        $this->connection->executeStatement('UPDATE commercial.billing_profiles SET contact_name=?, contact_email=? WHERE id=?', ['Billing', $suffix . '@example.test', $profile]);
        $invoice = $this->issuer()->issue($owner, $account, $subscription, $suffix . '-initial', $this->uuid());
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], $suffix . '-payment', $this->uuid());
        $providerId = $this->yooKassaProviderAccount($suffix);
        $accountConfig = new ProviderAccount($providerId, 'yookassa', 'shop-' . $suffix, 'env:YOOKASSA_SECRET_KEY', 'yookassa', 1, 'service', 'full_payment');
        $attempt = $this->attemptBeginner()->beginOrReuse($payment['id'], $providerId, 'bank_card', $this->uuid(), true);
        $this->attemptBinder()->bind($attempt['attempt_id'], 'initial-' . $suffix);
        $this->authoritativeProcessor()->process($accountConfig, new ProviderPayment('initial-' . $suffix, 'succeeded', true, 1000, 'RUB',
            ['payment_id' => $payment['id'], 'attempt_id' => $attempt['attempt_id'], 'invoice_id' => $invoice['id']], null,
            new \DateTimeImmutable('2026-01-15T10:00:00Z'), new ProviderPaymentMethod('card-' . $suffix, 'bank_card', true, 'Visa ** 1111', 'visa', '1111', 12, 2030, 'active')), $this->uuid());
        $renewal = $this->renewalIssuer()->issue($account, $subscription, $this->uuid());
        return [$owner, $account, $subscription, $renewal['id']];
    }

    private function collector(FakePaymentProviderGateway $gateway): CollectRenewalInvoice
    {
        return new CollectRenewalInvoice($this->connection, $this->attemptBeginner(), $this->attemptCompleter(),
            $this->authoritativeProcessor(), $gateway, new PaymentCreator($this->settlement()), $this->renewalLifecycle());
    }

    private function dunning(CollectRenewalInvoice $collector): ProcessRenewalDunning
    {
        return new ProcessRenewalDunning($this->connection, $this->dunningPolicy(), $collector,
            new ExpireSubscription($this->connection, $this->advancement(), 0));
    }

    /** @param array{state:string,invoice_id:string,payment_id?:string,attempt_id?:string} $result
     * @return array{payment_id:string,attempt_id:string}
     */
    private function collectionIdentity(array $result): array
    {
        if (!is_string($result['payment_id'] ?? null) || !is_string($result['attempt_id'] ?? null)) {
            self::fail('Collection did not return payment and attempt identity.');
        }
        return ['payment_id' => $result['payment_id'], 'attempt_id' => $result['attempt_id']];
    }
}
