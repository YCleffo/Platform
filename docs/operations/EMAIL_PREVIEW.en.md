# Email previews and demo catalog

[Русский](EMAIL_PREVIEW.md) · English

Use a disposable local Docker Compose project named `platform-demo-*` with `compose.yaml` and `compose.ci.yaml`. Provide a separate `--env-file` with synthetic secrets and use project-specific volumes and free loopback ports. Leave the working installation’s `.env` out of this project. For email previews and test accounts, generate an `E2E_ISOLATION_PROOF` value of at least 32 characters and pass the same value to Compose and the scripts.

Set `COMPOSE_PROJECT_NAME=platform-demo-<name>` and `E2E_ALLOW_MUTATIONS=1`. Use `COMPOSE_PROFILES=control-test` for the Commercial catalog or test accounts and `COMPOSE_PROFILES=test,control-test` to preview both services. The scripts inspect running Docker services and their port bindings. Start the project separately. Mismatched `CONTROL_API_URL` or `MAILPIT_URL` values cause the scripts to stop.

## Sending all templates

```bash
bash scripts/dev/send-email-previews.sh
```

Run `backend-test`, `postgres-test`, `redis-test`, `mailpit-core-test`, `control-plane-test`, `control-postgres-test` and `mailpit-test`. For `backend-test`, set `SMTP_HOST=mailpit-core-test`, `SMTP_PORT=1025` and `SMTP_ENCRYPTION=none` with empty SMTP credentials. The script verifies both environments before delivery. It retains existing mail and delivers new messages to separate Mailpit inboxes.

- Core sends 15 emails each in `ru-RU` and `en-US`. All 30 use the same rendering and SMTP transport as the outbox worker.
- Commercial sends 10 emails each in `ru` and `en`. These cover verification, invitation, password reset and change, enabling and disabling MFA, recovery code regeneration, passkey registration and revocation, and repeated registration. One bilingual refund review email brings the total to 21.

The script passes `--locale=all` to both commands. In isolated `control-plane-test`, use `php bin/console control:preview-emails --locale=ru` or `--locale=en` to preview a single language. Commercial defaults to `en` when the option is omitted. Each single-language run sends 11 emails including the bilingual one. The console command uses the configured SMTP server, so verify that it points to the test Mailpit first.

The HTML layout includes a Platform heading, blue accent, card and localized footer. Each email also has a plain text version. See [language selection](../architecture/INTERNATIONALIZATION.en.md).

To change the recipient, run `PREVIEW_TO=qa@example.test bash scripts/dev/send-email-previews.sh`. Use a synthetic address under `.test`.

## Seed the demo plans

```bash
bash scripts/dev/seed-demo-catalog.sh
```

Apply the Commercial migrations to `platform_commercial_test` on `control-postgres-test` first. The repeatable seed provides four published plans in rubles with monthly and annual prices. The portal displays the stored names Старт, Бизнес, Масштаб and Корпоративный in both languages. These are catalog data. Labels and standard support levels are localized. Features include Boolean, integer and string values, usage counters and current-value gauges.

On Windows, run `pwsh -File scripts/dev/seed-demo-catalog.ps1`. Both scripts pass the original SQL bytes to PostgreSQL.

To seed the customer portal, start `control-plane-test` and `mailpit-test` and run the email worker with `php bin/console control:outbox:process-email --loop` in the disposable `control-plane-test` container. Set a synthetic `DEMO_PASSWORD` of at least 12 characters and run `node scripts/dev/seed-demo-commercial.mjs`. The script provisions a verified user and two commercial accounts. An optional `DEMO_EMAIL` under `.test` gives each recipient separate account codes. The script looks for a new verification email to that recipient and ignores old and preview messages.

The browser CI job applies the same catalog seed through `scripts/ci/control-test-seed-catalog.sh` to the disposable `platform_commercial_test` database.
