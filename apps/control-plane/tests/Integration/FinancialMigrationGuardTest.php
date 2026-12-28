<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Migrations\Version20261227000300;
use ControlPlane\Migrations\Version20261227000400;
use ControlPlane\Migrations\Version20261228000100;
use ControlPlane\Migrations\Version20261228000300;
use ControlPlane\Migrations\Version20261228000500;
use ControlPlane\Migrations\Version20261228000600;
use ControlPlane\Migrations\Version20261228000700;
use ControlPlane\Migrations\Version20261228000800;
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
    public function testDowngradeCannotLeaveOperatorIdentityWritable(): void
    {
        $this->connection->executeStatement('GRANT UPDATE (control_user_id) ON commercial.privacy_operators TO CURRENT_USER');
        $this->assertDowngradeRefused([Version20261228000800::class], 'Revoke column-level UPDATE on operator identities');
    }

    public function testUpgradeBackfillsUncertainDispatchAndDeduplicatesPriorConflictEvidence(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('upgrade-history', 4);
        $create = fn (string $key): string => $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], $key, $this->uuid())['id'];
        $closed = $create('upgrade-closed');
        $recent = $create('upgrade-recent');
        $retried = $create('upgrade-retried');
        $unsent = $create('upgrade-unsent');
        $actor = $this->integrationOperator('payment')->id();
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved', reviewed_by=?,
            reviewed_at=now()-interval '25 hours', last_error_code='refund_manual_review' WHERE id=?", [$actor, $closed]);
        $this->refundSubmission(new FakeRefundProviderGateway())->closeMissing($actor, $closed, $this->uuid());

        $newFactory = fn (): DependencyFactory => DependencyFactory::fromConnection(
            new ConfigurationArray(['migrations' => [
                Version20261228000100::class, Version20261228000300::class, Version20261228000500::class,
                Version20261228000600::class, Version20261228000700::class,
            ]]),
            new ExistingConnection($this->connection),
        );
        $factory = $newFactory();
        $atomic = (new MigratorConfiguration())->setAllOrNothing(true);
        $this->connection->executeStatement('SET CONSTRAINTS ALL IMMEDIATE');
        $downgrade = $factory->getMigrationPlanCalculator()->getPlanUntilVersion(new Version(Version20261228000100::class));
        $factory->getMigrator()->migrate($downgrade, $atomic);
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved', reviewed_by=?,
            reviewed_at=now()-interval '4 hours', last_attempted_at=now()-interval '3 hours' WHERE id=?", [$actor, $recent]);
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved', reviewed_by=?,
            reviewed_at=now()-interval '30 hours', last_attempted_at=now()-interval '1 hour' WHERE id=?", [$actor, $retried]);
        foreach ([2, 1] as $hours) {
            $this->connection->executeStatement("INSERT INTO commercial.audit_events
                (occurred_at,actor_type,commercial_account_id,action,resource_type,resource_id,correlation_id,outcome)
                VALUES(now()-? * interval '1 hour','system',?,'refund.late_provider_conflict','refund',?,?,'failure')",
                [$hours, $account, $closed, $this->uuid()]);
        }
        $this->connection->executeStatement('SET CONSTRAINTS ALL DEFERRED');
        // Doctrine freezes each migration instance after execution.
        $factory = $newFactory();
        $plans = $factory->getMigrationPlanCalculator();
        $latest = new Version(Version20261228000700::class);
        $upgrade = $plans->getPlanUntilVersion($latest);
        self::assertCount(4, $upgrade);
        $factory->getMigrator()->migrate($upgrade, $atomic);

        self::assertTrue($this->connection->fetchOne("SELECT missing_check_after=now()+interval '24 hours' FROM commercial.refunds WHERE id=?", [$recent]));
        self::assertTrue($this->connection->fetchOne("SELECT missing_check_after=last_attempted_at+interval '24 hours' FROM commercial.refunds WHERE id=?", [$retried]));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.refunds WHERE id IN (?,?) AND missing_check_after IS NULL', [$closed, $unsent]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.refund_late_conflicts
            WHERE refund_id=? AND provider_refund_id IS NULL AND observed_at=now()-interval '2 hours'", [$closed]));
        self::assertCount(0, $plans->getPlanUntilVersion($latest));
    }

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
