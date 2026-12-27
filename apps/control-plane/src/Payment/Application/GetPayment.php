<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Application;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Billing\Domain\Money;
use ControlPlane\Refund\Application\RefundAvailability;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

final readonly class GetPayment
{
    public function __construct(private Connection $connection, private AccountAuthorization $authorization)
    {
    }

    /** @return array{payment_id:string,account_id:string,status:string} */
    public function returnStatus(string $controlUserId, string $paymentId): array
    {
        if (!Uuid::isValid($controlUserId) || !Uuid::isValid($paymentId)) {
            throw new AccessDeniedException();
        }
        // Resolve the account and live membership in one snapshot. Returning from a
        // provider never settles a payment, changes a subscription or initiates a retry.
        $payment = $this->connection->fetchAssociative(<<<'SQL'
SELECT p.id AS payment_id, p.commercial_account_id AS account_id, p.status, m.role
FROM commercial.payments p
JOIN commercial.commercial_account_memberships m ON m.commercial_account_id = p.commercial_account_id
WHERE p.id = ? AND m.control_user_id = ? AND m.revoked_at IS NULL
SQL, [$paymentId, $controlUserId]);
        if ($payment === false || !AccountAuthorization::permissionsForRole($payment['role'])['manage_billing']) {
            throw new AccessDeniedException();
        }

        return [
            'payment_id' => $payment['payment_id'],
            'account_id' => $payment['account_id'],
            'status' => $payment['status'],
        ];
    }

    /** @return array<string, mixed> */
    public function get(string $controlUserId, string $commercialAccountId, string $paymentId): array
    {
        if (!Uuid::isValid($controlUserId) || !Uuid::isValid($commercialAccountId) || !Uuid::isValid($paymentId)) {
            throw new \InvalidArgumentException('Invalid public identifier.');
        }
        $this->authorization->requirePermission($controlUserId, $commercialAccountId, 'account.read');
        $payment = $this->connection->fetchAssociative('SELECT id, invoice_id, status, currency, amount_minor, created_at, succeeded_at, cancelled_at FROM commercial.payments WHERE id = ? AND commercial_account_id = ?', [$paymentId, $commercialAccountId]);
        if ($payment === false) {
            throw new \DomainException('Payment was not found.');
        }
        $attempts = $this->connection->fetchAllAssociative('SELECT a.*, p.provider_code, c.publication_id FROM commercial.payment_attempts a JOIN commercial.payment_provider_accounts p ON p.id=a.provider_account_id LEFT JOIN commercial.checkout_acceptances c ON c.payment_attempt_id=a.id WHERE a.payment_id = ? ORDER BY a.created_at, a.id', [$paymentId]);
        $providerPayment = $payment['status'] === 'succeeded'
            ? RefundAvailability::providerPayment($this->connection, $commercialAccountId, $paymentId)
            : null;
        $balance = $providerPayment === null ? null : RefundAvailability::balance($this->connection, $providerPayment);

        return [
            'id' => $payment['id'],
            'invoice_id' => $payment['invoice_id'],
            'status' => $payment['status'],
            'currency' => $payment['currency'],
            'amount_minor' => Money::nonNegativeBigInt($payment['amount_minor']),
            'refunded_minor' => $balance['refunded'] ?? 0,
            'refundable_minor' => $balance['available'] ?? 0,
            'created_at' => $payment['created_at'],
            'succeeded_at' => $payment['succeeded_at'],
            'cancelled_at' => $payment['cancelled_at'],
            'attempts' => array_map(static fn (array $attempt): array => [
                'id' => $attempt['id'],
                'provider_account_id' => $attempt['provider_account_id'],
                'provider' => $attempt['provider_code'],
                'save_payment_method' => (bool) $attempt['save_payment_method'],
                'publication_id' => $attempt['publication_id'],
                'method_type' => $attempt['method_type'],
                'provider_payment_id' => $attempt['provider_payment_id'],
                'status' => $attempt['status'],
                'reconciliation_status' => $attempt['reconciliation_status'],
                'failure_code' => $attempt['failure_code'],
                'created_at' => $attempt['created_at'],
                'completed_at' => $attempt['completed_at'],
            ], $attempts),
        ];
    }
}
