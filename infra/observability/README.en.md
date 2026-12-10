# Operational Status and Observability

[Русский](README.md) · English

Phase 5.2 adds persistent local statuses for scheduled tasks and continuous email processors. Each application stores one task line in `background_job_status`; schedulers also update `__scheduler__` every 10 seconds. The records contain time, limited counters, duration, error count, and secure machine code. Exception texts, message content, recipients, and secrets are not included.

Core and Control Plane provide `/health/live`, `/health/ready`, and a tokenized `/metrics`. The first check controls only the HTTP process; the second checks the local DB schema, mandatory processor activity signals, and Redis on Core. `/metrics` is activated only when `METRICS_TOKEN` is less than 32 characters; otherwise it returns 404. Caddy port `2019` for metrics is internal and not published on the node.

## Local service set

Optional additional compose startup configuration includes Prometheus, Alertmanager, Grafana, PostgreSQL/Redis/node exporters, and a local alert receiver:

```bash
# Windows
pwsh -File scripts/observability/start-local.ps1

# Linux/macOS
export METRICS_TOKEN="$(openssl rand -hex 32)"
export GRAFANA_ADMIN_PASSWORD="$(openssl rand -hex 24)"
mkdir -p infra/observability/secrets
printf '%s' "$METRICS_TOKEN" > infra/observability/secrets/metrics-token
printf '%s' 'http://alert-sink:8080/alerts' > infra/observability/secrets/alert-webhook-url
printf '%s' "$GRAFANA_ADMIN_PASSWORD" > infra/observability/secrets/grafana-admin-password
chmod 600 infra/observability/secrets/*
docker compose -f compose.yaml -f compose.observability.yaml --profile control up -d --build
```

`start-local.ps1` creates missing `infra/observability/secrets/metrics-token`, `alert-webhook-url`, `grafana-admin-password`. The secrets directory is excluded from Git. Prometheus and Alertmanager each receive only their own file, not the entire directory.

Local addresses:

- Prometheus: `http://127.0.0.1:9090`.
- Alertmanager: `http://127.0.0.1:9093`.
- Grafana: `http://127.0.0.1:3000`.
- Notification receiver: `http://127.0.0.1:8085`, only for local verification.
- Core metrics: `http://127.0.0.1:8080/metrics`, with `Authorization: Bearer <token>`.
- Commercial metrics: `http://127.0.0.1:8090/metrics`.

Stopping and removing local visibility containers and their volumes:

```bash
pwsh -File scripts/observability/stop-local.ps1
```

## Signals and notifications

Prometheus collects:

- HTTP Caddy counters and histograms for both systems at `:2019`;
- `platform_ready`, handler activity, queue sizes for outgoing messages and financial tasks from `/metrics`;
- PostgreSQL, Redis, and node metrics via exporters.

The `infra/observability/prometheus/rules/platform.yml` rules cover 5xx rate, p95 latency, availability, dependency accessibility, critical process activity, queue size/age, financial queue, and metric retrieval errors. Grafana automatically connects to the `Platform operations overview` panel — “Platform operation overview”.

Delivery remains local until the operator replaces `infra/observability/secrets/alert-webhook-url` with a real production receiver and confirms receipt. Checking the local path:

```bash
node scripts/observability/verify-alert-delivery.mjs
```

The script sends a synthetic notification to Alertmanager and verifies its reception by the receiver. Saving the notification in Alertmanager does not prove delivery.

## Basic performance measurements

`scripts/observability/capacity-baseline.mjs` measures the target service and stores the slice in Prometheus. It requires a dedicated environment and refuses production deployment without `CAPACITY_ALLOW_PRODUCTION=true`. A local verification for 5 seconds does not prove performance; the accepted timestamped report must use representative volumes of the testing environment. Goals and definitions: [operational metrics](../../docs/operations/SLO.en.md).

## Limitations

- The suite of services and alert thresholds remain a proposal until approved by the product owner.
- The local configuration does not confirm external delivery, actual production volumes, acceptable data loss and recovery time, Loki/OTel/Sentry or high availability.
- `/metrics` returns service counters, not personal data or message content.
- The Caddy port `2019` should remain in the internal network.
