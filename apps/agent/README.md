# Platform Agent

`Platform.Agent.sln` is the only Windows agent solution. It builds the privileged service, the unprivileged UI, the credential provider, the protocol/recovery tests, the S3 storage tests and the isolated HTTP scenario. The earlier KiberOne Agent projects were removed; their runtime behavior and tests are carried by this solution. Historical identifiers survive only in the explicit upgrade-compatibility files (`Platform.Agent/LegacyInstallation.cs`, `Platform.CredentialProvider/LegacyInstallation.h`, `LegacyInstallation.ps1`) that locate and read an earlier installation.

An existing installation upgrades through `Install-Service.ps1 -MigrateLegacyState`. The installer stops and disables the earlier owned service, moves a matching machine-bound test VM permit to the canonical `Platform\Agent\TestVm` key, invokes the published service's `--migrate-legacy-state` operation, and retires an earlier or currently registered classroom Credential Provider when native mode is not requested. The operation verifies a retained backup and a staged copy before publishing `ProgramData\Platform\Agent`. It preserves unfinished sessions, Documents, managed account SIDs and protected credentials. Conflicting journals and orphaned account records stop the migration for recovery. Service startup checks the migration receipt before using the default state location. The old ProgramData tree, account profiles and binaries are retained after migration for recovery; they are never a fallback runtime.

The device credential is stored with machine-scope DPAPI and the state directory is restricted to SYSTEM/administrators. Journals written by earlier agent versions are upgraded on load and the plaintext credential property is removed on the next save. A credential rejected by the backend is marked revoked and is not polled again; an administrator may enroll a replacement device credential over the authenticated UI IPC.

Windows service and desktop UI for managed classroom sessions and Documents synchronization through the existing Platform DeviceManagement and Storage APIs.

The production Core accepts `ACTIVE` only from the enrolled Agent with a prepared profile and confirmed Windows logon. The synthetic adapter sends `testAdapter: true` with no Windows logon confirmation. Core enables it through isolated test configuration with a browser nonce and the existing runtime isolation guard, or through the dedicated Classroom HTTP harness after it verifies the `classroom02_test` database.

An authorized end command and confirmation that the managed user session ended precede `SYNCING_OUT`. If there are no local changes, the Agent posts its last confirmed manifest version and verified snapshot to `POST /api/device-agent/storage/sync`. With no existing Storage space and an empty Documents folder, it posts `{"version":0,"entries":[]}`. Storage initializes the space and verifies the empty snapshot. Core requires a confirmed manifest for the device and student dated from that session’s first `SYNCING_OUT` transition. An earlier sync-in confirmation, an unresolved pending manifest, or a newer archived recovery manifest cannot authorize cleanup. Repeating confirmation of the same settled snapshot returns the existing checkpoint.

## S3 document transfers

The platform agent exchanges authenticated metadata with DeviceManagement and Storage, then uses the returned signed requests for S3. Uploads keep a read-sharing file lock and use bounded streams. Multipart requests run within the configured concurrency and share one bandwidth budget. The agent hashes each part, checks the complete source again before confirmation and validates the server's version, size and SHA-256 receipt.

The existing durable journal stores transfer IDs, expected object identity and completed part hashes. Download checkpoints contain hashes of flushed 8 MiB chunks. On restart the agent verifies these chunks, discards the uncheckpointed tail and requests the remaining range. Upgrade recovery copies any earlier staging partial to the current protected staging directory before checkpoint verification. Signed URLs stay transient. The device credential is attached only to platform metadata requests.

Download partials live in an ACL-protected `.platform-transfer-staging` directory beside Documents. Their location keeps the final rename on the same filesystem and excludes partial files from the Documents manifest. The agent verifies the whole size and SHA-256 before placing a document. Unique existing local bytes receive a verified conflict copy before replacement. SyncIn remains required before ACTIVE. Pending uploads block confirmation, profile cleanup and adoption of another session.

| Variable | Default | Meaning |
| --- | --- | --- |
| `PLATFORM_AGENT_TRANSFER_MAX_BYTES` | 10 GiB | Configured file bound. Server quotas and limits also apply |
| `PLATFORM_AGENT_TRANSFER_CONCURRENCY` | 3 | Maximum parallel multipart requests, bounded to 1–16 |
| `PLATFORM_AGENT_TRANSFER_BYTES_PER_SECOND` | 0 | Shared upload/download bandwidth limit. Zero disables rate limiting |
| `PLATFORM_AGENT_TRANSFER_RETRY_ATTEMPTS` | 4 | Bounded retry budget with exponential delay and jitter |
| `PLATFORM_AGENT_TRANSFER_TIMEOUT_SECONDS` | 900 | Deadline for one transfer attempt. Metadata requests use 30 seconds |

The targeted lifecycle and IPC regressions use a controlled HTTP implementation. Native Windows service restart, reboot, logon, real S3 multipart and large-file fault acceptance require their corresponding isolated integration scenarios. Existing confirmed file hashes avoid repeated downloads. Full manifest scans still re-hash local content, so timestamp-only matching does not establish integrity.

- `Platform.Agent`: session state machine, durable journal, manifests, HTTP/IPC contracts, native/test session adapters.
- `Platform.Agent.Service`: LocalSystem SCM host and OS-authenticated named-pipe IPC; `--console` is available for safe development.
- `Platform.Agent.Ui`: unprivileged Windows Forms UI and optional JSON `--console` status client. Both use the same named-pipe client for service identity and response validation. Enrollment requires an administrator; a managed student can request the end of their own session.
- `Platform.CredentialProvider`: separate VM-only x64 COM logon tile. C++ v143/Windows SDK build and native VM validation are still required.
- `Platform.Agent.Tests`, `Platform.Agent.RegressionTests`: targeted autonomous tests using isolated temporary Documents and a controlled HTTP double. The regression suite also rejects a second agent family or legacy solution/project files.
- `Platform.Agent.StorageTests`: 260 MiB direct-stream upload, multipart/range resume, restart, expired-transfer and cross-tenant secret-leak checks against a controlled S3 HTTP double.
- `Platform.Agent.HttpScenario`: opt-in integration against production HTTP Device/Storage actions in the separate classroom test database. It uses the test profile adapter and does not verify native Windows logon.

## Targeted local verification

```powershell
dotnet build .\apps\agent\Platform.Agent.sln
dotnet run --project .\apps\agent\Platform.Agent.Tests
dotnet run --project .\apps\agent\Platform.Agent.RegressionTests
dotnet run --project .\apps\agent\Platform.Agent.StorageTests
python .\apps\agent\tests\ipc_smoke.py
```

The IPC smoke explicitly disables both native-mode switches. It starts a disposable console process, checks the actual named pipe, then removes only its own temporary test directory. It never registers a service or COM provider and never changes Windows accounts/profiles.

`Install-Service.ps1 -ExpectedSignerThumbprint` requires a valid Authenticode signature from that exact publisher on the service executable and, when supplied, on the Credential Provider DLL. The repository contains no signing key or approved publisher thumbprint; a deployment with a signing policy must supply it, and an unsigned package is rejected in that mode. The installer also rejects packages whose service assembly or Credential Provider version resource does not identify the product as `Platform Agent`.

Run the HTTP scenario against the `backend-test` and `postgres-test` services of the same disposable Compose project with the test S3 overlay. The launcher checks isolation, creates a separate `classroom02_test` database and copies the current PHP sources and installed Composer dependencies into the scenario container. The scenario accepts only the container's dedicated loopback endpoint at `127.0.0.1:19762`.

```powershell
$project = 'platform21-r2-core-test'  # Use your running disposable Compose project name.
$fixture = python apps/backend/tests/Classroom/http-launch.py `
  --source-container "${project}-backend-test" `
  --postgres-container "${project}-postgres-test" | ConvertFrom-Json
dotnet run --project apps/agent/Platform.Agent.HttpScenario -- $fixture.fixturePath
```

The scenario verifies student switching, Storage confirmation before cleanup, conflict recovery from a reloaded Agent journal and revocation of the device credential. It drops a successful Storage confirmation response on the first session's sync-out and verifies that the Agent keeps the local bytes, reloads its journal and recovers the receipt before cleaning up. Keep the fixture JSON private because it contains synthetic device enrollment material.

## Configuration

| Variable | Meaning |
| --- | --- |
| `PLATFORM_AGENT_BASE_URL` | HTTPS Platform URL; default local development URL `http://127.0.0.1:8080` requires explicit insecure-local opt-in |
| `PLATFORM_AGENT_STATE_DIR` | Private journal/credential directory; default actual ProgramData `Platform\Agent` |
| `PLATFORM_AGENT_DOCUMENTS_ROOT` | Development test Documents root |
| `PLATFORM_AGENT_ALLOW_INSECURE_HTTP=1` | Allows HTTP only for loopback; remote addresses always require HTTPS |
| `PLATFORM_AGENT_DANGEROUS_WINDOWS_MODE=1` | Selects the native profile adapter; additionally requires the next guard and an expiring authorized VM permit |
| `PLATFORM_AGENT_DANGEROUS_MODE=true` | Separate native-operation guard; insufficient without virtual firmware and matching MachineGuid permit |
| `PLATFORM_AGENT_ALLOW_CONSOLE_IPC=1` | Allows the UI to verify a same-user console pipe for local development; leave disabled for installed service |

`AUTHORIZED → PREPARING → WINDOWS_PROFILE_READY → SYNCING_IN → ACTIVE → ENDING → SYNCING_OUT → STORAGE_CONFIRMED → CLEANUP → CLOSED`; failures preserve local data in `SYNC_PENDING` or `RECOVERY_REQUIRED`. Native ACTIVE requires independent WTS SID evidence. A reboot/lost token invalidates the durable prior logon flag and requires recovery.

See [CREDENTIAL_PROVIDER.md](CREDENTIAL_PROVIDER.md) for current executable contracts and [VM_DEPLOYMENT.md](VM_DEPLOYMENT.md) for guarded installation, VMware HTTPS, and recovery.
