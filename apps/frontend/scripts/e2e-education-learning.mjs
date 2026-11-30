import assert from 'node:assert/strict';
import { navigateClientSide } from './e2e-support.mjs';

const finishTraining = /^(Завершить и проверить|Submit & Evaluate)$/i;
const typingResultTitle = /^(Результаты тренировки|Training Results)$/i;
const evidenceAttachment = /^homework-example\.txt ·/;

async function afterMutation(page, method, path, action, status = 200, requestMatches = () => true) {
  const [response] = await Promise.all([
    page.waitForResponse(
      (response) =>
        response.request().method() === method &&
        (typeof path === 'string'
          ? new URL(response.url()).pathname === path
          : path.test(new URL(response.url()).pathname)) &&
        requestMatches(response.request()),
    ),
    action(),
  ]);
  const payload = await response.json();
  assert.equal(
    response.status(),
    status,
    `${method} ${path} failed with ${payload.error?.code ?? 'an unexpected response'}`,
  );
  return payload.data;
}

async function confirm(page, name) {
  await page.getByRole('button', { name }).click();
  await page.getByRole('dialog').getByRole('button', { name }).click();
}

async function verifyHomework(teacher, student, first) {
  const title = 'Практика: дроби и единицы';
  const instructions = 'Объясните решение и приложите пример.';
  const text = 'Сначала я привожу дроби к общему знаменателю.';
  const feedback = 'Ход решения проверен. Знаменатель выбран верно.';
  const bytes = Buffer.from('Disposable homework evidence\n');
  const fileName = 'homework-example.txt';
  const groupId = first.groupId ?? first.lesson.groupId;
  const teacherPage = teacher.page;
  const studentPage = student.page;

  // A contextual homework-create link preselects the group in the real composer.
  await navigateClientSide(teacherPage, `/homework/new?groupId=${groupId}`);
  await teacherPage.locator('#homework-title').fill(title);
  await teacherPage.locator('form textarea[required]').fill(instructions);
  const created = await afterMutation(
    teacherPage,
    'POST',
    '/api/education/homework',
    () => teacherPage.locator('form button[type="submit"]').click(),
    201,
  );
  const assignment = created.assignment.id;
  await teacherPage.waitForURL((url) => url.pathname === `/homework/${assignment}`);
  assert.equal(created.assignment.groupId, groupId);
  assert.equal(created.assignment.status, 'DRAFT');
  await afterMutation(teacherPage, 'POST', `/api/education/homework/${assignment}/publish`, () =>
    confirm(teacherPage, /^(Опубликовать|Publish)$/),
  );
  assert.equal((await teacher.api(`/homework/${assignment}`)).assignment.status, 'PUBLISHED');

  await navigateClientSide(studentPage, '/student/homework');
  await studentPage.getByRole('link', { name: title, exact: true }).click();
  await studentPage.locator('textarea').fill(text);
  await afterMutation(
    studentPage,
    'PUT',
    `/api/education/student/homework/${assignment}/draft`,
    () => studentPage.getByRole('button', { name: /^(Сохранить черновик|Save draft)$/ }).click(),
  );
  await student.reopen();
  await studentPage.waitForFunction(
    (value) => document.querySelector('textarea')?.value === value,
    text,
  );
  assert.equal((await student.api(`/student/homework/${assignment}`)).submission.text, text);

  const file = await afterMutation(
    studentPage,
    'POST',
    /\/api\/education\/file-transfers\/[^/]+\/complete$/,
    () =>
      studentPage
        .locator('input[type="file"]')
        .setInputFiles({ name: fileName, mimeType: 'text/plain', buffer: bytes }),
  );
  assert.ok(file, 'The attachment was not confirmed.');
  await studentPage.getByRole('button', { name: evidenceAttachment }).waitFor();
  const submitted = await afterMutation(
    studentPage,
    'POST',
    `/api/education/student/homework/${assignment}/submit`,
    () => confirm(studentPage, /^(Отправить работу|Submit work)$/),
  );
  assert.equal(submitted.submission.state, 'SUBMITTED');
  const roster = await teacher.api(`/homework/${assignment}/submissions`);
  const submission = roster.items.find((row) => row.studentId === first.id)?.submissionId;
  assert.ok(submission, 'Published homework has no submission for the fixture student.');
  await teacher.reopen();
  await teacherPage.locator(`a[href="/homework/submissions/${submission}"]`).click();
  await teacherPage.getByRole('article').getByText(text, { exact: true }).waitFor();
  await teacherPage.getByRole('button', { name: evidenceAttachment }).first().waitFor();
  await teacherPage.locator('form textarea').fill(feedback);
  await afterMutation(
    teacherPage,
    'POST',
    `/api/education/homework/submissions/${submission}/review`,
    () => confirm(teacherPage, /^(Принять работу|Accept work)$/),
  );
  await student.reopen();
  await studentPage.getByText(feedback, { exact: true }).waitFor();
  const reviewed = await student.api(`/student/homework/${assignment}`);
  assert.equal(reviewed.submission.state, 'REVIEWED');
  assert.equal(reviewed.submission.currentVersion.text, text);
  assert.ok(reviewed.submission.currentVersion.files.some((file) => file.name === fileName));
  assert.ok(
    reviewed.submission.reviews.some(
      (review) => review.decision === 'accepted' && review.comment === feedback,
    ),
  );
  console.log(
    'Teacher homework publication, student draft, confirmed attachment, submission and teacher review verified through browser and API read-back.',
  );
}

async function assignLearningActivity(teacher, groupId, code) {
  const page = teacher.page;
  await navigateClientSide(page, `/groups/${groupId}/activities`);
  const form = page
    .locator('form')
    .filter({ has: page.locator('select') })
    .first();
  try {
    await form.locator('select').first().selectOption(code);
  } catch (error) {
    const visible = await page.locator('main [role="alert"]:visible').allTextContents();
    throw new Error(
      `Group activity form unavailable at ${new URL(page.url()).pathname}. ${visible.join(' ')}`,
      { cause: error },
    );
  }
  const assigned = await afterMutation(
    page,
    'POST',
    `/api/education/activities/${code}/assignments`,
    () => form.locator('button[type="submit"]').click(),
    201,
  );
  assert.equal(assigned.activityCode, code);
  assert.equal(assigned.groupId, groupId);
  assert.ok(assigned.groupName, 'The created assignment includes its group name.');
  assert.equal(assigned.studentPersonId, null);
  await page.getByText('Активность назначена.', { exact: true }).waitFor();
  const assignments = page.locator('details').filter({
    has: page.locator('summary').getByText('Учебные назначения', { exact: true }),
  });
  await assignments.locator('summary').click();
  await assignments.locator('.edu-list__item strong')
    .filter({ hasText: assigned.activityName })
    .first()
    .waitFor();
  return assigned.id;
}

async function openLearningAssignment(student, code, assignment, path) {
  const { page } = student;
  await navigateClientSide(page, '/student/activities');
  await page.locator(`.edu-activity-catalog a[href="${path}"]`).click();
  const started = await afterMutation(
    page,
    'POST',
    /^\/api\/activity\/items\/[^/]+\/attempts$/,
    () => page.locator(`a[href="${path}?assignment=${assignment}"]`).click(),
    201,
    (request) => request.postDataJSON()?.assignmentId === assignment,
  );
  assert.equal(started.assignmentId, assignment);
  assert.equal(started.pluginCode, code);
  await page.waitForURL((url) =>
    url.pathname === path
    && url.searchParams.get('assignment') === assignment
    && url.searchParams.get('attempt') === started.id);
  return started;
}

async function verifyActivities(teacher, student, first) {
  const groupId = first.groupId ?? first.lesson.groupId;
  const page = student.page;
  const typing = await assignLearningActivity(teacher, groupId, 'platform-typing');
  const logic = await assignLearningActivity(teacher, groupId, 'platform-logic');
  const startedTyping = await openLearningAssignment(
    student,
    'platform-typing',
    typing,
    '/student/typing/platform-typing',
  );
  const typingId = startedTyping.id;
  const target = startedTyping.exercise.promptText.slice(0, 20);
  assert.ok(target.length > 0);
  const checkpoint = await afterMutation(page, 'PUT', `/api/activity/attempts/${typingId}/draft`, () =>
    page.locator('.uact-arena__input').fill(target));
  assert.ok(checkpoint.saved);
  assert.ok(checkpoint.revision > startedTyping.revision);
  const typingResult = await afterMutation(
    page,
    'POST',
    `/api/activity/attempts/${typingId}/submit`,
    () => page.getByRole('button', { name: finishTraining }).click(),
  );
  await page.getByRole('heading', { name: typingResultTitle }).waitFor();
  assert.equal(typingResult.evaluation.metrics.correctChars, [...target].length);
  assert.equal(typingResult.evaluation.metrics.accuracy, 100);

  const startedLogic = await openLearningAssignment(
    student,
    'platform-logic',
    logic,
    '/student/logic/platform-logic',
  );
  const logicId = startedLogic.id;
  const statePath = `/api/activity/attempts/${logicId}/draft`;
  const logicRound = (index) => page.locator('.uact-logic__card').nth(index);
  const radio = (index) => logicRound(index).getByRole('radio').first();
  const firstAnswer = await afterMutation(page, 'PUT', statePath, () => radio(0).check());
  assert.ok(firstAnswer.saved);
  assert.ok(firstAnswer.revision > startedLogic.revision);
  await student.reopen();
  await radio(0).waitFor();
  assert.equal(await radio(0).isChecked(), true, 'Logic answer did not survive reload.');
  const count = startedLogic.exercise.rounds.length;
  assert.ok(count > 1);
  for (let round = 1; round < count; round++) await radio(round).check();
  const logicResult = await afterMutation(
    page,
    'POST',
    `/api/activity/attempts/${logicId}/submit`,
    () => page.getByRole('button', { name: finishTraining }).click(),
  );
  assert.equal(logicResult.evaluation.metrics.totalRounds, count);
  await page.locator('.uact-result h2').waitFor();
  const progress = await student.api('/student/activity-progress');
  assert.ok(progress.typing.history.some((entry) => entry.attemptId === typingId));
  assert.ok(progress.logic.history.some((entry) => entry.attemptId === logicId));
  const achievements = await student.api('/student/achievements');
  await navigateClientSide(page, '/student/progress');
  const history = page.locator('.edu-list__item');
  await history.filter({ hasText: typingResult.activityTitle }).last().waitFor();
  await history.filter({ hasText: logicResult.activityTitle }).last().waitFor();
  await navigateClientSide(page, '/student/achievements');
  for (const code of ['first-training', 'first-logic']) {
    const confirmed = achievements.items.find((item) => item.code === code && item.unlockedAt);
    assert.ok(confirmed, `Server did not confirm achievement ${code}.`);
    assert.match(confirmed.unlockedAt, /^\d{4}-\d{2}-\d{2}T/);
    await page.locator('.edu-achievement--unlocked').getByText(confirmed.name, { exact: true }).waitFor();
  }
  const { bestTyping } = await student.api('/student/home');
  assert.equal(bestTyping?.attemptId, typingId, 'Personal best must come from the completed canonical attempt.');
  assert.ok(Number.isSafeInteger(bestTyping.durationSeconds) && bestTyping.durationSeconds >= 0);
  await navigateClientSide(page, '/student/home');
  await page.getByRole('heading', { name: 'Личный рекорд' }).waitFor();
  console.log(
    'Teacher activity assignment, scoped Typing and Logic attempts, Logic resume, progress and backend achievements verified.',
  );
}

export async function verifyLearning({ teacher, student, first }) {
  await verifyHomework(teacher, student, first);
  await verifyActivities(teacher, student, first);
}
