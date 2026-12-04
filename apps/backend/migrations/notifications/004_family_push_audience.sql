CREATE OR REPLACE FUNCTION notifications.enqueue_web_push() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO notifications.push_deliveries (notification_id, subscription_id)
    SELECT NEW.id, subscription.id
    FROM notifications.push_subscriptions subscription
    WHERE subscription.person_id = NEW.person_id
      AND subscription.organization_id = NEW.organization_id
      AND subscription.revoked_at IS NULL
      AND (NEW.account_id IS NULL OR subscription.account_id = NEW.account_id)
      AND COALESCE((SELECT preference.web_push FROM notifications.preferences preference
          WHERE preference.account_id = subscription.account_id AND preference.category = NEW.category
            AND preference.organization_id IN (NEW.organization_id, '00000000-0000-0000-0000-000000000000'::uuid)
          ORDER BY (preference.organization_id = NEW.organization_id) DESC LIMIT 1), true)
    ON CONFLICT DO NOTHING;
    RETURN NEW;
END;
$$;
