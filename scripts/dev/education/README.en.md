# Isolated local Education

[Русский](README.md) · English

This environment uses the standalone `compose.education-local.yaml` and project `platform-education-local`. PostgreSQL, Redis and SeaweedFS have their own containers. PostgreSQL and SeaweedFS use dedicated project volumes. The application identity can access only `education-local-test-storage` and `education-local-test-education`. The working installation and its data are outside the project. Native Windows operations are outside this environment.

The launcher uses the existing development image `platform-backend:latest`, `postgres:18`, `redis:8-alpine` and the pinned SeaweedFS image. Install the Composer dependencies in `apps/backend` and npm dependencies in `apps/frontend` before running it.

From the repository root:

```powershell
python scripts/dev/education-local.py start
```

The launcher generates random development keys under ignored `runtime/education-local` and keeps existing keys on rerun. It waits for the isolated infrastructure, creates both buckets, configures CORS, and applies migrations after checking Core names and module checksums. The S3 and migration containers are removed on exit. The launcher then starts the backend, checks storage and backend readiness, and seeds the curriculum, homework and parent fixtures. The fixtures preserve existing accounts and edits on rerun. The fictional primary teacher can verify representations. Existing family records remain pending until explicitly confirmed.

Open `runtime/education-local/data/access.json` locally for the generated teacher, colleague and outsider credentials; the student's credentials are under `curriculum.studentAccount`. Do not publish this file. Seed data includes two groups, four students created through the Core application port, three teachers in two organizations, a program with two modules/four catalog lessons, four actual sessions, saved attendance/results and progress, a private lesson material, an activated student account and two explicitly offline test computers. Test computers never claim native Windows readiness.

Start Vite in a separate PowerShell session. Point both Core and WebSocket traffic at the local Education API. This environment has no Commercial server. As in CI, the explicit `VITE_COMMERCIAL_PROXY_TARGET` keeps requests away from your regular Commercial installation.

```powershell
Set-Location C:\Platform\apps\frontend
$env:VITE_EDUCATION_ENABLED = '1'
$env:VITE_CORE_PROXY_TARGET = 'http://127.0.0.1:8088'
$env:VITE_REALTIME_PROXY_TARGET = 'ws://127.0.0.1:8088'
$env:VITE_COMMERCIAL_PROXY_TARGET = 'http://127.0.0.1:1'
npm run dev -- --host 127.0.0.1 --port 5178 --strictPort
```

Open [Education sign-in](http://127.0.0.1:5178/education/login). Sign in with the local teacher. Create a group, add a new or existing Core person, create a program/module/lesson, assign the program to the group and schedule a linked lesson. Once the scheduled start has passed, mark attendance, complete the session, save its report/results and open group/student progress. The colleague sees only the explicitly shared group. The outsider's organization demonstrates the initial empty state. The student's separate Core login opens their own cabinet and progress.

The backend uses `http://seaweedfs-test:8333` for server calls and signs browser URLs for `http://127.0.0.1:18338`. Use the signed URL exactly as issued. To change loopback ports, add decimal `EDUCATION_LOCAL_API_PORT`, `EDUCATION_LOCAL_S3_PORT` or `EDUCATION_LOCAL_VITE_PORT` to `runtime/education-local/local.env` and restart the isolated project. Use the new API and Vite ports in your frontend command. `/health/storage` reports a safe reason on failure; `/health/ready` covers backend dependencies without probing S3.

## Checks from the repository root

The HTTP checks verify the isolated runtime before creating fixtures or uploading objects.

```powershell
python scripts/dev/education/homework-api-smoke.py
python scripts/dev/education/parent-api-smoke.py
python scripts/dev/education/activity-api-smoke.py
python scripts/dev/storage02/backend-transfer-smoke.py
```

After `homework-api-smoke.py` succeeds, run `npm --prefix apps/frontend run test -- src/modules/education/homework/liveContract.spec.ts` from the repository root. Both checks must pass without skips. They read responses from `runtime/education-local/smoke/homework-api-evidence.json`. The `test:e2e:education:student` scenario passes fresh responses directly from the isolated runtime and fails if a check is skipped.

Use `python scripts/dev/storage02/backend-transfer-smoke.py --exercise-outage` to restart the verified test SeaweedFS and retry publication of the same previously uploaded bytes.

The tracked launcher and these checks replace the old generated Storage 02 test manifests in `runtime/storage02` for active development. The CI overlay `compose.ci.s3.yaml` declares an independent test S3 for the Core browser job and uses generated CI-only credentials.

Focused automated checks:

```powershell
# Proves the actual backend and frontend proxy nonce before any browser mutation:
node scripts/dev/education-smoke.mjs
node scripts/dev/education-contract-smoke.mjs

# Upgrades a newly named historical fixture and verifies Activity, Chat, Notifications and read-state reconciliation:
docker exec platform-education-local-backend-1 php /education-tools/verify-upgrade.php

# Actual service/database tests; each test rolls back its records:
docker exec platform-education-local-backend-1 php vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/Foundation/CurriculumFoundationTest.php tests/Foundation/StudentPortalTest.php
```

On older local installations, `start` also checks the SHA-256 values in `public.education_local_migrations` against the Core SQL files. The shared ledger retains the migration names and application times. The [rules for retiring the duplicate](../../../docs/operations/SAFE_DATABASE_UPGRADE.en.md#retiring-unused-tables) also cover installations with both ledgers. If verification fails, preserve the volume and review the release files and both histories. Never edit the checksums by hand.

After upgrading, run [reconcile-history.sql](reconcile-history.sql) on a read-only Education connection. It compares six historical datasets with Activity. These include assessments, versions, assessment attempts, assignments, activity attempts and the question bank. Check missing rows and differing values separately. Later edits in Activity can explain some differences. The query returns only aggregate counts by record type.

Before migration `028`, [verify-upgrade.php](verify-upgrade.php) saves five temporary snapshots of messages and notifications. It runs both comparisons after the upgrade and after repeating it. [reconcile-messaging-fixture.sql](reconcile-messaging-fixture.sql) reads the temporary tables in that connection only. The migration removes the original Education tables after transfer to Chat and Notifications.

Smoke artifacts and measurements are written to ignored `runtime/education-local/smoke`. The script checks four widths, two themes, real Core login, new learning workflows, private file access and student isolation. It creates new test records only after both direct API and UI proxy prove the same isolated nonce. It is not the repository E2E suite.

`--baseline` measures the separately started Git HEAD frontend at port 5179, using the same isolated API. That optional frontend must be exported into its own directory with the same dependencies; it is never copied over current source files. Calendar shell readiness and Today content readiness have different timings, so the report compares Today content readiness only.

```powershell
python scripts/dev/education-local.py seed
python scripts/dev/education-local.py status
python scripts/dev/education-local.py stop
```

`seed` preserves edits. `stop` keeps the containers, files and volumes.

## Parent access checks

Use the same guarded isolated runtime.

```powershell
docker exec platform-education-local-backend-1 php vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/Foundation/ParentAccessTest.php
php apps/backend/vendor/bin/phpunit --no-configuration --bootstrap apps/backend/tests/bootstrap.php apps/backend/tests/Foundation/ParentContractTest.php
python scripts/dev/education/parent-api-smoke.py
docker exec platform-education-local-backend-1 php /education-tools/parent-lock-smoke.php
node scripts/dev/education/parent-contract-smoke.mjs
```

Run the native contract test from the repository root: it reads `contracts/` outside the backend container mount. The HTTP smoke preserves its fictional login only in ignored `runtime/education05/local-parent-access.json`; evidence files contain check names and IDs. The two-process lock check restores its fictional sibling link after proving concurrent revocation. These commands do not run a browser or the full E2E suite. After explicitly removing the disposable test volume, `start` recreates the fixtures; the HTTP smoke replaces credentials associated with the old fictional Person.

The Windows VM scripts, native provider, HTTPS guest trust and recovery matrix are documented in [Windows Agent VM guide](../../../apps/agent/VM_DEPLOYMENT.en.md). Builds and a test-session adapter do not prove real Windows sign-in.
