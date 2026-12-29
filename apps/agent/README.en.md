# Platform Agent

[Русский](README.md) · English

The Windows Agent manages classroom sessions and synchronizes the Documents folder through the DeviceManagement and Storage APIs. `Platform.Agent.sln` builds two .NET applications, Service and Agent. The Windows logon library under `Service/Native/CredentialProvider` builds separately with MSVC and does not run as an application.

## Upgrades and credentials

The installer upgrades the existing `PlatformAgent` service to `Platform.Service.exe` while preserving the registered service name, pipe and state. To import data from the earlier agent, use `Install-Service.ps1 -MigrateLegacyState`. The installer stops and disables the earlier service, transfers the matching test VM permit to `Platform\Agent\TestVm`, invokes `--migrate-legacy-state` and removes the managed Credential Provider registration unless native mode was requested.

It checks the backup and staged copy before publishing `ProgramData\Platform\Agent`. Unfinished sessions, Documents, managed account SIDs and protected credentials are preserved. Conflicting journals or records without matching accounts stop the migration. The service verifies the migration receipt before opening the new state directory. Earlier files, profiles and binaries are retained for recovery.

The device credential is stored with machine-scope DPAPI and the state directory is restricted to SYSTEM/administrators. Journals written by earlier agent versions are upgraded on load and the plaintext credential property is removed on the next save. A credential rejected by the backend is marked revoked and is not polled again; an administrator may enroll a replacement device credential over the authenticated UI IPC.

## Device protocol

The [DeviceManagement contract](../../contracts/openapi/device-management.yaml) defines enrollment, heartbeats, commands and session status. New clients, including the planned Android app, can share these HTTP operations. DPAPI, WTS, the Credential Provider and local IPC belong to Windows. A mobile client needs its own implementation and an agreed way to verify user presence. It must never simulate Windows logon or use `testAdapter` in production.

The Agent sends version, `machineReady`, `hasUnfinishedDocuments`, `testAdapter`, the current `sessionId` and progress in the heartbeat `state`. Assignment requires boolean `true` readiness with no active assignment or unfinished documents. Revocation stops further requests. The current session endpoint returns an assigned session in `data.session` or `data.session: null`. The server redelivers unacknowledged commands after 30 seconds. The Agent verifies the command ID in the receipt.

The service receives `sessionId` and `studentId` in a `start_session` command and only `sessionId` in an `end_session` command. The same rules apply to commands already in the queue. The service checks the assignment against the current device session before acting and acknowledges the specific command.

In the device view, `activeSession` contains only the open session ID and its statuses. The server checks teacher access to each student before paginating the history. When student details are hidden, the device state still determines whether ending or recovering the session is available. The teacher log shows status transitions and error categories. Student identifiers in command arguments, raw error messages and file paths are omitted.

## Session lifecycle

The production Core accepts `ACTIVE` only from the enrolled Agent with a prepared profile and confirmed Windows logon. The synthetic adapter sends `testAdapter: true` with no Windows logon confirmation. Core enables it through isolated test configuration with a browser nonce and the existing runtime isolation guard, or through the dedicated Classroom HTTP harness after it verifies the `classroom02_test` database.

An authorized end command and confirmation that the managed user session ended precede `SYNCING_OUT`. If there are no local changes, the Agent posts its last confirmed manifest version and verified snapshot to `POST /api/device-agent/storage/sync`. With no existing Storage space and an empty Documents folder, it posts `{"version":0,"entries":[]}`. Storage initializes the space and verifies the empty snapshot. Core requires a confirmed manifest for the device and student dated from that session’s first `SYNCING_OUT` transition. An earlier sync-in confirmation, an unresolved pending manifest, or a newer archived recovery manifest cannot authorize cleanup. Repeating confirmation of the same settled snapshot returns the existing checkpoint.

DeviceManagement and Storage verify the assignment and receipt in one transaction. They lock the device, session and storage space in that order. Before cleanup the service compares Documents against the confirmed snapshot again. New or modified files require another sync. If partial cleanup left missing files alongside edits, cleanup stays blocked until the missing files are restored. When the `CLOSED` response is lost, the service repeats the report for the same session and waits for confirmation before adopting the next assignment.

## S3 document transfers

The platform agent exchanges authenticated metadata with DeviceManagement and Storage, then uses the returned signed requests for S3. Uploads keep a read-sharing file lock and use bounded streams. Multipart requests run within the configured concurrency and share one bandwidth budget. The agent hashes each part, checks the complete source again before confirmation and validates the server's version, size and SHA-256 receipt.

The existing durable journal stores transfer IDs, expected object identity and completed part hashes. Download checkpoints contain hashes of flushed 8 MiB chunks. On restart the agent verifies these chunks, discards the uncheckpointed tail and requests the remaining range. Upgrade recovery copies any earlier staging partial to the current protected staging directory before checkpoint verification. Signed URLs stay transient. The device credential is attached only to platform metadata requests.

Download partials live in an ACL-protected `.platform-transfer-staging` directory beside Documents. Their location keeps the final rename on the same filesystem and excludes partial files from the Documents manifest. The agent verifies the whole size and SHA-256 before placing a document. Unique existing local bytes receive a verified conflict copy before replacement. SyncIn remains required before ACTIVE. Pending uploads block confirmation, profile cleanup and adoption of another session.

| Variable                                   | Default | Meaning                                                             |
| ------------------------------------------ | ------- | ------------------------------------------------------------------- |
| `PLATFORM_AGENT_TRANSFER_MAX_BYTES`        | 10 GiB  | Configured file bound. Server quotas and limits also apply          |
| `PLATFORM_AGENT_TRANSFER_CONCURRENCY`      | 3       | Maximum parallel multipart requests, bounded to 1–16                |
| `PLATFORM_AGENT_TRANSFER_BYTES_PER_SECOND` | 0       | Shared upload/download bandwidth limit. Zero disables rate limiting |
| `PLATFORM_AGENT_TRANSFER_RETRY_ATTEMPTS`   | 4       | Bounded retry budget with exponential delay and jitter              |
| `PLATFORM_AGENT_TRANSFER_TIMEOUT_SECONDS`  | 900     | Deadline for one transfer attempt. Metadata requests use 30 seconds |

The targeted lifecycle and IPC regressions use a controlled HTTP implementation. Native Windows service restart, reboot, logon, real S3 multipart and large-file fault acceptance require their corresponding isolated integration scenarios. Existing confirmed file hashes avoid repeated downloads. Full manifest scans still re-hash local content, so timestamp-only matching does not establish integrity.

- `Service` → `Platform.Service.exe`. LocalSystem host, session state and journal, synchronization, OS-authenticated named pipes, and an explicit `--console` development mode.
- `Agent` → `Platform.Agent.exe`. Unprivileged Windows Forms app with a JSON `--console` mode. Enrollment requires an administrator. A managed student can request the end of their own session.

## Language and appearance

The desktop and its console messages use the Windows UI language at startup. Russian UI cultures use Russian, all other cultures use English. The sign-in tile uses the Windows sign-in host’s UI language. Changing the web account language does not change Windows. Protocol commands, status codes and JSON property names are identical in both languages.

Choose System, Light, or Dark in the Agent window. The choice is saved for the
current Windows user. The desktop app uses the same base color tokens as the
website, and Windows high contrast takes priority. To set the theme for a single
launch, use `--theme=light`, `--theme=dark`, or `--theme=system`.

## Targeted local verification

```powershell
dotnet build .\apps\agent\Platform.Agent.sln -c Release
dotnet run --project .\apps\agent\Agent -c Verification
dotnet build .\apps\agent\Service -c Verification
dotnet run --project .\apps\agent\Service -c Verification --no-build -- protocol
dotnet run --project .\apps\agent\Service -c Verification --no-build -- recovery
dotnet run --project .\apps\agent\Service -c Verification --no-build -- storage
python .\apps\agent\Service\Tests\ipc_smoke.py
```

The checks in `Service/Tests` cover protocol, recovery and S3, including a 260 MiB streaming upload. Only the `Verification` configuration compiles them. That build cannot run as a service or be installed. `Release` excludes them.

The IPC smoke explicitly disables both native-mode switches. It starts a disposable console process, checks the actual named pipe, then removes only its own temporary test directory. It never registers a service or COM provider and never changes Windows accounts/profiles.

`Install-Service.ps1 -ExpectedSignerThumbprint` requires a valid Authenticode signature from that exact publisher on the service executable and, when supplied, on the Credential Provider DLL. The repository contains no signing key or approved publisher thumbprint; a deployment with a signing policy must supply it, and an unsigned package is rejected in that mode. The installer also rejects packages whose service assembly or Credential Provider version resource does not identify the product as `Platform Agent`.

Run the HTTP scenario against the `backend-test` and `postgres-test` services of the same disposable Compose project with the test S3 overlay. The launcher checks isolation, creates a separate `classroom02_test` database and copies the current PHP sources and installed Composer dependencies into the scenario container. The scenario accepts only the container's dedicated loopback endpoint at `127.0.0.1:19762`.

```powershell
$project = 'platform21-r2-core-test'  # Use your running disposable Compose project name.
$fixture = python apps/backend/tests/Classroom/http-launch.py `
  --source-container "${project}-backend-test" `
  --postgres-container "${project}-postgres-test" | ConvertFrom-Json
dotnet run --project apps/agent/Service -c Verification -- http $fixture.fixturePath
```

The scenario verifies student switching, Storage confirmation before cleanup, conflict recovery from a reloaded Agent journal and revocation of the device credential. It drops a successful Storage confirmation response on the first session's sync-out and verifies that the Agent keeps the local bytes, reloads its journal and recovers the receipt before cleaning up. During the second session it drops the committed `CLOSED` response and checks that a restart releases the device only after the server confirms the same session. Keep the fixture JSON private because it contains synthetic device enrollment material.

## Configuration

Use a base URL without credentials, query parameters or a fragment. The service validates the URL and transfer limits before modifying the journal. `PLATFORM_AGENT_ALLOW_INSECURE_HTTP=1` permits HTTP only on loopback. HTTPS certificate verification stays enabled.

| Variable                                  | Meaning                                                                                                           |
| ----------------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| `PLATFORM_AGENT_BASE_URL`                 | HTTPS Platform URL; default local development URL `http://127.0.0.1:8080` requires explicit insecure-local opt-in |
| `PLATFORM_AGENT_STATE_DIR`                | Private journal/credential directory; default actual ProgramData `Platform\Agent`                                 |
| `PLATFORM_AGENT_DOCUMENTS_ROOT`           | Development test Documents root                                                                                   |
| `PLATFORM_AGENT_ALLOW_INSECURE_HTTP=1`    | Allows HTTP only for loopback; remote addresses always require HTTPS                                              |
| `PLATFORM_AGENT_DANGEROUS_WINDOWS_MODE=1` | Selects the native profile adapter; additionally requires the next guard and an expiring authorized VM permit     |
| `PLATFORM_AGENT_DANGEROUS_MODE=true`      | Separate native-operation guard; insufficient without virtual firmware and matching MachineGuid permit            |
| `PLATFORM_AGENT_ALLOW_CONSOLE_IPC=1`      | Allows the UI to verify a same-user console pipe for local development; leave disabled for installed service      |

`AUTHORIZED → PREPARING → WINDOWS_PROFILE_READY → SYNCING_IN → ACTIVE → ENDING → SYNCING_OUT → STORAGE_CONFIRMED → CLEANUP → CLOSED`; failures preserve local data in `SYNC_PENDING` or `RECOVERY_REQUIRED`. Native ACTIVE requires independent WTS SID evidence. A reboot/lost token invalidates the durable prior logon flag and requires recovery.

See [CREDENTIAL_PROVIDER.md](CREDENTIAL_PROVIDER.en.md) for current executable contracts and [VM_DEPLOYMENT.md](VM_DEPLOYMENT.en.md) for guarded installation, VMware HTTPS, and recovery.
