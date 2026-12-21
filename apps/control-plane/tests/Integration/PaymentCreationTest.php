<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class PaymentCreationTest extends PaymentTestCase
{
    public function testIssuedInvoiceCreatesServerDerivedPendingPaymentAndSafeReadModel(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedInvoiceContext('payment-create', 3);

        $created = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'payment-create-key', $this->uuid());

        self::assertSame($invoice['id'], $created['invoice_id']);
        self::assertSame('pending', $created['status']);
        self::assertSame('USD', $created['currency']);
        self::assertSame(3000, $created['amount_minor']);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.audit_events WHERE action = 'payment.created' AND resource_id = ?", [$created['id']]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type = 'payment.created' AND aggregate_id = ?", [$created['id']]));
        $view = $this->paymentReader()->get($owner, $account, $created['id']);
        self::assertSame([], $view['attempts']);
        self::assertSame(0, $view['refundable_minor']);
        self::assertSame(0, $view['refunded_minor']);
        self::assertArrayNotHasKey('provider_request_key', $view);
    }

    public function testCreationIsIdempotentNaturalDuplicateSafeAndAuthorized(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedInvoiceContext('payment-idempotency');
        $creator = $this->paymentCreator();
        $first = $creator->create($owner, $account, $invoice['id'], 'payment-same-key', $this->uuid());
        self::assertSame($first, $creator->create($owner, $account, $invoice['id'], 'payment-same-key', $this->uuid()));
        self::assertSame($first, $creator->create($owner, $account, $invoice['id'], 'payment-other-key', $this->uuid()));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.payments WHERE invoice_id = ?', [$invoice['id']]));

        $technical = $this->user('payment-technical@example.test');
        $this->connection->executeStatement("INSERT INTO commercial.commercial_account_memberships (control_user_id, commercial_account_id, role) VALUES (?, ?, 'technical')", [$technical, $account]);
        try {
            $creator->create($technical, $account, $invoice['id'], 'payment-denied', $this->uuid());
            self::fail('Payment creation without billing.manage must be denied.');
        } catch (AccessDeniedException) {
            self::addToAssertionCount(1);
        }

        [$otherOwner, $otherAccount, , , , , $otherInvoice] = $this->issuedInvoiceContext('payment-key-reuse');
        try {
            $creator->create($otherOwner, $otherAccount, $otherInvoice['id'], 'payment-same-key', $this->uuid());
            self::fail('A payment idempotency key must not cross resources.');
        } catch (\DomainException) {
            self::addToAssertionCount(1);
        }
    }

    public function testProviderReturnReadsOnlyTheCurrentBillingMembersPayment(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedInvoiceContext('payment-return');
        $created = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'return-key', $this->uuid());
        $reader = $this->paymentReader();
        $expected = ['payment_id' => $created['id'], 'account_id' => $account, 'status' => 'pending'];
        self::assertSame($expected, $reader->returnStatus($owner, $created['id']));
        $member = $this->user('billing-return@example.test');
        $this->connection->executeStatement(
            "INSERT INTO commercial.commercial_account_memberships (control_user_id, commercial_account_id, role) VALUES (?, ?, 'billing')",
            [$member, $account],
        );
        self::assertSame($expected, $reader->returnStatus($member, $created['id']));
        $denied = function (string $user, string $payment) use ($reader): void {
            try {
                $reader->returnStatus($user, $payment);
                self::fail('A return link cannot grant access to a payment.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        };
        $denied($this->user('foreign-return@example.test'), $created['id']);
        $denied($owner, $this->uuid());
        $denied($owner, 'invalid');
        $this->connection->executeStatement(
            "UPDATE commercial.commercial_account_memberships SET role = 'technical' WHERE control_user_id = ? AND commercial_account_id = ?",
            [$member, $account],
        );
        $denied($member, $created['id']);
        $this->connection->executeStatement(
            "UPDATE commercial.commercial_account_memberships SET role = 'billing', revoked_at = now() WHERE control_user_id = ? AND commercial_account_id = ?",
            [$member, $account],
        );
        $denied($member, $created['id']);
        self::assertSame($expected, $reader->returnStatus($owner, $created['id']));
        self::assertSame([], $reader->get($owner, $account, $created['id'])['attempts']);
    }

    public function testVoidInvoiceCannotCreatePayment(): void
    {
        [$owner, $account, , , , $subscription, $invoice] = $this->issuedInvoiceContext('payment-void');
        (new \ControlPlane\Subscription\Application\CancelSubscription($this->connection, new \ControlPlane\Account\Authorization\AccountAuthorization($this->connection)))
            ->cancel($owner, $account, $subscription, 'payment-void-cancel', $this->uuid());

        try {
            $this->paymentCreator()->create($owner, $account, $invoice['id'], 'payment-void-create', $this->uuid());
            self::fail('A void invoice must not create a payment.');
        } catch (\DomainException) {
            self::addToAssertionCount(1);
        }
    }
}
