# Target quality metrics and basic performance measurements

[Русский](SLO.md) · English

Approve the target values and alert windows for each installation before accepting the load.

## Setting guidelines

| Signal | Goal | Notification threshold | Window |
| --- | --- | --- | --- |
| Accessibility of API Core and Commercial | 99.9% successful requests | 5xx > 5% | 10 minutes |
| P95 delay | 500 ms for reading and authentication | p95 > 1 s | 10 minutes |
| p99 delay | 1 s for reading, 2 s for writing | Per p95 alert | 10 minutes |
| Activity latency of critical processors | Last signal < 120 s | > 180 s | 5 min |
| Queue size | Expected < 100 | > 100 | 10 minutes |
| Age of output queue | Oldest record < 300 seconds | > 300 seconds | 10 minutes |
| Commercial deliveries stopped | 0 events in `dead` | > 0 | First evaluation |
| Late confirmation of a refund closed as missing | 0 discrepancies | > 0 | First evaluation |
| Financial queue Commercial | 0 recovery/compensation elements | > 0 | 15 minutes |
| Free node space | > 10% | < 10% | 15 minutes |
| Reservation | Successful verified restoration operation | No restoration evidence | Before release |

99.9% per month allows approximately 43 minutes 12 seconds of downtime; 99.95% — approximately 21 minutes 36 seconds. These are benchmarks, not a promise without agreed-upon acceptable error rate and service window.

RPO — Recovery Point of Interest, RTO — Recovery Time Objective. They are not confirmed: [reservation](BACKUP_RESTORE.en.md) requires selecting a schedule, storage, encryption and access, conducting a normal recovery and recovery at the time, PITR. Until then, reservation cannot be considered proven.

## Measurement

- HTTP delay and errors: metrics Caddy/FrankenPHP `caddy_http_request_duration_seconds_*`.
- Availability, processor activity, outbound and financial queues: `/metrics` Core and Commercial with protection `METRICS_TOKEN`.
- PostgreSQL/Redis: `postgres-exporter` and `redis-exporter`.
- Prometheus receives data and calculates rules every 15 seconds, stores for 15 days.
- [Alerting rules](../../infra/observability/prometheus/rules/platform.yml).
- [Metrics panels](../../infra/observability/grafana/dashboards/platform-overview.json).

The presence of an alert does not prove delivery. The external recipient is set in `infra/observability/secrets/alert-webhook-url`; the local `alert-sink` only checks the service list. In a production environment, the owner indicates the actual address and performs `node scripts/observability/verify-alert-delivery.mjs` with its URL and recipient confirmation.

## Responding to Commercial alerts

**`PlatformCommercialOutboxDead`**. The Outbox backlog panel and `platform_outbox_dead{plane="commercial",queue="all"}` show events that the worker will no longer retry automatically. These events do not contribute to pending counts or the age of the oldest waiting item. Compare `deadOutboxCount` in `control:ops:status` with `control:outbox:status`. For email, check the delivery settings, transport availability and [permission to transfer data](SAFE_DATABASE_UPGRADE.en.md). After fixing the cause, verify that delivery is still needed and the transport has not already accepted the message. For an approved retry of a single event, run `control:outbox:status --requeue=<id>` with the numeric row ID. Requeuing clears the `dead` state. It does not confirm delivery.

**`PlatformCommercialLateRefundConflict`**. In the Commercial financial backlog panel, `platform_financial_backlog_items{plane="commercial",kind="late_refund_conflict"}` corresponds to `lateRefundConflictCount` in `control:ops:status`. It counts each disputed refund once, even if the provider repeatedly confirms success after the refund was closed as missing. It uses the same open discrepancies as the financial operator queue. Retention of the `refund.late_provider_conflict` audit record does not affect the count.

Refer the payment to a financial operator for [reconciliation with the original merchant](../architecture/COMMERCIAL_CONTROL_PLANE.en.md). Do not repeat the payout. The discrepancy clears when a linked successful entry accounts for the matching refund already paid by the provider. The original refund remains closed. Opening the alert or replaying the webhook does not clear the discrepancy.

## Basic performance measurements

Use [capacity-baseline.mjs](../../scripts/observability/capacity-baseline.mjs) with an explicit target and environment. Production requires separate confirmation. This example checks the Core process on staging.

```bash
CAPACITY_TARGET_URL=https://staging.example/health/live \
CAPACITY_ENVIRONMENT=staging \
CAPACITY_DURATION_SECONDS=300 \
CAPACITY_CONCURRENCY=20 \
CAPACITY_PROMETHEUS_URL=https://prometheus.staging.example \
node scripts/observability/capacity-baseline.mjs
```

The report contains the requests per second, success rate, client p50/p95/p99 and server metrics. The production statement requires substantial volume, realistic reading/writing profile, approved SLO, and a reproducible report with a date and environment.

## Related documents

- [Observable](../../infra/observability/README.en.md).
- [Conditions of readiness](READINESS.en.md).
