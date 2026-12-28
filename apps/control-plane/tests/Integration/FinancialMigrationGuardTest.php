<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Migrations\Version20261227000300;
use ControlPlane\Migrations\Version20261227000400;
use ControlPlane\Migrations\Version20261228000100;
use ControlPlane\Migrations\Version20261228000600;
use ControlPlane\Migrations\Version20261228000700;
use ControlPlane\Tests\Support\FakeRefundProviderGateway;
use ControlPlane\Refund\Application\ReviewRefund;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\Version;

final class FinancialMigrationGuardTest extends RefundTestCase
{
    public function testDowngradePreservesUnresolvedProviderEvidence(): void
    {
        [$owner, $account, $payment, , $line, , $reference] = $this->succeededRefundablePayment('guard-late-conflict');
        $id = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'guard-late-conflict', $this->uuid())['id'];
        $actor = $this->integrationOperator('payment')->id();
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved', reviewed_by=?,
            reviewed_at=now()-interval '25 hours', last_error_code='refund_manual_review' WHERE id=?", [$actor, $id]);
        $submission = $this->refundSubmission(new FakeRefundProviderGateway());
        $submission->closeMissing($actor, $id, $this->uuid());
        $success = new \ControlPlane\Payment\Provider\ProviderRefund('late', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        try {
            $submission->processAuthoritative($this->refundMerchant($id), $success, $this->uuid());
            self::fail('The provider conflict needs manual review.');
        } catch (\DomainException) {
            self::addToAssertionCount(1);
        }
        $this->assertDowngradeRefused([Version20261228000700::class], 'Cannot discard late refund evidence.');
    }

    public function testDowngradeCannotDiscardTheWindowOfAnUnconfirmedRefund(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('guard-refund-window');
        $id = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'guard-refund-window', $this->uuid())['id'];
        $this->approveRefund($id);
        $gateway = new FakeRefundProviderGateway();
        $gateway->createFailure = \ControlPlane\Payment\Provider\PaymentProviderException::uncertain();
        try {
            $this->refundSubmission($gateway)->submit($id, $this->uuid());
            self::fail('The provider did not return a confirmed result.');
        } catch (\ControlPlane\Payment\Provider\PaymentProviderException $error) {
            self::assertTrue($error->retryable);
        }
        $this->assertDowngradeRefused([Version20261228000600::class], 'Cannot discard unconfirmed refund dispatch deadlines.');
    }

    public function testDowngradePreservesAnExplicitCustomerRejectionReason(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('guard-reason');
        $request = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'guard-reason', $this->uuid());
        (new ReviewRefund($this->connection))->decide($this->integrationOperator('payment')->id(), $request['id'], false, $this->uuid(), 'Customer explanation');
        $this->assertDowngradeRefused([Version20261228000100::class], 'Cannot discard public refund rejection explanations.');
        self::assertSame('Customer explanation', $this->refundReader()->one($owner, $account, $request['id'])['customer_rejection_reason']);
    }

    public function testDowngradePreservesARefundRequestAndRollsBackTheEarlierStep(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('guard-refund');
        $request = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'guard-refund', $this->uuid());

        $this->assertDowngradeRefused(
            [Version20261228000100::class, Version20261227000400::class, Version20261227000300::class],
            'Cannot discard refund requests and review decisions.',
        );
        self::assertSame('requested', $this->refundReader()->one($owner, $account, $request['id'])['review_status']);
        self::assertSame(1, $this->connection->fetchOne(
            'SELECT count(*) FROM commercial.payment_attempts WHERE payment_id = ? AND observed_provider_payment_id IS NULL', [$payment],
        ));
    }

    public function testDowngradePreservesAnUnreconciledProviderReference(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('guard-observation');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'guard-observation', $this->uuid());
        $attempt = $this->connection->fetchOne("INSERT INTO commercial.payment_attempts
            (payment_id, provider_account_id, method_type, provider_request_key, reconciliation_status, observed_provider_payment_id)
            VALUES (?, ?, 'sbp', 'guard-observation', 'pending_reconciliation', 'confirmed-reference') RETURNING id",
            [$payment['id'], $this->yooKassaProviderAccount()]);
        self::assertIsString($attempt);

        $this->assertDowngradeRefused([Version20261227000400::class], 'Reconcile observed payments before downgrading.');
        self::assertSame('confirmed-reference', $this->connection->fetchOne(
            'SELECT observed_provider_payment_id FROM commercial.payment_attempts WHERE id = ?', [$attempt],
        ));
    }

    /** @param list<class-string> $migrations */
    private function assertDowngradeRefused(array $migrations, string $reason): void
    {
        $factory = DependencyFactory::fromConnection(
            new ConfigurationArray(['migrations' => $migrations]),
            new ExistingConnection($this->connection),
        );
        $versions = array_map(static fn(string $name): Version => new Version($name), $migrations);
        // Flush deferred constraints as a committed fixture would, before the first ALTER TABLE.
        $this->connection->executeStatement('SET CONSTRAINTS ALL IMMEDIATE');
        $plan = $factory->getMigrationPlanCalculator()->getPlanForVersions($versions, Direction::DOWN);
        $ledger = 'SELECT version FROM public.doctrine_migration_versions ORDER BY version';
        $before = $this->connection->fetchFirstColumn($ledger);
        try {
            $factory->getMigrator()->migrate($plan, (new MigratorConfiguration())->setAllOrNothing(true));
            self::fail('A downgrade would have discarded financial records.');
        } catch (AbortMigration|DriverException $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
        self::assertSame($before, $this->connection->fetchFirstColumn($ledger));
    }
}
