<?php

declare(strict_types=1);

namespace ControlPlane\Analytics\Application;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Audit\Application\CustomerAuditProjection;
use ControlPlane\Usage\Application\CurrentUsage;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

final readonly class GetAccountAnalytics
{
    public function __construct(
        private Connection $connection,
        private AccountAuthorization $authorization,
        private CurrentUsage $usage,
    ) {
    }

    /** @return array<string, mixed> */
    public function forUser(string $userId, string $accountId, int $days = 30): array
    {
        if (!Uuid::isValid($userId) || !Uuid::isValid($accountId)) {
            throw new AccessDeniedException('Account resource is not available.');
        }
        $this->authorization->requirePermission($userId, $accountId, 'account.read');
        $days = max(1, min($days, 90));

        $roles = $this->connection->fetchAllKeyValue(
            'SELECT role, count(*) FROM commercial.commercial_account_memberships
             WHERE commercial_account_id = ? AND revoked_at IS NULL GROUP BY role',
            [$accountId],
        );
        $byRole = [];
        $memberTotal = 0;
        foreach ($roles as $role => $count) {
            $byRole[$role] = (int) $count;
            $memberTotal += (int) $count;
        }
        $pendingInvitations = (int) $this->connection->fetchOne(
            "SELECT count(*) FROM commercial.commercial_account_invitations
             WHERE commercial_account_id = ? AND status = 'pending' AND expires_at > now()",
            [$accountId],
        );

        $subscription = $this->connection->fetchAssociative(<<<'SQL'
SELECT s.status, s.billing_status, s.current_period_start, s.current_period_end,
       CASE WHEN count(DISTINCT pp.currency) = 1 THEN MIN(pp.currency) END AS currency
FROM commercial.subscriptions s
LEFT JOIN commercial.subscription_items si ON si.subscription_id = s.id AND si.valid_until IS NULL
LEFT JOIN commercial.plan_prices pp ON pp.id = si.plan_price_id
WHERE s.commercial_account_id = ? AND s.status = 'active'
GROUP BY s.id
ORDER BY s.created_at DESC
LIMIT 1
SQL, [$accountId]);

        $moneyRows = $this->connection->fetchAllAssociative(<<<'SQL'
WITH bounds AS (
    SELECT CAST(? AS uuid) AS account_id, now() - make_interval(days => ?) AS since
),
facts AS (
    SELECT pp.currency,
           SUM(pp.amount_minor::numeric * si.quantity / CASE WHEN pp.billing_period = 'year' THEN 12 ELSE 1 END) AS mrr_minor,
           0 AS paid_minor, 0 AS outstanding_minor, 0 AS payments_count, 0 AS invoices_count
      FROM commercial.subscriptions s
      JOIN commercial.subscription_items si ON si.subscription_id = s.id AND si.valid_until IS NULL
      JOIN commercial.plan_prices pp ON pp.id = si.plan_price_id
      JOIN bounds b ON b.account_id = s.commercial_account_id
     WHERE s.status = 'active'
     GROUP BY pp.currency
    UNION ALL
    SELECT p.currency, 0, SUM(p.amount_minor), 0, count(*), 0
      FROM commercial.payments p
      JOIN bounds b ON b.account_id = p.commercial_account_id
     WHERE p.status = 'succeeded' AND p.succeeded_at >= b.since
     GROUP BY p.currency
    UNION ALL
    SELECT i.currency, 0, 0, COALESCE(SUM(i.total_minor) FILTER (WHERE i.status = 'issued'), 0),
           0, count(*) FILTER (WHERE i.created_at >= b.since)
      FROM commercial.invoices i
      JOIN bounds b ON b.account_id = i.commercial_account_id
     WHERE i.status = 'issued' OR i.created_at >= b.since
     GROUP BY i.currency
)
SELECT currency, ROUND(SUM(mrr_minor))::bigint AS mrr_minor, SUM(paid_minor)::bigint AS paid_minor,
       SUM(outstanding_minor)::bigint AS outstanding_minor, SUM(payments_count)::int AS payments_count,
       SUM(invoices_count)::int AS invoices_count
  FROM facts GROUP BY currency ORDER BY currency
SQL, [$accountId, $days], [ParameterType::STRING, ParameterType::INTEGER]);
        $byCurrency = [];
        $paymentsCount = 0;
        $invoicesCount = 0;
        foreach ($moneyRows as $row) {
            $code = (string) $row['currency'];
            $byCurrency[$code] = [
                'currency' => $code,
                'mrr_minor' => (int) $row['mrr_minor'],
                'paid_minor' => (int) $row['paid_minor'],
                'outstanding_minor' => (int) $row['outstanding_minor'],
            ];
            $paymentsCount += (int) $row['payments_count'];
            $invoicesCount += (int) $row['invoices_count'];
        }
        $currency = $subscription === false || $subscription['currency'] === null ? null : (string) $subscription['currency'];
        $defaultCurrency = $currency === null ? [] : ($byCurrency[$currency] ?? []);

        $events = CustomerAuditProjection::SQL;
        $outcomes = $this->connection->fetchAllKeyValue(<<<SQL
SELECT outcome, count(*) FROM ($events) AS events
WHERE commercial_account_id = ? AND occurred_at >= now() - make_interval(days => ?)
GROUP BY outcome
SQL, [$accountId, $days], [ParameterType::STRING, ParameterType::INTEGER]);
        $byOutcome = [];
        foreach ($outcomes as $outcome => $count) {
            $byOutcome[$outcome] = (int) $count;
        }

        $byDay = $this->connection->fetchAllAssociative(<<<SQL
SELECT to_char(d.day, 'YYYY-MM-DD') AS date, count(a.id)::int AS count
FROM generate_series(current_date - make_interval(days => ?), current_date, interval '1 day') AS d(day)
LEFT JOIN ($events) a
  ON a.commercial_account_id = ?
 AND a.occurred_at >= d.day
 AND a.occurred_at < d.day + interval '1 day'
GROUP BY d.day
ORDER BY d.day
SQL, [$days - 1, $accountId], [ParameterType::INTEGER, ParameterType::STRING]);
        $byDay = array_map(static fn(array $row): array => [
            'date' => (string) $row['date'],
            'count' => (int) $row['count'],
        ], $byDay);

        $byAction = $this->connection->fetchAllAssociative(<<<SQL
SELECT action, count(*)::int AS count
FROM ($events) AS events
WHERE commercial_account_id = ? AND occurred_at >= now() - make_interval(days => ?)
GROUP BY action
ORDER BY count DESC, action
LIMIT 8
SQL, [$accountId, $days], [ParameterType::STRING, ParameterType::INTEGER]);
        $byAction = array_map(static fn(array $row): array => [
            'action' => (string) $row['action'],
            'count' => (int) $row['count'],
        ], $byAction);

        try {
            $usage = $this->usage->forAccount($userId, $accountId);
        } catch (\LogicException) {
            $usage = [
                'commercial_account_id' => $accountId,
                'subscription' => null,
                'period' => null,
                'counters' => new \stdClass(),
            ];
        }

        return [
            'account_id' => $accountId,
            'days' => $days,
            'generated_at' => gmdate('c'),
            'members' => [
                'total' => $memberTotal,
                'by_role' => $byRole === [] ? new \stdClass() : $byRole,
                'pending_invitations' => $pendingInvitations,
            ],
            'billing' => [
                'subscription_status' => $subscription === false ? null : (string) $subscription['status'],
                'billing_status' => $subscription === false ? null : (string) $subscription['billing_status'],
                'current_period_start' => $subscription === false ? null : (string) $subscription['current_period_start'],
                'current_period_end' => $subscription === false ? null : (string) $subscription['current_period_end'],
                'currency' => $currency,
                'mrr_minor' => $defaultCurrency['mrr_minor'] ?? 0,
                'paid_minor' => $defaultCurrency['paid_minor'] ?? 0,
                'payments_count' => $paymentsCount,
                'outstanding_minor' => $defaultCurrency['outstanding_minor'] ?? 0,
                'invoices_count' => $invoicesCount,
                'by_currency' => array_values($byCurrency),
            ],
            'audit' => [
                'events' => array_sum($byOutcome),
                'by_outcome' => $byOutcome === [] ? new \stdClass() : $byOutcome,
                'by_day' => $byDay,
                'by_action' => $byAction,
            ],
            'usage' => $usage,
        ];
    }
}
