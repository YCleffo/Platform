<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;

final class RefundConcurrencyTest extends RefundTestCase
{
    public function testPendingRefundReservationPreventsConcurrentStyleOverRefund(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('refund-concurrency');
        $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], 'refund-race-a', $this->uuid());
        $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], 'refund-race-b', $this->uuid());
        try {
            $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], 'refund-race-c', $this->uuid());
            self::fail('Reserved refunds must prevent over-refund.');
        } catch (\DomainException) {
            self::addToAssertionCount(1);
        }
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.refunds WHERE payment_id = ? AND status = 'pending'", [$payment]));
    }

    /** @return iterable<string,array{string}> */
    public static function submissionWrites(): iterable
    {
        foreach (['dispatch', 'uncertain', 'rejected'] as $phase) {
            yield $phase => [$phase];
        }
    }

    #[DataProvider('submissionWrites')]
    public function testSubmissionLocksThePaymentBeforeTheRefundLikeAConcurrentWebhook(string $phase): void
    {
        $name = 'refund-lock-' . bin2hex(random_bytes(8));
        [$owner, $account, $payment, , $line, $provider] = $this->succeededRefundablePayment($name);
        $refund = $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], $name, $this->uuid())['id'];
        $this->approveRefund($refund);
        $this->connection->executeStatement('UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id=(SELECT reviewed_by FROM commercial.refunds WHERE id=?)', [$refund]);
        $this->connection->commit();
        $worker = null;
        try {
            $this->connection->executeStatement("SET lock_timeout='500ms'");
            $this->connection->executeQuery('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$name]);
            $this->connection->beginTransaction();
            if ($phase === 'dispatch') {
                $this->connection->executeQuery('SELECT id FROM commercial.payments WHERE id=? FOR UPDATE', [$payment]);
            }
            $worker = proc_open([PHP_BINARY, __DIR__ . '/race-worker.php', 'submit_refund_lock_order', $refund, $name . '|' . $phase, '0'], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($worker);
            if ($phase !== 'dispatch') {
                $this->waitForLock($name, 'advisory');
                $this->connection->executeQuery('SELECT id FROM commercial.payments WHERE id=? FOR UPDATE', [$payment]);
                $this->connection->executeQuery('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$name]);
            }
            $this->waitForLock($name, 'transactionid');
            // A verified webhook owns the payment first. Submission must not own the refund
            // while its balance trigger waits for that payment.
            $this->connection->executeQuery('SELECT id FROM commercial.refunds WHERE id=? FOR UPDATE', [$refund]);
            $this->connection->commit();
            $errors = stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($worker), (string) $errors);
            $worker = null;
            self::assertSame($phase === 'rejected' ? 'canceled' : 'pending', $this->connection->fetchOne('SELECT status FROM commercial.refunds WHERE id=?', [$refund]));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->executeQuery('SELECT pg_advisory_unlock_all()');
            if (is_resource($worker)) {
                proc_close($worker);
            }
            $this->connection->executeStatement('RESET lock_timeout');
            $this->connection->executeStatement("UPDATE commercial.refunds SET status='canceled', completed_at=now() WHERE id=? AND status='pending'", [$refund]);
            $this->connection->executeStatement("UPDATE commercial.payment_provider_accounts SET status='disabled', updated_at=now() WHERE id=?", [$provider]);
            $this->connection->beginTransaction();
        }
    }

    private function waitForLock(string $worker, string $event): void
    {
        $deadline = microtime(true) + 10;
        do {
            $this->connection->executeQuery('SELECT pg_stat_clear_snapshot()');
            $waiting = $this->connection->fetchOne("SELECT 1 FROM pg_stat_activity WHERE application_name=? AND wait_event_type='Lock' AND wait_event=?", [$worker, $event]);
            if ($waiting !== false) {
                return;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        self::fail('The refund worker must reach the ' . $event . ' lock boundary.');
    }
}
