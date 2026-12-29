# Platform verification checklist

[Русский](AUDIT.md) · English

Work in `C:\Platform`. Read [AGENTS.en.md](AGENTS.en.md). Check `git status -sb`, `git rev-parse HEAD` and `git worktree list`. Match CI to the exact SHA under review.

## Decisions that must stay manual

- **Shared computers.** Even a closed session can block erasure for both student and teacher. Keep the [block](apps/backend/src/DeviceManagement/Application/DeviceSessionPrivacy.php) until a written decision covers retention periods, data fields and anonymization for both parties. Never bypass it through SQL, a flag or a fictitious case closure.
- **Payouts.** Suspend further payments while a `paid_unapplied` payment, late refund, partial payment or discrepancy with an external transfer remains unexplained. Reconcile payment IDs, merchant, amount, currency and every payout. Follow the [compensation procedure](docs/operations/EXTERNAL_COMPENSATION.en.md).
- **Upgrades.** Keep writes disabled after migration errors, missing grants or configuration, unverified recovery or a client incompatibility. Use a `-QuarantineOnly` database for inspection only.

## Checking changes

1. Identify the changes since the last verified commit, their owners and consumers. The original range was `c4e999f2..b2a39e9e` and subsequent fixes.
2. Reproduce the defect with a failing test. Cover successful and denied actions, lost responses and retries, changes of user or organization and permission revocation. Exercise races on independent connections. Confirm the cause, fix the owning code and run the regression.
3. Use isolated Compose with synthetic data. Keep live databases, SMTP, provider keys and working `.env` files out of the test environment. Keep all safeguards, assertions and CI checks in force. Remove only verified temporary resources from your run.
4. Synchronize the API, client, RU/EN documentation and live schema catalog. Review the diff and status. Publish only at the owner's request. After a push, verify every required job for the published SHA.
5. Keep this checklist focused on active constraints, issues and actions. For each new issue give a path, steps, expected behavior and closure criteria. Report run results in chat.

## Key scenarios

| Area | Expected behavior |
| --- | --- |
| Email and password | Registration takes only the address and locale. Following a GET link confirms nothing. POST with a single-use token and a new password also handles existing `pending_verification` accounts. Resend rotates the token. New Commercial passwords require at least 12 Unicode code points. Existing passwords remain valid for sign-in. |
| Plan changes | Keep the outstanding obligation for a paid upgrade that was never applied. Prevent concurrent customer refunds, automatic compensation and external payments. Cover an older approved request, late confirmation, a second payout ID, a replayed webhook and revoked operator access. |
| Deadlines and activity log | Reuse the original submission key within the original window only. Confirm that no refund exists only after full reconciliation and 24 hours since the last POST. GET and preparation leave the deadline unchanged. Simulate a process crash. Exclude internal actions and operator data from customer logs, filters and counts. |
| Observability | Trace `PlatformCommercialOutboxDead` and `PlatformCommercialLateRefundConflict` from the database row to alert receipt and resolution. Distinguish terminal email failures from retries. |
| Erasure and rooms | Start sessions concurrently with revocation of each association and with erasure. Ownership recovery requires an unavailable sole owner and no processing block. The recipient must be another active member. An outside administrator gets no history. A returning former owner must regain access explicitly. |
| Typing | Check regrading before Activity 013, manual grades and a historic unfinished attempt. Rates above 35 graphemes per second or at most 10 per minute over at least 60 active seconds cannot establish verified speed. Distinguish a missing measurement from zero. |
| Homework | Check first and last successful attempts ordered by submission time and ID, regrading, assignment version, files per submission, return, resubmission and key replay after revocation. Cover student, teacher and parent views and trash. |
| Interface | Keep visible action labels short. Put details and filenames in descriptions. Show payment and deletion consequences. Test RU/EN, 320 px at 140% text size, desktop, three palettes, keyboard use, visible focus and no page-wide horizontal scroll. |

## Before upgrading an installation

1. Follow the [upgrade procedure](docs/operations/SAFE_DATABASE_UPGRADE.en.md). On a separate host restore Core, Commercial, objects and the signed erasure log. Verify source data, logs, free space and lock duration for Realtime 004 and Commercial 00300/00500.
2. On the target code run `php yii runtime:migrations:validate-history` and `php yii runtime:feature-flags:preflight`. Align module flags, including Education and its build. Verify the separate `MEDIA_PLAYBACK_KEY` on all nodes using the [environment guide](docs/operations/ENVIRONMENT.en.md).
3. Approve collection notices including `administrator_invitation`, periods, consent categories and documents. For SMTP verify `CONTROL_PRIVACY_PROVIDER_DECISIONS` and `CONTROL_PRIVACY_PROCESSING_ROLES` for `control_refund_review_notification` with `contact_email` and `refund_review_notification`. Require a successful `php bin/console control:privacy:check`.
4. Upgrade the Commercial client and server together. API v5 rejects token-only confirmation with HTTP 422. Test an old link, existing password and `RefundProviderGateway` adapters with the mandatory callback before dispatching POST.
5. Pause writes, workers and mail. Rehearse a fresh install and an upgrade with data. For combined installations run `python scripts/database/migrate.py all`, then `python scripts/database/provision-runtime-roles.py all` and rerun migrations with no changes. After Commercial 00800 verify `FOR SHARE` and denial of assignment edits for the application role.
6. Reconcile 00600 deadlines and 00700 conflicts against provider history and external transfers. After Activity 014 run the [diagnostic query](apps/backend/resources/diagnostics/typing_regrades.sql) in a read-only transaction. Run `php yii privacy/erasure/residuals` and `php yii chat:deleted-texts --organization=<uuid>` without `--execute`. Avoid bulk regrading and cleanup.
7. Check sign-in, permissions, queues, notifications and alert receipt. Reopen traffic after reconciliation. Follow the upgrade guide for rollback.

## Decisions requiring consultation

- Consult legal counsel on shared sessions, retention and erasure of shared materials, consent from minors and representatives, previous consent versions, retention periods and the basis for repeating erasure after restoration.
- Agree with the owner on historical billing and grade corrections, exceeded plan limits, grace access, bulk cleanup and granting permission to empty shared trash. Measure load at installation scale before changing Realtime periods.

## Web interface regression scenarios · 28–29 December 2026

**58 issues originally reproduced** on `main` at `38e7cfa936dfcbe7738b7aa971d89f1573386fe6`. The observations and code locations below refer to that revision. Recheck each case on the target version. The original checks used Playwright with Chromium 156 and repeated selected cases in Firefox 157, isolated browser sessions, synthetic records and disposable Docker databases. Mobile viewports started at 320 CSS px, including 140% text. Persistence checks compared the interface, API responses and reopened records.

**Priority cases**

- [UI-57](#ui-57) covers restoring a revoked permission when saving from a second session.
- [UI-44](#ui-44) and [UI-45](#ui-45) cover disclosure of draft or outdated grades. [UI-27](#ui-27) covers a blank score becoming a published zero.
- [UI-21](#ui-21) and [UI-33](#ui-33) cover losing a recent answer or leaving a test unsubmitted after a network failure.
- [UI-09](#ui-09) and [UI-55](#ui-55) cover a single incomplete profile blocking person selection and identity confirmation surviving a change of person.
- [UI-04](#ui-04) and [UI-26](#ui-26) cover a missing schedule on short screens and a single game result blocking progress in three workspaces.

**P1** covers lost work, incorrect writes or a blocked workflow. **P2** covers major friction or misleading data. **P3** covers presentation, localization or unnecessary steps. Repeat each case against its acceptance criteria.

| Area | P1 · 18 | P2 · 29 | P3 · 11 |
| --- | --- | --- | --- |
| Access and settings | [UI-01](#ui-01), [UI-15](#ui-15), [UI-57](#ui-57) | [UI-03](#ui-03), [UI-56](#ui-56), [UI-58](#ui-58) | [UI-02](#ui-02) |
| Personal data | [UI-09](#ui-09), [UI-10](#ui-10), [UI-55](#ui-55) | [UI-11](#ui-11) | — |
| Calendar, curricula, lessons and students | [UI-04](#ui-04), [UI-17](#ui-17), [UI-18](#ui-18), [UI-19](#ui-19) | [UI-05](#ui-05), [UI-20](#ui-20) | [UI-31](#ui-31) |
| Drive and documents | — | [UI-06](#ui-06), [UI-38](#ui-38) | [UI-07](#ui-07), [UI-08](#ui-08) |
| Homework and deadlines | [UI-21](#ui-21), [UI-22](#ui-22) | [UI-23](#ui-23), [UI-24](#ui-24), [UI-25](#ui-25), [UI-29](#ui-29), [UI-30](#ui-30) | [UI-16](#ui-16) |
| Tests, launch and submission | [UI-33](#ui-33) | [UI-12](#ui-12), [UI-13](#ui-13), [UI-32](#ui-32), [UI-34](#ui-34), [UI-48](#ui-48) | [UI-14](#ui-14), [UI-49](#ui-49) |
| Grading, review and publication | [UI-27](#ui-27), [UI-41](#ui-41), [UI-44](#ui-44), [UI-45](#ui-45) | [UI-28](#ui-28), [UI-35](#ui-35), [UI-36](#ui-36), [UI-46](#ui-46), [UI-47](#ui-47), [UI-53](#ui-53) | [UI-37](#ui-37) |
| Family workspace and progress | [UI-26](#ui-26) | [UI-39](#ui-39) | [UI-40](#ui-40) |
| Chats and notifications | — | [UI-42](#ui-42), [UI-50](#ui-50), [UI-51](#ui-51), [UI-52](#ui-52) | [UI-43](#ui-43), [UI-54](#ui-54) |

<a name="ui-01"></a>

### UI-01 · P1 · Confirmation survives a change of account or role

- **Location.** Owner → Members → Add by ID, `/accounts/:accountId/members`. [AccountMembersView.vue L129](apps/frontend/src/modules/commercial/account/AccountMembersView.vue#L129).
- **Steps.** Enter the first UUID, leave Technical specialist selected and confirm that the selected record was checked. Replace the UUID and choose Owner.
- **Original behavior.** The checkbox stayed selected and Add stayed available after each change. Escape and reopening cleared only confirmation, retaining the last UUID and Owner role. Confirmation referred to a different record. The original check stopped before granting access. Server MFA and permission checks require separate coverage.
- **Acceptance.** Changing either field clears confirmation and prevents submission until reconfirmed. Cover paste, clearing and reopening.

<a name="ui-02"></a>

### UI-02 · P3 · Technical field names and inconsistent time zones after organization creation

- **Location.** `/admin/organizations` in Russian. [OperationDialog.vue L337](apps/frontend/src/modules/admin/workbench/OperationDialog.vue#L337), [useWorkbenchPresentation.ts L11](apps/frontend/src/modules/admin/workbench/useWorkbenchPresentation.ts#L11).
- **Steps.** Create an organization with a unique code and name, save it and compare timestamps in the response dialog.
- **Original behavior.** The localized creation time was 23:05, alongside `updated At` with `2026-12-28 18:05:43.067516+00` and `archived At`. The two fields were outside date recognition. The formats differed by five hours. A new role and a person update reproduced it. Across midnight the same operation showed two calendar days.
- **Acceptance.** The shared record viewer translates both labels in RU/EN and formats populated dates like the creation date. Test creation, updates and archiving.

<a name="ui-03"></a>

### UI-03 · P2 · Bottom navigation entries overflow the editor

- **Location.** Administrator → Settings → Bottom navigation, `/admin/interface/bottom-nav`, RU, 320 × 680 CSS px, 140% text, dark theme. [BottomNavigationSettingsView.vue](apps/frontend/src/modules/settings/BottomNavigationSettingsView.vue), [AppSortableList.vue L367](apps/frontend/src/shared/ui/fields/AppSortableList.vue#L367).
- **Steps.** Open the default set with Workspace, remove it and reset the defaults.
- **Original behavior.** Each row was 314 px in a 262 px list. Position numbers 1–4 began off screen near x=324 and all right edges were clipped. Removing the long entry restored 262 px rows and visible numbers. Reset brought back the problem. Document width stayed at 320 px.
- **Acceptance.** Keep the number, drag handle and remove button inside each card for long labels. Check dragging and Alt+↑/↓ at 320 px and 140%.

<a name="ui-04"></a>

### UI-04 · P1 · A short phone screen hides the entire schedule

- **Location.** Teacher → `/calendar` → Day, RU, dark theme, 140% text, reduced motion. [CalendarView.vue L188](apps/frontend/src/modules/education/CalendarView.vue#L188), [AppCalendar.vue L346](apps/frontend/src/shared/ui/calendar/AppCalendar.vue#L346).
- **Steps.** Create a 10:00–11:00 meeting and open its day at 320 × 568 CSS px. Tuesday, 23 February 2027 made the date wrap to three lines. Try scrolling, then increase the viewport height.
- **Original behavior.** The filter showed one event and the meeting existed in the DOM. The action and period bars left `.app-calendar__content` with `clientHeight = 0` and `scrollHeight = 151`. The outer area could not scroll. Heights of 600, 620 and 640 px left 0, 4 and 24 px respectively. Desktop opened the meeting. Firefox 157 also showed zero available height for two events occupying 242 px.
- **Acceptance.** Reach the first and last entries by scrolling. Read and open them with keyboard and touch. Cover day, week and list views with events and empty periods.

<a name="ui-05"></a>

### UI-05 · P2 · Calendar returns to the original day after saving a different date

- **Location.** Teacher → `/calendar` → Add event. [CalendarView.vue L206](apps/frontend/src/modules/education/CalendarView.vue#L206), [CreateView.vue L176](apps/frontend/src/modules/education/CreateView.vue#L176).
- **Steps.** Open 19 January 2027 in Day view. Start a meeting, enter its name, change both dates to 23 February 2027, 10:00–11:00 and save.
- **Original behavior.** `POST /api/education/events` returned 201, then `/calendar?date=2027-01-19` showed 18–24 January with an empty period. The event opened on 23 February. Success reused the cancellation URL based on the original `date`, inviting duplicate creation.
- **Acceptance.** Show the meeting on the actual start day in the schedule time zone after saving. Cancellation keeps the original period. Cover Day, List and events crossing midnight.

<a name="ui-06"></a>

### UI-06 · P2 · Moving a file to its current folder changes its modification time

- **Location.** `/drive` → file menu → Move to folder. [useDriveMutations.ts L143](apps/frontend/src/modules/storage/useDriveMutations.ts#L143), [MediaService.php L1199](apps/backend/src/Media/Application/MediaService.php#L1199).
- **Steps.** Upload a file into a folder, note Modified, wait until the next minute, accept the current folder as the destination and save twice.
- **Original behavior.** Each `POST /api/media/:id/move` returned 200 and “File moved.” The path was unchanged but the timestamp used for sorting went from 23:12 to 23:13. The client sent every selected file and the server changed `updated_at` even for identical paths.
- **Acceptance.** Leave time unchanged and suppress misleading success messages for unchanged destinations. For bulk moves compare each actual folder, including cross-folder search results.

<a name="ui-07"></a>

### UI-07 · P3 · The listed total covers the entire Drive in an empty folder

- **Location.** `/drive`, RU/EN. [DriveHeader.vue L18](apps/frontend/src/modules/storage/DriveHeader.vue#L18), [useDriveFiles.ts](apps/frontend/src/modules/storage/useDriveFiles.ts), [MediaService.php L1043](apps/backend/src/Media/Application/MediaService.php#L1043).
- **Steps.** Upload the only file into a folder, move it to the root and refresh the original folder. Also try a root search with no matches.
- **Original behavior.** “Listed: 1 · 61 B”, “No files uploaded yet.” and the action to delete the empty folder appeared together. Searches retained the global count and size. The API distinguished total storage from matches, while the heading described global data as listed data.
- **Acceptance.** Label the Drive total explicitly or show figures for the current selection. Distinguish an empty folder, empty search and empty Drive.

<a name="ui-08"></a>

### UI-08 · P3 · Drive cards ignore the application language for dates

- **Location.** `/drive`, table and grid. [DriveFileLink.vue L41](apps/frontend/src/modules/storage/DriveFileLink.vue#L41), [DriveFileTable.vue L82](apps/frontend/src/modules/storage/DriveFileTable.vue#L82).
- **Steps.** In a `ru-RU` browser choose English in the application. Open an uploaded file in the list, switch to grid and return.
- **Original behavior.** The same file showed “Dec 28, 2026, 11:10 PM” in the table and “28 дек. 2026 г., 23:10” in the grid. Other labels and `lang` remained English. The grid called `formatDateTime` without the selected locale.
- **Acceptance.** Keep both views consistent even when application and browser languages differ. Test Russian in an English browser without reloading.

<a name="ui-09"></a>

### UI-09 · P1 · A single incomplete profile blocks request registration for the entire page

- **Location.** Operator with permission to read people → `/admin/privacy` → New request. [PrivacyPersonPicker.vue L28](apps/frontend/src/modules/admin/privacy/PrivacyPersonPicker.vue#L28), [privacyOperator.ts L145](apps/frontend/src/shared/api/core/privacyOperator.ts#L145).
- **Steps.** Create a personal account and leave the name blank. Include named profiles on page one. Open the person picker in a new request and retry.
- **Original behavior.** `GET /api/core/persons?limit=25&offset=0` returned 200 with seven unnamed records out of 25, then 15 in a repeat case. An unexpected-response error replaced the options. Retry fetched the same page. Named people and later pages were unreachable, although the account creation dialog loaded people correctly.
- **Control case.** On fresh Core without Education the same operator saw 20 options for 20 complete profiles. Adding one entry with `personal_name_pending=true` and empty first and last names produced 21 records and zero options, including after retry. Completing both names in People restored 21 options. All responses were HTTP 200. [039_personal_registration_name.sql L9](apps/backend/migrations/sql/039_personal_registration_name.sql#L9).
- **Cause.** Registration and the underlying model allowed empty names until completion. The `items.every` check required both names on every record, rejecting the entire page. [RegisterPersonalAccount.php L27](apps/backend/src/Core/Account/Application/RegisterPersonalAccount.php#L27), [core-organizations-accounts.yaml L737](contracts/openapi/core-organizations-accounts.yaml#L737).
- **Acceptance.** Load mixed pages, allow pagination and offer an unambiguous ID-based label for unnamed records. Still reject invalid field types. Test the first incomplete profile appearing on page two.

<a name="ui-10"></a>

### UI-10 · P1 · Escape silently clears a partially completed request

- **Location.** `/admin/privacy` → New request. [PrivacyOperatorRequests.vue L120](apps/frontend/src/modules/admin/privacy/PrivacyOperatorRequests.vue#L120), [PrivacyOperatorRequests.vue L320](apps/frontend/src/modules/admin/privacy/PrivacyOperatorRequests.vue#L320).
- **Steps.** Change the channel from Paper document to Email. Enter two evidence references such as `case://sample/review-002` and `case://sample/guard-002`. Close menus. Press Escape in a field and reopen the form.
- **Original behavior.** The dialog closed immediately. Both references were blank and the channel was Paper again, even without selecting a person. Opening reset the data and the close guard was disconnected. [AppFormDialog.vue L13](apps/frontend/src/shared/ui/overlays/AppFormDialog.vue#L13).
- **Acceptance.** Confirm closing a changed form. Declining retains input and focus. Confirming clears sensitive fields. Test Escape, close and cancel separately from dismissing a menu.

<a name="ui-11"></a>

### UI-11 · P2 · The operator can try to verify a revoked representation

- **Location.** `/admin/privacy/registry` → Representatives' authority. [catalog.ts L638](apps/frontend/src/modules/admin/workbench/catalog.ts#L638), [useWorkbenchPresentation.ts L38](apps/frontend/src/modules/admin/workbench/useWorkbenchPresentation.ts#L38).
- **Steps.** Load both verified and revoked legal representation records. On the revoked row choose Actions → Verify authority → Save.
- **Original behavior.** Both showed Other status with `verified` or `revoked`. Verification remained active for `revoked`. `POST /api/core/privacy/representations/:id/verify` returned 422 and the UI offered a retry. The server accepted only `declared` or `verification_pending`. The revoked relationship remained revoked. [LegalRepresentationService.php L72](apps/backend/src/Core/Privacy/Application/LegalRepresentationService.php#L72).
- **Acceptance.** Translate distinct statuses into RU/EN. Hide invalid verification actions or disable them with a reason. If another tab revokes the relationship, refresh the row after rejection and explain the change.

<a name="ui-12"></a>

### UI-12 · P2 · Test preview reports an outage while connected

- **Location.** Tests in `/activities/studio` and `/assessments/new` → Preview. [AssessmentPreviewPane.vue L36](apps/frontend/src/modules/activity/components/AssessmentPreviewPane.vue#L36), [AssessmentRunnerPlugin.vue L165](apps/frontend/src/modules/activity/plugins/AssessmentRunnerPlugin.vue#L165).
- **Steps.** Online, create a standard test with a True/False question. Preview it, select Sync and repeat on a published version.
- **Original behavior.** Chromium and Firefox reported local answer storage until reconnection. In Chromium `navigator.onLine` was `true`, the API was reachable and creation and publication returned 201 and 200. Sync issued no request and the warning remained. Preview omitted the Boolean `isOnline` prop and the `retry-sync` handler.
- **Acceptance.** Remove false warnings, promises of delivery and inactive actions from preview. Keep offline warnings, storage and later synchronization during real attempts.

<a name="ui-13"></a>

### UI-13 · P2 · Preview answers remain editable after submission

- **Location.** Standard test preview. [AssessmentRunnerPlugin.vue L147](apps/frontend/src/modules/activity/plugins/AssessmentRunnerPlugin.vue#L147), [AssessmentPreviewPane.vue L36](apps/frontend/src/modules/activity/components/AssessmentPreviewPane.vue#L36).
- **Steps.** Answer True, choose Finish and confirm Submit answers. Change to False and finish again.
- **Original behavior.** A warning promised editing would end after submission. Instead the dialog closed, answers remained editable and submission could be repeated without a result or explanation. Preview had no `submit` handler. No real attempt was sent.
- **Acceptance.** If completion is demonstrated, show a local result or an explicit final screen with restart. Otherwise omit the ineffective confirmation. Never create submissions or grades in preview.

<a name="ui-14"></a>

### UI-14 · P3 · The editor uses an example as a field name and miscounts questions and points

- **Location.** `/assessments/new` and Tests in `/activities/studio`. [AssessmentMetadataForm.vue L26](apps/frontend/src/modules/activity/components/AssessmentMetadataForm.vue#L26), [AssessmentQuestionList.vue L69](apps/frontend/src/modules/activity/components/AssessmentQuestionList.vue#L69).
- **Steps.** In Russian, name the test. Add a one-point True/False question, then a one-point Short answer question. Compare the published test editor.
- **Original behavior.** A required label reading “Например, Основы циклов в Python *” remained above the filled field. The summaries displayed “1 вопросов · 1 баллов” and “2 вопросов · 2 баллов”.
- **Acceptance.** Keep a permanent test title label. Show the example in the empty field. Inflect questions and points independently. Check 1, 2, 5, 11 and 21 in both editors.

<a name="ui-15"></a>

### UI-15 · P1 · Flag confirmation survives changes of code and state

- **Location.** Administrator → `/admin/settings?tab=flags` → Add flag. [ConfigFlagsPanel.vue L125](apps/frontend/src/modules/admin/configuration/ConfigFlagsPanel.vue#L125), [ConfigFlagsPanel.vue L177](apps/frontend/src/modules/admin/configuration/ConfigFlagsPanel.vue#L177).
- **Steps.** Enter `audit.visual` and confirm the change. Toggle Enabled and change the code to `audit.visual2`.
- **Original behavior.** `#config-flag-ack` remained checked and Save stayed enabled although both the target and the action had changed. The original check stopped before submission.
- **Acceptance.** Require fresh confirmation after any material change, for creation and editing. Compare the separate form in UI-01.

<a name="ui-16"></a>

### UI-16 · P3 · Assignment history shows three dictionary keys

- **Location.** Teacher → `/homework/:id` → Assignment history. [HomeworkDetailView.vue L357](apps/frontend/src/modules/education/homework/HomeworkDetailView.vue#L357), [i18n.ts L471](apps/frontend/src/modules/education/i18n.ts#L471).
- **Steps.** Create a text assignment for a group containing a student. Publish, edit its description, close submissions and archive. Reload and compare all five versions in RU/EN.
- **Original behavior.** Versions 1 and 3 showed Created and Terms changed. Versions 2, 4 and 5 displayed `education.homeworkEventpublish`, `education.homeworkEventclose` and `education.homeworkEventarchive` in both languages. The dictionary used `published`, `closed` and `archived`. The heading status was correct.
- **Acceptance.** Translate every stored `revision.action`, including older records and additions of recipients throughout the lifecycle.

<a name="ui-17"></a>

### UI-17 · P1 · Leaving a curriculum loses new module and lesson input

- **Location.** Curricula → existing curriculum with a module, `/programs/:id`. [ProgramView.vue L356](apps/frontend/src/modules/education/ProgramView.vue#L356).
- **Steps.** Fill in Title and Description under Add module and the title under Add lesson. Follow the top Curricula link and reopen the curriculum.
- **Original behavior.** Firefox showed no confirmation and the fields came back empty. Escape protection worked for the curriculum creation dialog. Opening a module within the same curriculum and returning via All modules preserved input.
- **Acceptance.** Offer to stay or discard before leaving a changed form. Staying preserves input and a successful submission clears the warning. Test the top link, menu and browser Back.

<a name="ui-18"></a>

### UI-18 · P1 · Saving one module resets edits in another open form

- **Location.** `/programs/:id` with two modules. [ProgramView.vue L69](apps/frontend/src/modules/education/ProgramView.vue#L69), [ProgramView.vue L120](apps/frontend/src/modules/education/ProgramView.vue#L120).
- **Steps.** Edit both modules. Rename the first and change the second description. Save only the first.
- **Original behavior.** Firefox recorded one successful `PUT /api/education/curriculum-modules/:id` with HTTP 200. The first edit persisted but the second form reverted to the original text. Chromium behaved similarly. Adding a lesson to the first module with HTTP 201 also reset the second. On refresh `watch(data)` repopulated all module and lesson drafts.
- **Acceptance.** Refresh the submitted form and preserve unfinished edits elsewhere. Cover two module forms, a lesson form and creation in a neighboring module. Surface a conflict before replacing text if the same data changed remotely.

<a name="ui-19"></a>

### UI-19 · P1 · Archiving a module or lesson silently saves unfinished edits

- **Location.** `/programs/:id` → Edit a module or lesson → Archive. [ProgramView.vue L120](apps/frontend/src/modules/education/ProgramView.vue#L120), [ProgramView.vue L147](apps/frontend/src/modules/education/ProgramView.vue#L147).
- **Steps.** Change the title and description. Skip Save and select Archive. Confirm the dialog about groups retaining the assigned curriculum version. Open the curriculum in another browser.
- **Original behavior.** The request included the entire draft with `archived: true`. Both module and lesson updates returned 200. The other browser showed both new fields in the archive. Confirmation omitted the target name and the fact that edits would be saved.
- **Acceptance.** Name the target and explain what happens to edits. Archive the last saved version or require an explicit Save and archive choice. Cancellation preserves both the record and draft.

<a name="ui-20"></a>

### UI-20 · P2 · An invalid end time triggers a time zone warning

- **Location.** `/lessons/new` and `/lessons/:id/edit`. [CreateView.vue L214](apps/frontend/src/modules/education/CreateView.vue#L214), [LessonEditView.vue L123](apps/frontend/src/modules/education/LessonEditView.vue#L123).
- **Steps.** For a group in `America/Phoenix`, enter 24 February 2027, start 10:00 and end 09:00. Save. Repeat with 10:00–10:00 when editing.
- **Original behavior.** Both forms warned that the time must exist and be unambiguous in the selected zone. Both times existed. Neither field flagged the interval. Submission was correctly blocked and changing the end to 11:00 succeeded. Ordering and time zone conversion used the same error path.
- **Acceptance.** Explain beside the end field that it must follow the start. Reserve the time zone warning for ambiguous and nonexistent times. Also check the shared event form.

<a name="ui-21"></a>

### UI-21 · P1 · Refresh after a network failure discards the student's latest answer

- **Location.** Student → `/student/homework/:id`, text assignment. [StudentHomeworkView.vue L48](apps/frontend/src/modules/education/homework/StudentHomeworkView.vue#L48), [StudentHomeworkView.vue L151](apps/frontend/src/modules/education/homework/StudentHomeworkView.vue#L151).
- **Steps.** Save answer A as a draft. Replace it with B. Go offline and save the draft again. Reconnect and use the proposed Refresh arrow.
- **Original behavior.** A returned 200. B failed with `net::ERR_INTERNET_DISCONNECTED`. B was visible but locked together with Save and Submit. The application requested a refresh before retrying. GET returned 200 and silently restored A, which could then be submitted. Two different B values reproduced this. Each server response reset input through `watch(data)`.
- **Acceptance.** Preserve unsynchronized text during reconciliation. If B reached the server, mark it saved. If the server has A, offer to save or discard B explicitly. Offer a choice on conflict. Cover failure before send, a lost response after writing and isolation across accounts, organizations and assignments.

<a name="ui-22"></a>

### UI-22 · P1 · My assignments leaves an edited answer without warning

- **Location.** The same student assignment with a working connection. [StudentHomeworkView.vue L93](apps/frontend/src/modules/education/homework/StudentHomeworkView.vue#L93).
- **Steps.** Open a saved text draft, change it and verify the unsaved changes indicator. Follow the top My assignments link and reopen the assignment.
- **Original behavior.** Submission was disabled until saving, but navigation was immediate without confirmation or automatic save. The previous server version returned, without a network failure or refresh.
- **Acceptance.** Use shared navigation and reload protection for changed answers. Staying retains the text and restores focus. Allow free navigation after a successful save.

<a name="ui-23"></a>

### UI-23 · P2 · A parent sees In progress before the child opens the assignment

- **Location.** Compare `/parent/home` and `/parent/homework` against `/homework/:id`. [ParentReadService.php L206](apps/backend/src/Education/Application/ParentReadService.php#L206), [ParentHomeworkList.vue L107](apps/frontend/src/modules/education/parent/ParentHomeworkList.vue#L107).
- **Steps.** Give a verified representative access to the child. Publish a group assignment with a future deadline. Leave it untouched. Compare the teacher's recipients list with both parent views.
- **Original behavior.** The teacher saw Not started without a submission date. Both parent views showed In progress because a missing work record defaulted to `IN_PROGRESS`. The teacher view distinguished no draft from a saved draft.
- **Acceptance.** Keep Not started, In progress and submitted states consistent per recipient. Check before opening, after viewing, after the first save and after submission.

<a name="ui-24"></a>

### UI-24 · P2 · An archived task appears among upcoming deadlines without an archive label

- **Location.** `/parent/home` → Assignments and upcoming deadlines, `/parent/homework` and `/parent/schedule`. [ParentReadService.php L215](apps/backend/src/Education/Application/ParentReadService.php#L215), [ParentHomeworkList.vue L38](apps/frontend/src/modules/education/parent/ParentHomeworkList.vue#L38), [learningEvents.ts L69](apps/frontend/src/modules/education/portal/learningEvents.ts#L69).
- **Steps.** Publish an assignment with a future deadline. Close submissions and archive it. As the parent of a student without an answer, reload Home and open Assignments.
- **Original behavior.** The teacher saw archived version 5. Parent `home` and `homework` responses included `status: ARCHIVED`, but upcoming deadlines showed In progress. The full list gave no indication of closure. Active and archived entries looked alike. On 28 February 2027 the parent calendar showed the archived fractions test at 18:25 as Due · In progress. The UI relied solely on the answer state.
- **Acceptance.** Show only work open for submission among upcoming deadlines. Distinguish published, closed and archived assignments in history independently of the answer state. Test archived work with and without answers.

<a name="ui-25"></a>

### UI-25 · P2 · A parent sees all work submitted on time before any submission

- **Location.** `/parent/home` → No overdue work. [LearningAnalytics.vue L103](apps/frontend/src/modules/education/portal/LearningAnalytics.vue#L103), [i18n.ts L1257](apps/frontend/src/modules/education/i18n.ts#L1257).
- **Steps.** Assign work due in two days. Leave it unsubmitted and compare the parent summary with the assignments below.
- **Original behavior.** The summary claimed all homework was submitted on time. An outstanding assignment appeared below it, and the teacher had neither an answer nor a submission date. The check covered overdue and returned work only.
- **Acceptance.** Report the absence of overdue work accurately. Claim timely submission only when supported by data. Cover no assignments, future deadlines, late submissions and returned work.

<a name="ui-26"></a>

### UI-26 · P1 · A single Platform Logic result blocks progress for the student, parent and group

- **Location.** `/student/progress` list and calendar, `/parent/progress` and `/groups/:id/activities` with Platform Logic selected. [activityApi.ts L56](apps/frontend/src/modules/education/activityApi.ts#L56), [api.ts L242](apps/frontend/src/modules/education/parent/api.ts#L242), [AchievementService.php L401](apps/backend/src/Education/Application/AchievementService.php#L401).
- **Steps.** Complete five logic rounds as a student. Open My progress. Select that child and the game date as the parent. As the teacher select the group → Exercises and games → Platform Logic → Whole group.
- **Original behavior.** All three screens reported an invalid server response even after refresh. The teacher could still see a 5/5, 100% game row. Progress returned HTTP 200 with `totalRounds: 5`, `correctAnswers: 5`, `accuracy: 100` and no `errors`. Requiring integer `errors` for both logic and typing invalidated the entire summary.
- **Control case.** The same child's charts worked for 20–27 December. Including 28 December added a game and triggered the error. A child without games worked. Switching back reproduced it. Filtering the group to a single student also failed.
- **Acceptance.** Align the API and shared validator for each exercise type. Check 5/5, partial and mixed histories. Show summaries and charts in all three views. Keep unknown error counts distinct from zero.

<a name="ui-27"></a>

### UI-27 · P1 · Clearing an optional score publishes zero for a correct answer

- **Location.** Teacher → Tests and surveys → Attempts and review → completed attempt. [UnifiedAttemptResultPanel.vue L257](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L257), [UnifiedAttemptResultPanel.vue L100](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L100).
- **Steps.** Auto-grade a one-question test at 1/1. Clear the question score (0–1) with Backspace, Tab to the overall comment, leave the score blank and choose Save and publish.
- **Original behavior.** The optional empty field had `validity.valid = true`. The form sent `pointsEarned: 0`. The server returned 200. The 100% pass became a 0% fail, history showed 1 → 0 and the student saw 0/1 on Home. Re-entering one and publishing restored it.
- **Acceptance.** Distinguish a missing value from an explicit zero. Require a score or retain the existing one when unchanged. Test clearing, zero, half a point and comment-only edits. Check the student's score and history.

<a name="ui-28"></a>

### UI-28 · P2 · A cleared question comment reappears after a success message

- **Location.** The same review screen. [UnifiedAttemptResultPanel.vue L105](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L105), [ActivityGradingService.php L338](apps/backend/src/Activity/Application/ActivityGradingService.php#L338).
- **Steps.** Save and publish both a question comment and an overall comment. Clear both, save and publish again, then reload.
- **Original behavior.** HTTP 200 and a saved message appeared. The overall comment was cleared. The question comment returned immediately and persisted after reload. The client omitted an empty `comment`, which the server treated as unchanged. Prior success feedback also persisted while editing.
- **Acceptance.** Distinguish explicit deletion from no change. Remove cleared comments from both the review and the published result. Clear previous success feedback on edit.

<a name="ui-29"></a>

### UI-29 · P2 · The student's name disappears in homework review

- **Location.** `/homework/:id` → recipient row → `/homework/submissions/:id`. [HomeworkReviewView.vue L133](apps/frontend/src/modules/education/homework/HomeworkReviewView.vue#L133), [HomeworkService.php L187](apps/backend/src/Education/Application/HomeworkService.php#L187), [PostgresHomeworkStore.php L104](apps/backend/src/Education/Infrastructure/PostgresHomeworkStore.php#L104).
- **Steps.** Assign group text work. Submit as a named student. As teacher, follow that name from the list. Repeat after returning, resubmission and acceptance.
- **Original behavior.** The list showed the name but all four detail states showed Name missing. HTTP 200 included the correct `recipient.personId` and no `recipient.name`. Accept and Return for revision confirmations also omitted the name, making several open reviews easy to confuse.
- **Acceptance.** Show consistent names for authorized reviewers, including direct entry and reload. Test matching surnames, genuinely empty names and unchanged access restrictions.

<a name="ui-30"></a>

### UI-30 · P2 · Open submission and review screens keep showing an outdated answer

- **Location.** Two concurrent sessions, student and teacher. [StudentHomeworkView.vue](apps/frontend/src/modules/education/homework/StudentHomeworkView.vue), [HomeworkReviewView.vue](apps/frontend/src/modules/education/homework/HomeworkReviewView.vue).
- **Steps.** Keep the review open after returning the work. Refresh as the student, edit, save and resubmit. Return to the teacher, accept the work and inspect the student's already open page.
- **Original behavior.** The student saw Resubmitted, version 2. After over 30 seconds the teacher still saw Returned, version 1 and no review actions. Reload showed version 2 and its actions. After acceptance the student still saw Resubmitted for over 20 seconds until reloading revealed Reviewed and a comment. Neither screen offered explicit refresh.
- **Acceptance.** Update on relevant events and tab return. Offer refresh if subscriptions are unavailable. Preserve unsaved answers and feedback, and prevent writes against stale versions.

<a name="ui-31"></a>

### UI-31 · P3 · Switching tabs marks an empty student form as edited

- **Location.** `/students/new`. [CreateView.vue L87](apps/frontend/src/modules/education/CreateView.vue#L87), [CreateView.vue L291](apps/frontend/src/modules/education/CreateView.vue#L291).
- **Steps.** Open Add student, switch from New student to Select existing without making a selection or entering data, then choose Back or Cancel.
- **Original behavior.** The unsaved changes indicator appeared and leaving required confirmation. Switching back cleared the warning because the comparison included `studentMode`.
- **Acceptance.** Allow tab changes on an empty form without confirmation. Protect actual person or group selections and entered data, even after switching tabs.

<a name="ui-32"></a>

### UI-32 · P2 · Saving an assessment draft loses the question flag

- **Location.** Student → `/student/assessments/:id`. [AssessmentRunnerPlugin.vue L51](apps/frontend/src/modules/activity/plugins/AssessmentRunnerPlugin.vue#L51), [AssessmentRunnerPlugin.vue L122](apps/frontend/src/modules/activity/plugins/AssessmentRunnerPlugin.vue#L122).
- **Steps.** Answer True, flag the question and save a draft. Verify Saved and Flagged: 1. Check the count in Finish, return to the test and reload.
- **Original behavior.** `PUT …/draft` returned 200. The answer and running timer survived. The flag count disappeared and Flag replaced Unflag. This happened twice. Flags lived in component state and only answers were restored.
- **Acceptance.** Restore flags by question ID with the saved attempt, including flags changed after the last answer edit. Start a different attempt with no inherited flags.

<a name="ui-33"></a>

### UI-33 · P1 · Completing an offline test saves only a draft without explaining resubmission

- **Location.** Real test attempt, `/student/assessments/:id`. [ActivityRunnerView.vue L681](apps/frontend/src/modules/activity/ActivityRunnerView.vue#L681), [ActivityRunnerView.vue L770](apps/frontend/src/modules/activity/ActivityRunnerView.vue#L770).
- **Steps.** Answer a question, go offline and read the notice promising local storage and later delivery. Choose Finish → Submit answers and reconnect.
- **Original behavior.** `POST …/submit` failed with `ERR_INTERNET_DISCONNECTED` and initially showed a network error. Only `PUT …/draft` and a GET succeeded with 200 after reconnecting. The warning disappeared while the timer continued and the attempt stayed In progress. The teacher saw no result. Only a second manual online submission produced a grade.
- **Acceptance.** Distinguish draft synchronization from final submission. Explain when the student must act. After reconciling, keep a visible Resubmit action until completion. Cover failure before send, loss of a successful response and time expiry.

<a name="ui-34"></a>

### UI-34 · P2 · A completed test on student Home starts a loop of attempt creation

- **Location.** `/student/home` → Tests and surveys → a test allowing one attempt. [portalHome.ts L34](apps/frontend/src/modules/education/portal/portalHome.ts#L34), [ActivityRunnerView.vue L318](apps/frontend/src/modules/activity/ActivityRunnerView.vue#L318).
- **Steps.** Submit before the deadline and confirm the grade. Reload the test or click its name on Home again. Retry.
- **Original behavior.** Home already showed a published result. The `assignmentId` link repeated `POST /api/activity/items/:id/attempts`, receiving 409 `max_attempts_reached`. A generic load failure prompted identical retries at both 0% and 100%. A direct notification link opened the result.
- **Acceptance.** Open the accessible existing result at the limit or explain that attempts are exhausted and offer a return link. Separate result viewing from starting a further attempt. Preserve answer visibility rules.

<a name="ui-35"></a>

### UI-35 · P2 · Reviewers can invoke three invalid actions on unfinished attempts

- **Location.** `/assessments/:id/results/:attemptId`. [AssessmentResultsWorkspaceView.vue L292](apps/frontend/src/modules/education/assessment/AssessmentResultsWorkspaceView.vue#L292), [UnifiedAttemptResultPanel.vue L286](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L286), [ActivityGradingService.php L310](apps/backend/src/Activity/Application/ActivityGradingService.php#L310).
- **Steps.** Start an assigned test as a student without submitting. Reopen Attempts and review as the teacher. Select the attempt under All attempts, enter a comment and try Save draft, Save and publish and Regrade.
- **Original behavior.** History showed only the start and the student's timer was running. All three actions were enabled. Two `review` requests and one `regrade` returned 409. `attempt_not_reviewable` appeared as a generic load failure with retry. Review became available after real submission.
- **Acceptance.** Check both permission and attempt state. Explain when grading is unavailable and update the actions and details after a concurrent state change.

<a name="ui-36"></a>

### UI-36 · P2 · An out-of-range score appears as a loading error

- **Location.** Completed attempt → Question points (0–1). [UnifiedAttemptResultPanel.vue L257](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L257), [UnifiedAttemptResultPanel.vue L297](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L297).
- **Steps.** Enter 2 in a field with maximum 1 and save the draft.
- **Original behavior.** Despite `max=1`, the form sent a POST. The server correctly returned 422 `invalid_score_bounds`. Generic retry feedback gave no hint about the value. The original grade survived.
- **Acceptance.** Flag the affected question, focus the first invalid input and prevent clearly invalid submissions. Handle server rejection similarly while preserving comments and other grades.

<a name="ui-37"></a>

### UI-37 · P3 · Russian views expose internal answer values and English exercise summaries

- **Location.** Assessment review, exercise results, achievements and progress. [UnifiedAttemptResultPanel.vue L83](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L83), [AssessmentActivityPlugin.php L236](apps/backend/src/Activity/Infrastructure/Plugins/AssessmentActivityPlugin.php#L236), [LogicActivityPlugin.php L178](apps/backend/src/Activity/Infrastructure/Plugins/LogicActivityPlugin.php#L178), [014_activities_achievements.sql L61](apps/backend/migrations/education/014_activities_achievements.sql#L61).
- **Steps.** In Russian, answer True on a True/False test and complete five Platform Logic rounds. Check the student result, teacher review and `/student/achievements`.
- **Original behavior.** The teacher saw the literal `true` beside a localized correct answer. The student saw `Scored 1 / 1 (100%).` and `Solved 5 of 5 logic rounds (100%).` below Russian results. Built-in achievements such as `Logic explorer` and `Homework accepted` and their descriptions stayed in English. Progress showed “1 баллов”. A partial grade used “0,25 / 1” in the summary and “0.25 / 1” in the detail.
- **Acceptance.** Format actual and correct answers consistently. Translate system summaries and achievements from codes and data with locale-sensitive numbers and plurals. Preserve author text and applied migrations.

<a name="ui-38"></a>

### UI-38 · P2 · A long student document filename extends beyond the screen

- **Location.** My documents, `/student/documents`, 320 × 640 CSS px, 140% text, custom dark palette and motion off. [StudentDocumentRow.vue L45](apps/frontend/src/modules/education/student/StudentDocumentRow.vue#L45), [AppFileIdentity.vue L123](apps/frontend/src/shared/ui/media/AppFileIdentity.vue#L123).
- **Steps.** Upload “Урок №1 текст с длинным именем для проверки переносов и сортировки.txt” to “Математика/Черновики”. Compare the card with the Enter preview and the same card after renaming it to “Дроби.txt”.
- **Original behavior.** A 218 px details area contained a 620 px name button ending at x=697. The 320 px main area had `scrollWidth=697`. There was no page-level horizontal scroll and the name stopped at the edge without an ellipsis or extension. Preview showed it in full. Renaming restored 320 px content.
- **Acceptance.** Wrap or shorten names meaningfully while preserving the extension. Make full names available through touch and keyboard. Cover unbroken strings and other lists using the shared component.

<a name="ui-39"></a>

### UI-39 · P2 · Parent Home notifications display only dates

- **Location.** `/parent/home` → Notifications. [portalHome.ts L62](apps/frontend/src/modules/education/portal/portalHome.ts#L62), [LearningOverview.vue L206](apps/frontend/src/modules/education/portal/LearningOverview.vue#L206), [NotificationsCenterView.vue L193](apps/frontend/src/modules/notifications/NotificationsCenterView.vue#L193).
- **Steps.** Verify representation and assign homework to the child. Open parent Home, follow the count to the full inbox, return and select another child.
- **Original behavior.** One new notification appeared above three date and time rows with empty `strong` elements. The issue occurred for two children at 320 and 1280 px. The `notifications.unread` widget returned 200 with a `kind` and empty `title`. `/parent/notifications` showed new homework, parent invitation and representation confirmation labels. The assignment link worked.
- **Acceptance.** Use the same localized label per kind in the summary and inbox. Give each row meaning even with an empty title. Preserve the selected child's context on switch.

<a name="ui-40"></a>

### UI-40 · P3 · Refreshing an invitation shows a guest screen to a signed-in parent

- **Location.** `/parent/activate`. [routes.ts L33](apps/frontend/src/modules/education/routes.ts#L33), [index.ts L714](apps/frontend/src/app/router/index.ts#L714), [InvitationActivationView.vue L30](apps/frontend/src/modules/education/InvitationActivationView.vue#L30).
- **Steps.** Sign in as a parent, open Parent invitation from Home, reload the same tab and choose Sign in to Core.
- **Original behavior.** An invitation code field initially appeared. After reload it was replaced with sign-in and registration actions. The first action returned to the code field without a password. Direct Home entry also restored the session.
- **Acceptance.** Show the same form for a valid session on direct entry, reload and navigation from the workspace. Keep sign-in and registration available to guests.

<a name="ui-41"></a>

### UI-41 · P1 · Back or switching attempts discards assessment review edits

- **Location.** Teacher → Tests and surveys → Attempts and review → `/assessments/:id/results/:attemptId`. [AssessmentResultsWorkspaceView.vue L198](apps/frontend/src/modules/education/assessment/AssessmentResultsWorkspaceView.vue#L198), [UnifiedAttemptResultPanel.vue L56](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L56).
- **Steps.** Open a reviewed 1/1 attempt. Enter 0.5, replace the question comment and fill in the overall comment. Choose Back, then reopen the same review from the list.
- **Original behavior.** The UI navigated directly to `/assessments` without warning or saving. Returning showed 1, the previous comment and an empty overall comment. Browser Back and switching between two attempts by the same student also lost edits. Switching Manual review → All attempts on the same screen retained them.
- **Acceptance.** Offer to stay, save a draft or explicitly discard. Staying preserves all three fields. Never carry input between students or attempts. Avoid an extra warning after a successful save.

<a name="ui-42"></a>

### UI-42 · P2 · Students can attempt organization channel creation and the rejection is hidden

- **Location.** Messages → `/student/messages` → New chat. [ChatNewChatDialog.vue L67](apps/frontend/src/modules/chat/ChatNewChatDialog.vue#L67), [ChatNewChatDialog.vue L172](apps/frontend/src/modules/chat/ChatNewChatDialog.vue#L172), [UniversalMessenger.vue L576](apps/frontend/src/modules/chat/UniversalMessenger.vue#L576), [ChatRoomService.php L301](apps/backend/src/Chat/Application/ChatRoomService.php#L301).
- **Steps.** As a student without permission to create organization channels, choose Organization channel, name it and submit at 320 × 640 px and 140% text. Repeat on desktop.
- **Original behavior.** The action was enabled. The server denied `POST /api/chat/rooms` with 403 `access_denied` and created no channel. The dialog stayed open without an explanation. The failure message occupied 0 × 0 px in a hidden conversation on mobile and 730 × 43 px behind the blurred modal overlay at 1320 × 805 px. Direct chat with the teacher still worked.
- **Acceptance.** Offer permitted types. Display an accessible error inside the dialog on rejection, including permission changes while open. Preserve input and enforce server authorization.

<a name="ui-43"></a>

### UI-43 · P3 · Direct conversations have inconsistent names in search and the chat list

- **Location.** `/student/messages` → New chat → Direct chat (1:1). [ChatNewChatDialog.vue L217](apps/frontend/src/modules/chat/ChatNewChatDialog.vue#L217), [chatLabels.ts L5](apps/frontend/src/modules/chat/chatLabels.ts#L5), [ChatMessageSearchResults.vue L44](apps/frontend/src/modules/chat/ChatMessageSearchResults.vue#L44).
- **Steps.** Enter “Урок. Вопрос”, choose a teacher and send a message. Create another chat with the same person titled “Лабораторная работа” and send “Вопрос о лабораторной”. Compare open and listed titles, title searches and message search.
- **Original behavior.** Both messages shared one conversation. The list and open view showed only the other person's name. Searching the first title worked and searching the second failed. The second message appeared under “Урок. Вопрос”. The form did not explain how the title was used or ignored for an existing chat.
- **Acceptance.** Make it clear that direct chat opens the conversation with this person. Omit unused input. Identify the same chat consistently in the heading, list and search. Check parent conversations about a particular child separately since they use the title.

<a name="ui-44"></a>

### UI-44 · P1 · Saving a draft on a published result exposes the changed score and comment

- **Location.** Two sessions, teacher in Attempts and review and student on the same result. [UnifiedAttemptResultPanel.vue L319](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L319), [UnifiedAttemptResultPanel.vue L114](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L114), [ActivityGradingService.php L395](apps/backend/src/Activity/Application/ActivityGradingService.php#L395).
- **Steps.** Open a published 0/1 result. Change it to 0.5 with a private overall review note. Choose only Save draft. Inspect the student's open result. Repeat with 1 and a new comment, then reopen.
- **Original behavior.** Both changes were immediately visible to the student. The second `POST /api/activity/attempts/:id/review` with `publish: false` returned 200, `resultsPublished: true` and 100%. The student's result retained the private note even after reload. The original publication date survived replacement of the grade and text.
- **Control case.** After explicit unpublishing, saving 0.25 as a draft returned `resultsPublished: false`. Reload showed only the pending publication state to the student.
- **Acceptance.** Keep drafts private to the reviewer. Until explicit publication, show the previous release or the agreed hidden state to the student. If versions are unavailable, remove the ambiguous draft action for published grades. Verify immediate and reloaded views, parent summaries and notifications.

<a name="ui-45"></a>

### UI-45 · P1 · Publish results publishes the previous text and erases current input

- **Location.** The same review screen with an unpublished result. [UnifiedAttemptResultPanel.vue L124](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L124), [activityApi.ts L500](apps/frontend/src/modules/activity/activityApi.ts#L500), [UnifiedAttemptResultPanel.vue L56](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L56).
- **Steps.** Save a hidden 0.25/1 draft with an overall comment. Change the score to 0 and edit both comments. Choose Publish results beside Save and publish.
- **Original behavior.** There was no confirmation or warning. `POST …/publish` sent only the publication flag and returned 200. The student saw the old 25% and old text. The teacher's three fields returned to their saved values and lost the edits.
- **Acceptance.** Identify which version will be published when fields change. Prevent accidental publication of a previous draft and loss of input. Test cancellation, version conflicts and publication without edits.

<a name="ui-46"></a>

### UI-46 · P2 · Students cannot see a published question comment

- **Location.** Open `/student/assessments/:id` and follow the Activity reviewed notification to `/activities/attempts/:attemptId`. [ActivityRunnerView.vue L1003](apps/frontend/src/modules/activity/ActivityRunnerView.vue#L1003), [AssessmentRunnerPlugin.vue L311](apps/frontend/src/modules/activity/plugins/AssessmentRunnerPlugin.vue#L311), [UnifiedAttemptResultPanel.vue L245](apps/frontend/src/modules/activity/components/UnifiedAttemptResultPanel.vue#L245).
- **Steps.** For a test allowing answer review, enter distinct question and overall comments. Save and publish. Compare teacher and student views, follow the notification and reload.
- **Original behavior.** With `resultsPublished: true` and `canRevealAnswers: true`, the response included both comments. The student saw the general suggestion to practice comparisons, while the request for an example using 3 and 4 was missing. A wrong answer and another comment reproduced it. The question showed only verdict and points.
- **Acceptance.** When allowed, show each question's comment alongside the question, independently of overall feedback and the author's explanation. Preserve visibility restrictions for hidden results and protected fields.

<a name="ui-47"></a>

### UI-47 · P2 · An unpublished grade stays visible in the student's open attempt

- **Location.** Two browser sessions, student at `/activities/attempts/:attemptId`. [ActivityGradingService.php L748](apps/backend/src/Activity/Application/ActivityGradingService.php#L748), [ActivityRunnerView.vue L401](apps/frontend/src/modules/activity/ActivityRunnerView.vue#L401).
- **Steps.** Keep the published student result visible. As teacher choose Unpublish. Compare both views, reload the student tab and publish a corrected result.
- **Original behavior.** `POST …/publish` returned 200 and `resultsPublished: false`. The teacher saw Unpublished while the online student still saw 25%, feedback and review after 39 seconds without another GET. Reload returned `resultsPublished: false` and `canRevealAnswers: false` and hid the text. Republishing refreshed that screen immediately. A participant event was sent only on publication.
- **Acceptance.** On both visibility changes, use Realtime to recheck the currently accessible result. Cover reconnection and republication. Keep grade content out of the unpublish event.

<a name="ui-48"></a>

### UI-48 · P2 · Launching an assigned test from the catalog loses the assignment

- **Location.** Student → `/activities` → published test card. [ActivityCatalogView.vue L296](apps/frontend/src/modules/activity/ActivityCatalogView.vue#L296), [portalHome.ts L34](apps/frontend/src/modules/education/portal/portalHome.ts#L34), [ActivityAttemptService.php L150](apps/backend/src/Activity/Application/ActivityAttemptService.php#L150).
- **Steps.** Assign a test requiring an assignment. Before the first attempt, choose Launch from the shared catalog. Return to student Home and select the same test with an active deadline.
- **Original behavior.** The catalog opened `/activities/:id/run` without `assignmentId`. Attempt creation returned 403 `assignment_required`. Both Access denied and generic retry text appeared without a retry button. Entry with the assignment ID from Home returned 201, started the timer and accepted the answer. This is separate from the limit in UI-34.
- **Acceptance.** Route controlled tests to an accessible assignment or a choice with deadlines. Explain access requirements when none is available. Preserve direct practice launches and server restrictions.

<a name="ui-49"></a>

### UI-49 · P3 · A red 0:00 timer remains after early submission

- **Location.** `/student/assessments/:id` and `/activities/attempts/:attemptId`. [ActivityRunnerView.vue L916](apps/frontend/src/modules/activity/ActivityRunnerView.vue#L916).
- **Steps.** Start a 30-minute test. Answer and finish within the first minute. Check the graded result and reopen it via notification.
- **Original behavior.** The timer went from 29:50 before normal submission to an urgent red zero beside Graded. It persisted on reopening and while awaiting publication. Both 0% and 100% results reproduced it before the deadline.
- **Acceptance.** Show countdown and urgency only while working. Distinguish timeout from ordinary completion.

<a name="ui-50"></a>

### UI-50 · P2 · One message falls on different days in the workspace and shared chat

- **Location.** Account settings → Time zone, `/workspace`, `/parent/messages`, `/notifications-center` and `/chat/:id`. [WorkspaceDashboardView.vue L542](apps/frontend/src/modules/workspace/WorkspaceDashboardView.vue#L542), [UniversalChatPage.vue L62](apps/frontend/src/modules/chat/UniversalChatPage.vue#L62), [UniversalMessenger.vue L56](apps/frontend/src/modules/chat/UniversalMessenger.vue#L56), [NotificationsCenterView.vue L52](apps/frontend/src/modules/notifications/NotificationsCenterView.vue#L52).
- **Steps.** Receive a teacher message at 19:08 UTC. For a parent in `America/Phoenix`, open the conversation through the workspace and via Open resource in the shared inbox. Save `Asia/Yekaterinburg`, repeat and reload chat.
- **Original behavior.** The summary and parent view first showed 12:08, while shared chat and inbox showed 19:08. After changing zone, the summary and parent conversation moved to 29 December at 00:08. Both shared views stayed at 19:08 on 28 December without a UTC indication. The underlying instant was unchanged.
- **Acceptance.** Pass account time zones to shared pages. Align day headings and times across lists, bubbles, notifications and summaries. Cover both sides of midnight, direct entry, settings changes and a new sign-in.

<a name="ui-51"></a>

### UI-51 · P2 · Incomplete quiet hours invite retries of an invalid request

- **Location.** Notification settings in `/parent/notifications` and `/notifications-center`. [NotificationPreferencesPanel.vue L69](apps/frontend/src/modules/notifications/NotificationPreferencesPanel.vue#L69), [useNotificationPreferences.ts L103](apps/frontend/src/modules/notifications/useNotificationPreferences.ts#L103), [NotificationPreferencesService.php L53](apps/backend/src/Notifications/Application/NotificationPreferencesService.php#L53).
- **Steps.** Starting with empty fields, enter only the start at 22:30 and save. Add 07:00 as the end, save and reload. Test an end alone at 07:30 in another account.
- **Original behavior.** Save was enabled with one boundary and both fields had `aria-invalid=false`. The server returned 422 `invalid_notification_preference`. A generic retry message appeared without guidance at the blank field. The 22:30–07:00 interval returned 200 and survived reload.
- **Acceptance.** Require two distinct times or two blank fields. Explain which field to fill or clear. Allow overnight intervals and handle server validation errors.

<a name="ui-52"></a>

### UI-52 · P2 · Leaving notification settings discards unsaved times

- **Location.** Parent → `/parent/notifications` → Notification settings. [NotificationPreferencesPanel.vue L51](apps/frontend/src/modules/notifications/NotificationPreferencesPanel.vue#L51), [useNotificationPreferences.ts L99](apps/frontend/src/modules/notifications/useNotificationPreferences.ts#L99).
- **Steps.** Save 22:30–07:00. Change the start to 17:45 and collapse and expand the panel. Set 19:30, visit Assignments and return to notifications for the same child.
- **Original behavior.** Collapsing preserved 17:45. Navigation gave no warning and sent no write. The start reverted to 22:30 on return.
- **Acceptance.** Allow saving, staying with the entered values or explicitly discarding before leaving. Keep drafts isolated by account and organization.

<a name="ui-53"></a>

### UI-53 · P2 · A teacher's test submission notification does not identify the student

- **Location.** Teacher → `/notifications-center` → Tests → Open resource. [ActivityGradingService.php L201](apps/backend/src/Activity/Application/ActivityGradingService.php#L201), [notificationTarget.ts L5](apps/frontend/src/modules/notifications/notificationTarget.ts#L5), [AssessmentResultsWorkspaceView.vue L235](apps/frontend/src/modules/education/assessment/AssessmentResultsWorkspaceView.vue#L235).
- **Steps.** Receive at least two submissions for one test. Open both from notifications and compare attempt IDs with Tests and surveys → Attempts and review.
- **Original behavior.** Rows showed test title, time and automatic result. Each link opened `/activities/attempts/:attemptId` with question, answer and result. There was no student name, review link or grading form. The same teacher could access names, history and actions at `/assessments/:id/results/:attemptId`.
- **Acceptance.** Open the exact authorized review or provide a direct link. Show names only after permission checks. Retain the result view for students and reject revoked access.

<a name="ui-54"></a>

### UI-54 · P3 · Archived notifications are indistinguishable from read notifications

- **Location.** `/parent/notifications` → More table actions → Include archived. [NotificationItemContent.vue L21](apps/frontend/src/modules/notifications/NotificationItemContent.vue#L21), [NotificationsCenterView.vue L258](apps/frontend/src/modules/notifications/NotificationsCenterView.vue#L258).
- **Steps.** Archive read rows. Include archived records and mark an ordinary row as read. Compare adjacent read and archived entries. Select each separately and open Actions · 1.
- **Original behavior.** In a mixed list of seven items only unread rows had a marker. Ordinary read and archived rows had identical markup and only Open resource. The selection menu distinguished Mark unread from Restore from archive. Restoring returned 200 and returned the entry to the main list.
- **Acceptance.** Indicate archived status visually and to screen readers before selection. Cover lists, grouping, restore and re-archiving.

<a name="ui-55"></a>

### UI-55 · P1 · Identity confirmation survives a change of person and evidence

- **Location.** `/admin/privacy` → New request. [PrivacyOperatorRequests.vue L94](apps/frontend/src/modules/admin/privacy/PrivacyOperatorRequests.vue#L94), [PrivacyOperatorRequests.vue L327](apps/frontend/src/modules/admin/privacy/PrivacyOperatorRequests.vue#L327), [PrivacyPersonPicker.vue L21](apps/frontend/src/modules/admin/privacy/PrivacyPersonPicker.vue#L21).
- **Steps.** Select person A and document verification. Enter `document://audit-person-a` and confirm verification of identity and evidence. Select B, replace the reference, add representative evidence and switch from Personal data access to Data export.
- **Original behavior.** Confirmation and Register remained active throughout. The previous person's evidence initially remained selected. For two people with the same name but different IDs the collapsed selector and its accessible name were identical. Only the open list distinguished IDs. The original check stopped before registering changed data.
- **Acceptance.** Reset confirmation for changes of person, request type, verification method or evidence. Never transfer evidence between people. Expose the selected ID before submission without reopening the list. Retain server checks.

<a name="ui-56"></a>

### UI-56 · P2 · The mobile registry can replace every name with a dash

- **Location.** `/admin/persons` at 320 CSS px, standard text size. [catalog.ts L563](apps/frontend/src/modules/admin/workbench/catalog.ts#L563), [ResourceTable.vue L273](apps/frontend/src/modules/admin/workbench/ResourceTable.vue#L273), [AppDataTable.vue L210](apps/frontend/src/shared/ui/data/AppDataTable.vue#L210).
- **Steps.** Open a list with given and family names but no optional display names. Expand one row. Compare desktop and selection mode. Supply a display name for just one person and return.
- **Original behavior.** All 21 mobile rows showed a dash and identical menu under the total. Names appeared only on expansion. Desktop showed names but each of the 21 actions had the accessible name “Actions for —”. Selection already used the actual full name. After editing only the one updated entry and menu had distinct labels.
- **Acceptance.** Use the same label for collapsed rows, menus and selection. Prefer display name, then available name components, then an unambiguous ID. Cover identical names, keyboard and screen reader access.

<a name="ui-57"></a>

### UI-57 · P1 · A stale permission matrix can restore a revoked permission

- **Location.** Administrator → `/admin/rbac` → Permission matrix. Use two independent sessions and a new custom role without members. [RbacMatrixView.vue L139](apps/frontend/src/modules/admin/rbac/RbacMatrixView.vue#L139), [rbac.ts L95](apps/frontend/src/shared/api/core/rbac.ts#L95), [ManageCustomRoles.php L107](apps/backend/src/Core/Rbac/Application/ManageCustomRoles.php#L107).
- **Steps.** Open a role with only `notifications.use` in both sessions. Remove it in the first and await success. In the second, without reloading, enable only `activity.use`. Reopen the matrix in both.
- **Original behavior.** Both saves returned 200 and success feedback. Reload showed both permissions enabled. The second request sent the stale set plus one check. `PUT /api/core/roles/:id/permissions` included only `permissions`, with no version conflict.
- **Control case.** Starting with two empty views and enabling different permissions in succession also lost an edit. Only the last survived reload. All four changes were made through the interface on an unassigned role. The checkboxes were cleared afterwards.
- **Acceptance.** Prevent overwriting unseen changes. Surface a version conflict with current data or apply an atomic change to one permission. Cover concurrent grants and removals, independent edits and retry after a lost response. Log the actual outcome.

<a name="ui-58"></a>

### UI-58 · P2 · Roles with the same name look identical in the permission matrix

- **Location.** `/admin/rbac` → Permission matrix. [RbacMatrixView.vue L53](apps/frontend/src/modules/admin/rbac/RbacMatrixView.vue#L53), [RbacMatrixView.vue L258](apps/frontend/src/modules/admin/rbac/RbacMatrixView.vue#L258), [RbacMatrixView.vue L308](apps/frontend/src/modules/admin/rbac/RbacMatrixView.vue#L308).
- **Steps.** Use two custom roles with distinct codes and identical names. Compare desktop headings and accessible checkbox names. At 320 px open More table actions → Select role and switch between them.
- **Original behavior.** Desktop showed two “Limited browser reader · Custom” headings without a code or hint. Checkboxes for the same permission had identical accessible names. Both mobile options and the selected role label matched despite different IDs. Each toggle wrote immediately.
- **Acceptance.** Show the role code in options, after selection and in column headers. Make checkbox names and save feedback unambiguous. Test keyboard use, mobile and identical display names.

### Separate network observation

Sign in as a parent before linking a first child, open Parent invitation and leave the tab idle. The original trace included ten 403 responses to `POST /api/realtime/ticket`, including requests at 0, 18, 34 and 51 seconds. After accepting a valid invitation the request returned 200 and the series stopped. Denial before access is correct. The original 58 cases exclude this observation because the form showed no visible failure.

Check the [shell connection condition](apps/frontend/src/modules/workspace/WorkspaceShellOverlays.vue#L145) and [reconnect rejection handler](apps/frontend/src/shared/realtime/realtimeClient.ts#L721). For sustained permission denial, wait until the available context changes. Restore connectivity without reloading after the relationship is confirmed.
