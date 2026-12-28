# Preview of emails and demonstration directory

[Русский](EMAIL_PREVIEW.md) · English

Commands work only with a one-time Compose project `platform-demo-*` on local Docker. Use existing profiles `control-test` and `test` from `compose.yaml` and `compose.ci.yaml`. The project must have separate test secrets, volumes, and free loopback ports. Do not load `.env` working installation. Run containers with a separate `--env-file`. Specify a fresh `E2E_ISOLATION_PROOF` length of 32 characters or more in it, and pass the same value to the scripts.

Before executing commands, set `COMPOSE_PROJECT_NAME=platform-demo-<имя>`, `E2E_ALLOW_MUTATIONS=1`, and `COMPOSE_PROFILES=control-test` or `COMPOSE_PROFILES=test,control-test` to preview both subsystems. The scripts do not start Compose or configure the working environment on error. Ports are determined by Docker bindings, and inconsistent `CONTROL_API_URL` or `MAILPIT_URL` are rejected.

## Sending all templates

```bash
bash scripts/dev/send-email-previews.sh
```

`backend-test`, `postgres-test`, `redis-test`, `mailpit-core-test`, `control-plane-test`, `control-postgres-test`, and `mailpit-test` are required. For `backend-test`, set `SMTP_HOST=mailpit-core-test`. The script checks both environments before sending. It does not clear emails and sends new emails to two separate test boxes:

- 15 templates of Core on `ru-RU` and `en-US`, a total of 30 emails, using the same formatting and SMTP sending as the outbound queue processor;
- 11 templates for Commercial: email confirmation, invitation, password reset and change, enabling/disabling MFA, regenerated recovery codes, passkey added and revoked, repeated registration attempt, and refund review request.

All HTML emails use a common corporate template: header "Platform", blue accent, card, readable main text, and localized footer. The textual versions remain plain text.

The recipient can be changed with the `PREVIEW_TO=qa@example.test bash scripts/dev/send-email-previews.sh` command. Synthetic addresses are allowed only in zone `.test`.

## Fill in demonstration tariffs

```bash
bash scripts/dev/seed-demo-catalog.sh
```

A migrated `control-postgres-test` from DB `platform_commercial_test` is required. Repeated filling creates four published tariffs in rubles: Start, Business, Scale and Corporate. There are monthly and annual prices, logical and integer capabilities, accumulation counters and current value indicators, including SSO and audit retention period.

In Windows, use `pwsh -File scripts/dev/seed-demo-catalog.ps1`. Both shells pass the original SQL without encoding.

For test data for the cabinet, run `control-plane-test` and `mailpit-test`, and in a one-time `control-plane-test`, run `php bin/console control:outbox:process-email --loop` in normal mode. Set synthetic `DEMO_PASSWORD` and execute `node scripts/dev/seed-demo-commercial.mjs`. The script creates a verified user and two Commercial Accounts. You can specify another `DEMO_EMAIL` in the `.test` field, then account codes will be separate for this recipient. The script selects only a new email to the relevant recipient with confirmation link, ignoring previous emails and preview emails.

The browser CI task applies the same test scenario through `scripts/ci/control-test-seed-catalog.sh` only to the one-time DB `platform_commercial_test`.
