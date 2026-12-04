-- Historical subscriptions permitted the same browser endpoint under unrelated accounts.
-- Preserve all subscription and delivery records while requiring the current account to opt in again.
UPDATE notifications.push_subscriptions AS subscription
SET revoked_at = now()
FROM (
    SELECT endpoint
    FROM notifications.push_subscriptions
    WHERE revoked_at IS NULL
    GROUP BY endpoint
    HAVING count(DISTINCT account_id) > 1
) AS ambiguous
WHERE subscription.endpoint = ambiguous.endpoint AND subscription.revoked_at IS NULL;
