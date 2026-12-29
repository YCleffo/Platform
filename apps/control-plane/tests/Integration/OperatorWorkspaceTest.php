<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Catalog\Authorization\CatalogOperator;
use ControlPlane\Identity\Application\OperatorAccess;
use ControlPlane\Identity\Application\AuthFailure;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Infrastructure\Http\OperatorWorkspaceController;
use ControlPlane\Infrastructure\Http\CorrelationIdSubscriber;
use ControlPlane\Infrastructure\Http\FinancialReviewController;
use ControlPlane\Infrastructure\Scheduler\OperationalStatus;
use ControlPlane\Payment\Provider\ProviderPayment;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Payment\Provider\YooKassa\EnvPaymentProviderSecretResolver;
use ControlPlane\Payment\Provider\YooKassa\YooKassaApi;
use ControlPlane\Payment\Provider\YooKassa\YooKassaRefundGateway;
use ControlPlane\Privacy\ControlPrivacyOperator;
use ControlPlane\Privacy\ControlProviderEgressPolicy;
use ControlPlane\Refund\Application\ReconcileRefunds;
use ControlPlane\Refund\Application\ReviewRefund;
use ControlPlane\Tests\Support\FakePaymentProviderGateway;
use ControlPlane\Tests\Support\FakeRefundProviderGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class OperatorWorkspaceTest extends RefundTestCase
{
    public function testRejectRefundAcceptsOnlyTheDedicatedCustomerReasonAndKeepsOldClientsCompatible(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('review-reason-api');
        $actor = $this->integrationOperator('payment');
        $writer = new FinancialReviewController(new ReviewRefund($this->connection), $this->yooKassaReconciliation(new FakePaymentProviderGateway()),
            $this->authSecurityService(), $this->refundSubmission(new FakeRefundProviderGateway()));
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken($actor, 'main'));
        $container = new Container();
        $container->set('security.token_storage', $tokens);
        $writer->setContainer($container);
        foreach (['', '{}', '{"customerReason":"Refund not applicable"}'] as $body) {
            $id = $this->refundCreator()->create($owner, $account, $payment, [
                ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
            ], $this->uuid(), $this->uuid())['id'];
            foreach (['[]', '{"customerReason":null}', '{"customerReason":" "}', '{"customerReason":"Public","comment":"Private"}'] as $invalid) {
                $request = Request::create('/', 'POST', content: $invalid);
                $request->attributes->set(CorrelationIdSubscriber::ATTRIBUTE, $this->uuid());
                try {
                    $writer->reject($id, $request);
                    self::fail('An invalid or mixed review body must not be accepted.');
                } catch (\InvalidArgumentException) {
                    self::assertSame('requested', $this->refundReader()->one($owner, $account, $id)['review_status']);
                }
            }
            $request = Request::create('/', 'POST', content: $body);
            $request->attributes->set(CorrelationIdSubscriber::ATTRIBUTE, $this->uuid());
            self::assertSame(200, $writer->reject($id, $request)->getStatusCode());
            $row = $this->refundReader()->one($owner, $account, $id);
            self::assertSame(str_contains($body, 'customerReason') ? 'Refund not applicable' : null, $row['customer_rejection_reason']);
            self::assertStringNotContainsString('review_rejected', json_encode($row, JSON_THROW_ON_ERROR));
        }
    }

    public function testFinanceQueuesAndSensitiveActionsUseLiveGrantsAndProviderEvidence(): void
    {
        [$owner, $account, $payment, , $line, $provider] = $this->succeededRefundablePayment('review-finance');
        $refund = $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], 'review-operator', $this->uuid());
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('manual-payment');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'review-payment', $this->uuid());
        $attempt = $this->attemptBeginner()->begin($payment['id'], $provider, 'sbp', $this->uuid())['attempt_id'];
        $this->connection->executeStatement("UPDATE commercial.payment_attempts SET reconciliation_status='manual_review' WHERE id=?", [$attempt]);
        $actor = $this->integrationOperator('payment');
        $reader = $this->controller($actor->id());
        $queues = ['refundRequests' => $refund['id'], 'paymentReconciliations' => $attempt];
        foreach ($queues as $method => $id) {
            $response = $reader->$method(Request::create('/?limit=50&offset=0'));
            $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $rows = array_column($data['items'], null, 'id');
            self::assertArrayHasKey($id, $rows);
            self::assertEqualsCanonicalizing(['id', 'payment_id', 'account_name', 'status', 'created_at', 'currency', 'amount_minor'], array_keys($rows[$id]));
            self::assertGreaterThan(0, $data['total']);
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
        $gateway = new FakePaymentProviderGateway();
        $gateway->payments['manual-match'] = new ProviderPayment('manual-match', 'succeeded', true, 1000, 'RUB',
            ['payment_id' => $payment['id'], 'attempt_id' => $attempt, 'invoice_id' => $invoice['id']], null, new \DateTimeImmutable());
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken($actor, 'main'));
        $container = new Container();
        $container->set('security.token_storage', $storage);
        $writer = new FinancialReviewController(new ReviewRefund($this->connection), $this->yooKassaReconciliation($gateway),
            $this->authSecurityService(), $this->refundSubmission(new FakeRefundProviderGateway()));
        $writer->setContainer($container);
        $request = Request::create('/', 'POST');
        $request->attributes->set(CorrelationIdSubscriber::ATTRIBUTE, $this->uuid());
        $response = $writer->approve($refund['id'], $request);
        self::assertSame('approved', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['review_status']);
        $request = Request::create('/', 'POST', content: '{"providerPaymentId":"manual-match"}');
        $request->attributes->set(CorrelationIdSubscriber::ATTRIBUTE, $this->uuid());
        $response = $writer->reconcile($attempt, $request);
        self::assertSame(1, json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['completed']);
        self::assertSame([], $gateway->createCalls);
        foreach ($queues as $method => $id) {
            $result = json_decode((string) $reader->$method(Request::create('/'))->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertNotContains($id, array_column($result['items'], 'id'));
        }
        $this->connection->executeStatement('UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id=?', [$actor->id()]);
        foreach (array_keys($queues) as $method) {
            try {
                $reader->$method(Request::create('/'));
                self::fail('Revoked grant must not read the queue.');
            } catch (AccessDeniedException) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(AccessDeniedException::class);
        $writer->reconcile($attempt, $request);
    }

    /** @return iterable<string,array{string}> */
    public static function lookupRaces(): iterable
    {
        yield 'no competing evidence' => ['none'];
        yield 'webhook identified the request' => ['webhook'];
        yield 'operator verified the request' => ['operator'];
    }

    #[DataProvider('lookupRaces')]
    public function testExpiredRefundAfterCompleteListSearchStaysReservedAndIsNotResubmitted(string $race): void
    {
        [$owner, $account, $payment, , $line, , $providerPayment] = $this->succeededRefundablePayment('refund-search');
        $id = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'refund-search', $this->uuid())['id'];
        $actor = $this->integrationOperator('payment');
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved',
            reviewed_at=now()-interval '24 hours 1 second', reviewed_by=? WHERE id=?", [$actor->id(), $id]);
        $calls = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$calls, $providerPayment, $race, $id, $actor): MockResponse {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $calls[] = [$method, parse_url($url, PHP_URL_PATH), $query['payment_id'] ?? null, $query['cursor'] ?? null];
            if (isset($query['cursor']) && $race !== 'none') {
                $other = new FakeRefundProviderGateway();
                $other->refunds['verified'] = new ProviderRefund('verified', $providerPayment, 'pending', 1000, 'RUB', null, $id);
                $concurrent = $this->refundSubmission($other);
                if ($race === 'operator') {
                    $this->connection->executeStatement("UPDATE commercial.refunds SET last_error_code='refund_manual_review' WHERE id=?", [$id]);
                    $concurrent->review($actor->id(), $id, 'verified', $this->uuid());
                } else {
                    $concurrent->processAuthoritative($this->refundMerchant($id), $other->refunds['verified'], $this->uuid());
                }
            }
            $page = isset($query['cursor']) ? ['items' => []] : ['items' => [
                ['payment_id' => $providerPayment, 'id' => 'unrelated', 'description' => 'Other refund'],
            ], 'next_cursor' => 'second'];
            return new MockResponse(json_encode(['type' => 'list'] + $page, JSON_THROW_ON_ERROR));
        });
        $gateway = new YooKassaRefundGateway(new YooKassaApi($client, new EnvPaymentProviderSecretResolver(),
            new ControlProviderEgressPolicy(['yookassa' => [
                'status' => 'allowed', 'country' => 'RU', 'purposes' => ['refund'],
                'data_categories' => ['payment_reference', 'billing_contact'], 'evidence_reference' => 'fixture',
            ]])));
        $submission = $this->refundSubmission($gateway);
        $scheduler = new ReconcileRefunds($this->connection, $submission);
        self::assertSame(1, $scheduler->reconcile(100, $this->uuid())['pending']);
        $checked = $this->connection->fetchFirstColumn("SELECT occurred_at FROM commercial.audit_events
            WHERE resource_type='refund' AND resource_id=? AND action='refund.lookup.marker_not_found'", [$id]);
        if ($race !== 'none') {
            self::assertSame([], $checked);
            self::assertSame(['provider_refund_id' => 'verified', 'last_error_code' => null],
                $this->connection->fetchAssociative('SELECT provider_refund_id, last_error_code FROM commercial.refunds WHERE id=?', [$id]));
            return;
        }
        self::assertSame(0, $scheduler->reconcile(100, $this->uuid())['selected']);
        self::assertFalse($submission->submit($id, $this->uuid()));
        $reader = $this->controller($actor->id());
        $response = $reader->refundRequests(Request::create('/?limit=100'));
        $rows = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'];
        $row = array_column($rows, null, 'id')[$id];
        self::assertSame('manual_review', $row['status']);
        self::assertTrue($row['can_close_missing']);
        foreach (['requested_by', 'reviewed_by', 'last_error_code', 'provider_refund_id', 'provider_request_key'] as $private) {
            self::assertArrayNotHasKey($private, $row);
        }
        self::assertCount(1, $checked);
        self::assertSame((new \DateTimeImmutable($checked[0]))->getTimestamp(), (new \DateTimeImmutable($row['marker_not_found_at']))->getTimestamp());
        self::assertArrayNotHasKey('marker_not_found_at', $this->refundReader()->one($owner, $account, $id));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertStringNotContainsString($providerPayment, (string) $response->getContent());
        self::assertSame(1000, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
        self::assertSame([
            ['GET', '/v3/refunds', $providerPayment, null],
            ['GET', '/v3/refunds', $providerPayment, 'second'],
        ], $calls);
    }

    public function testManualRefundQueueVerifiesTheOriginalShopAndAcceptsOnlyAReference(): void
    {
        [$owner, $account, $payment, , $line, , $providerPayment] = $this->succeededRefundablePayment('operator-refund');
        $id = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'review-refund', $this->uuid())['id'];
        $this->approveRefund($id);
        $metrics = new OperationalStatus($this->connection);
        $baseline = $metrics->financialBacklog()['refundReviewCount'];
        $this->connection->executeStatement("UPDATE commercial.refunds SET last_error_code='refund_manual_review' WHERE id=?", [$id]);
        self::assertSame($baseline + 1, $metrics->financialBacklog()['refundReviewCount']);
        $actor = $this->integrationOperator('payment');
        $reader = $this->controller($actor->id());
        $queue = static function () use ($reader): array {
            $result = $reader->refundRequests(Request::create('/?limit=100'));
            return array_column(json_decode((string) $result->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'], 'status', 'id');
        };
        self::assertSame('manual_review', $queue()[$id]);
        $old = json_decode((string) $reader->refundRequests(Request::create('/?limit=100'))->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNull(array_column($old['items'], 'marker_not_found_at', 'id')[$id]);
        self::assertFalse(array_column($old['items'], 'can_close_missing', 'id')[$id]);
        $gateway = new FakeRefundProviderGateway();
        $gateway->refunds['different'] = new ProviderRefund('different', $providerPayment, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $this->uuid());
        $gateway->refunds['match'] = new ProviderRefund('match', $providerPayment, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        $writer = new FinancialReviewController(new ReviewRefund($this->connection), $this->yooKassaReconciliation(new FakePaymentProviderGateway()),
            $this->authSecurityService(), $this->refundSubmission($gateway));
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken($actor, 'main'));
        $container = new Container();
        $container->set('security.token_storage', $tokens);
        $writer->setContainer($container);
        $verify = function (array $body) use ($writer, $id): array {
            $request = Request::create('/', 'POST', content: json_encode($body, JSON_THROW_ON_ERROR));
            $request->attributes->set(CorrelationIdSubscriber::ATTRIBUTE, $this->uuid());
            return json_decode((string) $writer->reconcileRefund($id, $request)->getContent(), true, flags: JSON_THROW_ON_ERROR);
        };
        foreach ([['providerRefundId' => 'match', 'status' => 'succeeded'], ['providerRefundId' => 'different']] as $invalid) {
            try {
                $verify($invalid);
                self::fail('The operator cannot choose the outcome or settle a different refund.');
            } catch (\InvalidArgumentException|\DomainException) {
                self::assertSame(['status' => 'pending', 'provider_refund_id' => null, 'last_error_code' => 'refund_manual_review'],
                    $this->connection->fetchAssociative('SELECT status,provider_refund_id,last_error_code FROM commercial.refunds WHERE id=?', [$id]));
                self::assertArrayHasKey($id, $queue());
            }
        }
        self::assertSame(['id' => $id, 'status' => 'succeeded'], $verify(['providerRefundId' => 'match']));
        self::assertArrayNotHasKey($id, $queue());
        self::assertSame($baseline, $metrics->financialBacklog()['refundReviewCount']);
        self::assertSame([], $gateway->createCalls);
        self::assertCount(2, $gateway->getCalls);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.audit_events
            WHERE action='refund.reconciled' AND resource_id=? AND actor_id=?", [$id, $actor->id()]));
        $this->connection->executeStatement('UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id=?', [$actor->id()]);
        $this->expectException(AccessDeniedException::class);
        $verify(['providerRefundId' => 'match']);
    }

    public function testOperatorMustReauthenticateAndCannotSupplyTheResultOfAnAbsenceCheck(): void
    {
        [$owner, $account, $payment, , $line, , $providerPayment] = $this->succeededRefundablePayment('absence-api');
        $id = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'absence-api', $this->uuid())['id'];
        $actor = $this->integrationOperator('payment');
        $this->connection->executeStatement("UPDATE commercial.refunds SET last_error_code='refund_manual_review',
            review_status='approved', reviewed_at=now()-interval '25 hours', reviewed_by=? WHERE id=?", [$actor->id(), $id]);
        $gateway = new FakeRefundProviderGateway();
        $writer = new FinancialReviewController(new ReviewRefund($this->connection), $this->yooKassaReconciliation(new FakePaymentProviderGateway()),
            $this->authSecurityService(), $this->refundSubmission($gateway));
        $tokens = new TokenStorage();
        $container = new Container();
        $container->set('security.token_storage', $tokens);
        $writer->setContainer($container);
        $request = Request::create('/', 'POST', content: '{}');
        $request->attributes->set(CorrelationIdSubscriber::ATTRIBUTE, $this->uuid());
        $tokens->setToken(new UsernamePasswordToken(new ControlUserPrincipal($actor->id(), 'operator@example.test', '!'), 'main'));
        try {
            $writer->closeMissingRefund($id, $request);
            self::fail('A financial grant alone cannot authorize the release.');
        } catch (AuthFailure) {
            self::assertOnlyRefundLists($gateway, 0);
        }
        $tokens->setToken(new UsernamePasswordToken($actor, 'main'));
        try {
            $writer->closeMissingRefund($id, Request::create('/', 'POST', content: '{"status":"canceled"}'));
            self::fail('The operator cannot provide an outcome.');
        } catch (\InvalidArgumentException) {
            self::assertOnlyRefundLists($gateway, 0);
        }
        $response = $writer->closeMissingRefund($id, $request);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(['id' => $id, 'status' => 'canceled'], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(1, $gateway->listCalls);

        $late = new ProviderRefund('late-success-api', $providerPayment, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        $gateway->refunds[$late->id] = $late;
        try {
            $this->refundSubmission($gateway)->processAuthoritative($this->refundMerchant($id), $late, $this->uuid());
            self::fail('A late payment needs independent review.');
        } catch (\DomainException) {
            self::addToAssertionCount(1);
        }
        $queue = function (string $operator): array {
            $page = $this->controller($operator)->refundRequests(Request::create('/?limit=100'));
            return array_column(json_decode((string) $page->getContent(), true, flags: JSON_THROW_ON_ERROR)['items'], null, 'id');
        };
        $case = $queue($actor->id())[$id];
        self::assertSame('manual_review', $case['status']);
        self::assertTrue($case['late_provider_conflict']);
        self::assertTrue($case['can_resolve_late']);
        self::assertFalse($case['can_close_missing']);
        self::assertStringNotContainsString('late-success-api', json_encode($case, JSON_THROW_ON_ERROR));
        $this->connection->executeStatement("INSERT INTO commercial.financial_operators(control_user_id,authorization_reference) VALUES (?,'urn:own-refund')", [$owner]);
        self::assertFalse($queue($owner)[$id]['can_resolve_late']);
        $tokens->setToken(new UsernamePasswordToken(new ControlUserPrincipal($actor->id(), 'operator@example.test', '!'), 'main'));
        try {
            $writer->resolveLateRefund($id, $request);
            self::fail('A financial grant alone cannot reconcile a late success.');
        } catch (AuthFailure) {
            self::assertOnlyRefundLists($gateway, 1);
        }
        $tokens->setToken(new UsernamePasswordToken($actor, 'main'));
        try {
            $writer->resolveLateRefund($id, Request::create('/', 'POST', content: '{"providerRefundId":"late-success-api"}'));
            self::fail('An operator cannot select a late payment by hand.');
        } catch (\InvalidArgumentException) {
            self::assertOnlyRefundLists($gateway, 1);
        }
        $response = $writer->resolveLateRefund($id, $request);
        $settled = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('succeeded', $settled['status']);
        self::assertNotSame($id, $settled['id']);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame($response->getContent(), $writer->resolveLateRefund($id, $request)->getContent());
        self::assertSame(2, $gateway->listCalls);
        self::assertSame([], $gateway->createCalls);
        self::assertArrayNotHasKey($id, $queue($actor->id()));
    }

    private static function assertOnlyRefundLists(FakeRefundProviderGateway $gateway, int $lists): void
    {
        self::assertSame($lists, $gateway->listCalls);
        self::assertSame([], $gateway->createCalls);
        self::assertSame([], $gateway->getCalls);
    }

    private function controller(string $id): OperatorWorkspaceController
    {
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken(new ControlUserPrincipal($id, 'operator@example.test', '!'), 'main'));
        $container = new Container();
        $container->set('security.token_storage', $storage);
        $privacy = new ControlPrivacyOperator($this->connection);
        $controller = new OperatorWorkspaceController(
            $this->connection,
            $privacy,
            new OperatorAccess($this->connection, $privacy, new CatalogOperator($this->connection)),
        );
        $controller->setContainer($container);
        return $controller;
    }

    public function testCustomerSessionDoesNotImplyOperatorAuthorization(): void
    {
        $response = $this->controller($this->user())->me(Request::create('/api/control/operator/me', server: ['HTTP_ACCEPT_LANGUAGE' => 'ru-RU']));
        self::assertSame('ru', $response->headers->get('Content-Language'));
        self::assertSame('Требуются права оператора.', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']['message']);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('operator_authorization_required', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testCatalogCapabilityIsIndependentAndRevocable(): void
    {
        $id = $this->user();
        $this->connection->executeStatement(
            'INSERT INTO commercial.catalog_operators (control_user_id, authorization_reference) VALUES (?, ?)',
            [$id, 'urn:test:catalog'],
        );
        $controller = $this->controller($id);
        $data = json_decode((string) $controller->me(Request::create('/api/control/operator/me'))->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($data['privacy']);
        self::assertFalse($data['finance']);
        self::assertTrue($data['catalog']);
        $this->connection->executeStatement('DELETE FROM commercial.catalog_operators WHERE control_user_id=?', [$id]);
        $response = $controller->me(Request::create('/api/control/operator/me'));
        self::assertSame(403, $response->getStatusCode());
        $denied = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('operator_authorization_required', $denied['error']['code']);
        self::assertArrayNotHasKey('user', $denied);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testPrivacyAndFinanceCapabilitiesRemainIndependentAndRevocable(): void
    {
        $id = $this->user();
        $this->connection->executeStatement('INSERT INTO commercial.privacy_operators (control_user_id, authorization_reference) VALUES (?, ?)', [$id, 'urn:test:privacy']);
        $controller = $this->controller($id);
        $response = $controller->me(Request::create('/api/control/operator/me'));
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($data['privacy']);
        self::assertFalse($data['finance']);
        self::assertSame($id, $data['user']['id']);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->connection->executeStatement('DELETE FROM commercial.privacy_operators WHERE control_user_id=?', [$id]);
        $this->expectException(AccessDeniedException::class);
        $controller->requests(Request::create('/?limit=25&offset=0'));
    }

    public function testPrivacyDirectoriesAreAuthorizedPaginatedAndDoNotExposeEvidence(): void
    {
        $id = $this->user();
        $this->connection->executeStatement('INSERT INTO commercial.privacy_operators (control_user_id, authorization_reference) VALUES (?, ?)', [$id, 'urn:test:privacy']);
        $controller = $this->controller($id);
        foreach (['requests', 'incidents'] as $method) {
            $response = $controller->$method(Request::create('/?limit=10&offset=0'));
            $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($data['items']);
            self::assertIsInt($data['total']);
            self::assertLessThanOrEqual(10, count($data['items']));
            self::assertStringNotContainsString('identity_evidence_reference', (string) $response->getContent());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
        $this->expectException(AccessDeniedException::class);
        $controller->compensations(Request::create('/'));
    }

    public function testDirectoriesRejectOversizedPageBeforeQuery(): void
    {
        $id = $this->user();
        $this->connection->executeStatement('INSERT INTO commercial.privacy_operators (control_user_id, authorization_reference) VALUES (?, ?)', [$id, 'urn:test:privacy']);
        $this->expectException(\InvalidArgumentException::class);
        $this->controller($id)->requests(Request::create('/?limit=101'));
    }

    public function testFinancialDirectoryUsesTheActualPlanChangeSchemaAndLiveAuthorization(): void
    {
        $id = $this->user();
        $this->connection->executeStatement('INSERT INTO commercial.financial_operators (control_user_id, authorization_reference) VALUES (?, ?)', [$id, 'urn:test:finance']);
        $controller = $this->controller($id);
        $capabilities = json_decode((string) $controller->me(Request::create('/api/control/operator/me'))->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($capabilities['finance']);
        self::assertFalse($capabilities['privacy']);
        $response = $controller->compensations(Request::create('/?limit=10&offset=0'));
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data['items']);
        self::assertIsInt($data['total']);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->connection->executeStatement('UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id=?', [$id]);
        $this->expectException(AccessDeniedException::class);
        $controller->compensations(Request::create('/'));
    }
}
