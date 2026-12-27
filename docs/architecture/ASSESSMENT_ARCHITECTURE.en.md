# Assessment Studio & Question Bank Architecture

[Русский](ASSESSMENT_ARCHITECTURE.md) · English

Assessment authoring, delivery and results are part of the universal Activity Engine. The Education
module consumes the same canonical contracts as every other activity plugin; there is no separate
Education assessment API.

## Canonical contracts

Frontend and API clients use `/api/activity`:

- `GET/POST /api/activity/items` and `GET/PUT /api/activity/items/{id}` for authoring, publishing and
  listing. List items include `questionsCount`, `attemptsCount` and `avgScore` for authoring views.
- `GET /api/activity/items/{id}/versions`, `POST /api/activity/items/{id}/duplicate` for immutable
  version history.
- `POST /api/activity/items/{id}/assignments` for assignment to a group, student or homework.
- Selecting a group or student queries `GET /api/activity/assignments?activityId=…&targetId=…`. The form shows the last visible assignment for that recipient and allows the teacher to assign the assessment again.
- The question bank's archived-only filter opens the archive. Archiving and restoring use `POST /api/activity/question-bank/{id}/archive`. Restore an archived question before adding it to an assessment.
- `POST /api/activity/items/{id}/attempts`, draft, submit and result endpoints for delivery.
- `/api/activity/question-bank` for the reusable question bank.
- `POST /api/activity/question-bank/import` accepts 1–200 questions under the [Activity contract](../../contracts/openapi/activity.yaml). Membership and `activity.create` are required. All questions are validated before insertion in one transaction under an organization and author lock. Matching compares every normalized field including the answer and metadata, ignoring JSON object key order and preserving array order. Matching archived entries stay archived. The response contains `importedCount`, `skippedCount` and the inserted `items`. Row validation errors include a one-based `error.meta.itemNumber`.
- `/api/activity/attempts/{id}/review` for manual grading overrides.

Use `platform-assessment` for assessments and `platform-quiz` for quizzes. The Activity Engine applies
the Education domain policy when `EDUCATION_ENABLED=1`, so organization membership, student ownership
and teacher permissions are enforced by the canonical Activity modules.

## Data model

Canonical persistence lives in the `activity` schema:

- `activity.items` - assessment descriptor, status and active version.
- `activity.versions` - immutable published snapshots with `content.questions`, time limit, passing
  score, attempt limit, grading and disclosure policies.
- `activity.question_bank` - reusable questions with category, tags, difficulty, answer key and
  explanation.
- `activity.attempts` - per-participant attempt state, revision, answers, telemetry, evaluation and
  manual review notes.
- `activity.assignments` - group, student and homework assignment targets.

Migrations `002_activity_consolidation.sql` and `004_activity_final_consolidation.sql` copy historical versions, attempts and questions into Activity while preserving their identifiers. The assessment API uses Activity. [Realtime authorization](../../apps/backend/src/Realtime/Infrastructure/DefaultRealtimeChannelAuthorizer.php) uses `ActivityAccess::canSubscribe` for both `assessment:` and `activity:` channels. For historical assessments with two source rows, [Education migration 034](../../apps/backend/migrations/education/034_activity_privacy_history.sql) verifies the participant, organization, assignment, start and submission times and assessment version. A shared attempt ID contributes one attempt record and, after publication, one result to the participant export.

## Authoring and versions

`AssessmentConstructor.vue` is a view orchestrator. Draft state, question mutations, persistence and
the unsaved-changes guard live in `composables/useAssessmentEditorModel.ts`,
`useAssessmentQuestions.ts`, `useAssessmentPersistence.ts` and `useUnsavedChangesGuard.ts`. The
constructor renders `components/AssessmentEditorHeader.vue`, `AssessmentMetadataForm.vue`,
`AssessmentQuestionList.vue`, `AssessmentQuestionCard.vue`, `AssessmentSettingsPanel.vue`,
`AssessmentVersionPanel.vue` and `AssessmentPreviewPane.vue`. Question editors are selected by one
typed registry (`single_choice` and `multi_choice` share the answer-options editor), so constructor,
preview, runner and results use the same question model instead of parallel implementations.

The editor saves drafts through `activityApi`. First publication uses the active draft version. Republishing creates a new version. Attempts reference their original `versionId`, and duplicating an item creates a draft. Published snapshots must remain immutable. [The authoring service](../../apps/backend/src/Activity/Application/ActivityAuthoringService.php) locks the item and checks its status inside the write transaction. Editors send `expectedUpdatedAt` from the last read. A concurrent change returns HTTP 409 (`activity_changed`). Read the current version before resubmitting the draft. Publication requires `publish: true`.

Question types are `single_choice`, `multi_choice`, `true_false`, `short_text`, `numeric`, `matching`,
`ordering` and `long_text`.

## Topic quizzes

Open Quizzes at `/activities` and choose Create a quiz. Enter a title, a question and the answer options, then choose the correct option. The collapsible settings cover publication, time and attempt limits. The shared bank supplies single-choice questions. Preview displays the board without creating an attempt.

A board has 1 to 100 questions with 2 to 8 options each. It supports up to 12 topics, including a general topic for unnamed questions. Each question is worth 1 to 1,000 points. The editor starts a topic at 100 points and adds 100 for each new question. Mark one question as final to unlock it last. The final starts at 1,000 points. Authors can change point values.

Players choose solo play or name 2 to 8 teams. All teams share one device and one attempt. `QuizActivityPlugin` uses `AssessmentActivityPlugin` to grade answers. The first draft fixes the team list in `answers.teams`. Each subsequent draft adds one entry to `answers.choices`. A skipped question uses `optionId: null` and earns zero. The server rejects edits to previous answers and early access to the final.

The server returns the played questions and team scores in `quiz`. Reloading restores the board from the attempt. A revision conflict triggers a fresh read. The finish action becomes available after the last question. The highest score wins and equal leaders share a draw. The attempt grade uses all played questions.

## Delivery and grading

The runner receives the exercise from the Activity Engine. Question content is masked for participants:
`answerKey` and `explanation` are removed until results are published according to
`revealAnswersPolicy`. The Assessment plugin grades deterministically:

1. Single choice: the selected option id must equal the answer key.
2. Multi choice: the selected set must equal the answer key set.
3. True/false: boolean equality.
4. Short text: trimmed, case-insensitive comparison against accepted answers.
5. Numeric: absolute difference within tolerance.
6. Matching and ordering: exact pair/sequence comparison.
7. Long text: manual review.

Attempt writes use optimistic concurrency (`revision`) and server deadlines. Server time is
authoritative; late drafts and submissions are rejected, and the saved state is evaluated
deterministically. On a revision conflict the client reads the server answers, keeps the answers the
participant changed and has not saved yet, and takes the others from the server. A rejected submission
is not repeated automatically: the participant checks the merged answers and submits again. A quiz
always takes the board from the server. Manual review stores an override and notes against the
canonical attempt.

## Results and homework

Results are read from `/api/activity/attempts/{id}` and the results workspace. The Education journal
adapter consumes the same canonical attempt evaluation, so teacher, student and parent views share one
result representation. When an assessment is started from homework, `HomeworkAttemptLinker` matches the
attempt to its assignment and records completion without duplicating assessment logic.
