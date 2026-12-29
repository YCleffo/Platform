# Service level objectives and performance baselines

[Русский](SLO.md) · English

Agree on targets and alert windows for each installation before taking traffic.

## Proposed targets

| Signal | Goal | Notification threshold | Window |
| --- | --- | --- | --- |
| Core and Commercial API availability | 99.9% successful requests | 5xx > 5% | 10 minutes |
| p95 latency | 500 ms for reads and authentication | p95 > 1 s | 10 minutes |
| p99 latency | 1 s for reads, 2 s for writes | Use the p95 alert | 10 minutes |
| Age of the latest critical worker heartbeat | < 120 s | > 180 s | 5 minutes |
| Queue size | Expected < 100 | > 100 | 10 minutes |
| Outbox age | Oldest pending event < 300 s | > 300 s | 10 minutes |
| Commercial delivery failures | 0 events in `dead` | > 0 | First evaluation |
| Late confirmation of a refund closed as missing | 0 discrepancies | > 0 | First evaluation |
| Commercial financial backlog | 0 items requiring recovery or compensation | > 0 | 15 minutes |
| Free node space | > 10% | < 10% | 15 minutes |
| Backups | Verified successful restore | Missing restore evidence | Before release |

Over a 30-day month, 99.9% availability allows 43 minutes and 12 seconds of downtime. At 99.95% the allowance is 21 minutes and 36 seconds. Agree on the error budget and maintenance window before adopting these targets.

The recovery point objective (RPO) limits the acceptable loss of recent data. The recovery time objective (RTO) limits the time to restore service. Both still require approval. Define the [backup schedule](BACKUP_RESTORE.en.md), storage, encryption and access, then test both a normal restore and point-in-time recovery (PITR).

## Measurement

- Measure HTTP latency and errors with `caddy_http_request_duration_seconds_*` from Caddy/FrankenPHP.
- Both Core and Commercial expose availability, worker heartbeats, outbox and financial backlog metrics at `/metrics`, protected by `METRICS_TOKEN`.
- Monitor PostgreSQL and Redis through `postgres-exporter` and `redis-exporter`.
- Prometheus scrapes metrics and evaluates rules every 15 seconds. `compose.observability.yaml` does not set an explicit retention period.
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
