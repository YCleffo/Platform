# PLATFORM_22 Bug Register

| ID | Area | Description | Status | Resolution / Next Action |
| --- | --- | --- | --- | --- |
| P22-001 | CI | `FRONTEND_07` static inventory drifted after `5b9d1ec0` | **FIXED** | Regenerated `docs/audits/frontend07-coverage.json`. |
| P22-002 | CI | `minimatch` (`GHSA-cf2h-pxjq-68xw`, `GHSA-c859-jr93-m5j4`) and `ws` (`GHSA-37g9-w4hg-h9qr`) | **FIXED** | Updated `apps/frontend` override to `11.0.10` and `ws` in both `apps/frontend` and `scripts/documentation`; `npm audit --audit-level=high` clean. |
| P22-003 | CI | `CVE-2026-107494` & `CVE-2026-124709` in Redis & Mailpit Alpine `libcrypto3`/`libssl3` | **FIXED** | Added `infra/redis/Dockerfile` & `infra/mailpit/Dockerfile` upgrading `libcrypto3`/`libssl3` to `>=3.5.10-r0`; updated Compose & CI. |
| P22-004 | Media | `bindRouter` paused audio on navigation and unmount cleared active track | **FIXED** | Added `GlobalMediaHost.vue`, `GlobalMiniPlayer.vue`, unmount handoff, and removed router pause. |
| P22-005 | Media | `AudioPlayer.vue` downloaded entire audio file for waveform without size limit | **FIXED** | Added `5 MiB` cap, `Content-Length` guard, `AbortController`, and deterministic fallback bars. |
| P22-006 | Messenger | No sequential voice queue, no per-room scroll retention, no media reset on revoke | **FIXED** | Added `activateMessageAudioQueue`, `roomScrollTops`, and `mediaController.reset()`. |
| P22-007 | Workspace | `WorkspaceDashboardView` omitted initial `syncOperations()`, `OperationsCenterDrawer` lacked loading state, `CommandPalette` swallowed search errors | **FIXED** | Fixed all three views. |
| P22-008 | Activity | `AssessmentRunnerPlugin.vue` read `earnedPoints` instead of backend `pointsEarned` | **FIXED** | Updated to `pointsEarned ?? earnedPoints ?? 0`. |
| P22-009 | Education | N+1 query in `AssessmentService::listAssessments()` | **FIXED** | Added `loadVersionStatsBatch()` single-query batching. |
| P22-010 | Notifications | `NotificationsService` did not enforce `inApp`/`realtime` preferences; `NotificationsCenterView` lacked prefs loading/error state | **FIXED** | Added `resolveChannelPreferences()` and prefs loading/retry UI. |
| P22-011 | Activity | `AssessmentConstructor.vue` `short_text` single-string input & `MemoryStudioPlugin.vue` `sequence` mode | **OPEN** | Deferred to next Education/Activity sprint. |
| P22-012 | Notifications | External browser Web Push endpoint reception | **BLOCKED_ENVIRONMENT** | Requires external browser push service endpoint. |
