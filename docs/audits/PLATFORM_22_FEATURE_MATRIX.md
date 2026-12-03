# PLATFORM_22 Feature Matrix

| Area | Feature / Capability | Status | Evidence / Notes |
| --- | --- | --- | --- |
| R3 | Global file viewer | **TESTED** | One `MediaPreviewDialog` in `GlobalMediaHost`. Messenger, Cloud Drive, Education materials, Homework, Student Documents and Assessment use the shared file entry point. |
| R3 | Image gallery | **TESTED** | Fullscreen dialog, lazy thumbnails, adjacent preloading, zoom, reset, rotate, pan, touch gestures and keyboard navigation. |
| R3 | PDF | **TESTED** | Local PDF.js worker, bounded byte-range reads, page navigation, zoom, text search and copy. Chromium verified ticket renewal and download. |
| R3 | Office and text | **TESTED** | Inert previews for supported DOCX, XLSX and PPTX parts, plus text, Markdown, JSON, CSV and source code. |
| R3 | Private file access | **TESTED** | Live Media ACL checks, private Education transfers, real signed URL expiry and renewal, byte limits, cancellation, and upload recovery after a SeaweedFS restart. |
| R3 | Release criterion | **PENDING CI** | [Acceptance and verification evidence](PLATFORM_22_R3_ACCEPTANCE.md). |
| CI / Security | `FRONTEND_07` static API coverage inventory | **PASS** | Regenerated `docs/audits/frontend07-coverage.json`; `--check` exits `0`. |
| CI / Security | `apps/frontend` & `scripts/documentation` `npm audit` | **PASS** | Updated `ws` (`8.23.1`) and `minimatch` (`11.0.10`); `0` high/critical vulnerabilities; `security-dependencies.test.mjs` `2/2` passed. |
| CI / Security | Redis & Mailpit `CVE-2026-107494` / `CVE-2026-124709` | **PASS** | Added `infra/redis/Dockerfile` & `infra/mailpit/Dockerfile` upgrading `libcrypto3` & `libssl3` to `>= 3.5.10-r0`; wired into `compose.yaml`, `compose.ci.yaml`, `.github/workflows/ci.yml`. |
| Global Media | Persistent app-shell playback host & mini-player | **PASS** | `GlobalMediaHost.vue` & `GlobalMiniPlayer.vue` mounted in `WorkspaceShellOverlays.vue`. |
| Global Media | Navigation persistence & inline/global sync | **PASS** | `bindRouter` no longer pauses audio; `unregisterInstance` hands off `audio`/`voice` to `GlobalMediaHost`. |
| Global Media | Queue, sequential voice playback, retry & race guard | **PASS** | `mediaController.ts` `playRequestSeq`, `retry()`, `ended` auto-advance, `mediaController.spec.ts` `6/6` passed. |
| Global Media | Cleanup on logout / session / org / access revoke | **PASS** | `WorkspaceShellOverlays.vue` & `UniversalMessenger.vue` invoke `mediaController.reset()`. |
| Media UI | Bounded waveform extraction (no full large-file fetch) | **PASS** | `AudioPlayer.vue` enforces `5 MiB` cap + `AbortController` + deterministic fallback. |
| Media UI | Recorders `blob:` URL tracking & `DocumentPreview` abort | **PASS** | `AudioRecorder.vue`, `VideoNoteRecorder.vue`, `DocumentPreview.vue`, `VideoPlayer.vue` updated; `MediaPlayer.spec.ts` `10/10` passed. |
| Messenger | Sequential voice queue, scroll retention, access cleanup | **PASS** | `UniversalMessenger.vue` updated. |
| Workspace | Dashboard recent ops, Drawer loading, Palette error state | **PASS** | `WorkspaceDashboardView.vue`, `OperationsCenterDrawer.vue`, `CommandPalette.vue` updated. |
| Education / Activity | Assessment breakdown `pointsEarned`, N+1 batching, Studio/Catalog states | **PARTIAL** | Fixed `AssessmentRunnerPlugin.vue`, `AssessmentService.php`, `ActivityCatalogView.vue`, `ActivityStudioView.vue`; `short_text` array UI & `MemoryStudioPlugin` sequence mode remain open. |
| Notifications | `inApp` & `realtime` preference enforcement & UI states | **PARTIAL** | `NotificationsService.php` & `NotificationsCenterView.vue` updated; external browser Web Push delivery is `BLOCKED_ENVIRONMENT`. |
| Windows Agent | Managed build & tests (`Tests`, `Regression`, `Storage`) | **PASS** | `69/69` passed (`34` + `20` + `15`). |
| Windows Agent | Credential Provider v143 & Hyper-V VM Logon | **BLOCKED_ENVIRONMENT** | Local environment lacks Hyper-V VM logon target & v143 build toolset. |
| R4 | Chat Engine and one Messenger | **IMPLEMENTED** | Core and Education use `/api/chat/*` and `UniversalMessenger`. The Commercial cabinet opens Messenger with Core authorization. |
| R4 | Historical data reconciliation | **TESTED** | PostgreSQL upgrade and replay preserved rooms, members, read cursors, messages, attachments, reactions and notifications. A seeded UUID conflict rolled back. |
| R4 | Legacy runtime and schema | **TESTED** | Education chat routes and implementations removed. Five historical tables are dropped after the migration reconciles their rows. [Inventory](PLATFORM_22_R4_LEGACY_INVENTORY.md) |
| R4 | Platform CI on one SHA | **19 checks required** | [Live check results for the R4 revision](https://github.com/YCleffo/Platform/pull/4/checks) · [Acceptance](PLATFORM_22_R4_ACCEPTANCE.md) |
