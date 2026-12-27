-- Finds late dispatches of one channel after a reconnect without reading the whole channel history.
CREATE INDEX IF NOT EXISTS realtime_outbox_channel_dispatch_idx
    ON realtime.outbox_events (organization_id, channel, dispatched_at);
