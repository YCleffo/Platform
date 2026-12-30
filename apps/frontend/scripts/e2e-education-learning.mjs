import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { clickTableRowLink, navigateClientSide, selectDropdown } from './e2e-support.mjs';

const finishTraining = /^(Завершить|Submit)$/i;
const typingResultTitle = /^(Результаты тренировки|Training Results)$/i;
const evidenceAttachment = /^(Скачать|Download) homework-example\.txt$/i;
const materialPreview = /^(Предпросмотр|Preview) homework-material\.txt$/i;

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

async function verifyMaterialViewer(page, trigger, fileName, text) {
  await trigger.click().catch(async (error) => {
    const titles = await page.locator('main h1, main h2, .edu-homework-files, [role=alert]').allTextContents();
    throw new Error('File preview trigger was unavailable: ' + titles.join(' ').slice(0, 400), { cause: error });
  });
  const dialog = page.getByRole('dialog', { name: fileName });
  await dialog.getByText(text, { exact: true }).waitFor();
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
}

async function verifyHomework(teacher, student, parent, first) {
  const title = 'Практика: дроби и единицы';
  const instructions = 'Объясните решение и приложите пример.';
  const text = 'Сначала я привожу дроби к общему знаменателю.';
  const feedback = 'Ход решения проверен. Знаменатель выбран верно.';
  const bytes = Buffer.from('Disposable homework evidence\n');
  const fileName = 'homework-example.txt';
  const materialName = 'homework-material.txt';
  const materialText = 'Private teaching material';
  const groupId = first.groupId ?? first.lesson.groupId;
  const teacherPage = teacher.page;
  const studentPage = student.page;
  const startsAt = Date.now() - 10 * 60_000;
  const lesson = await teacher.api('/lessons', {
    method: 'POST', status: 201,
    body: {
      groupId, title: 'Практика по домашним заданиям',
      startsAt: new Date(startsAt).toISOString(), endsAt: new Date(startsAt + 30 * 60_000).toISOString(),
    },
  });
  await teacher.api(`/lessons/${lesson.id}/participants/${first.id}`, {
    method: 'PUT', body: { status: 'present' },
  });
  await teacher.api(`/lessons/${lesson.id}/complete`, { method: 'POST' });

  await navigateClientSide(teacherPage, `/homework/new?groupId=${groupId}&lessonId=${lesson.id}`);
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
  assert.equal(created.assignment.lessonId, lesson.id);
  assert.equal(created.assignment.status, 'DRAFT');
  await afterMutation(teacherPage, 'POST', /\/api\/education\/file-transfers\/[^/]+\/complete$/, () =>
    teacherPage.locator('.edu-homework-files input[type="file"]').setInputFiles({
      name: materialName, mimeType: 'text/plain', buffer: Buffer.from(materialText),
    }));
  const savedAssignment = (await teacher.api(`/homework/${assignment}`)).assignment;
  assert.ok(savedAssignment.files?.some((item) => item.name === materialName), 'Uploaded material is absent from the teacher assignment');
  const teacherMaterial = teacherPage.locator('.edu-homework-files li').filter({ hasText: materialName });
  await verifyMaterialViewer(teacherPage,
    teacherMaterial.getByRole('button', { name: materialPreview }), materialName, materialText);
  const publication = await afterMutation(teacherPage, 'POST', `/api/education/homework/${assignment}/publish`, () =>
    confirm(teacherPage, /^(Опубликовать|Publish)$/),
  );
  assert.equal((await teacher.api(`/homework/${assignment}`)).assignment.status, 'PUBLISHED');
  const notStarted = await student.api(`/student/homework/${assignment}`);
  assert.equal(notStarted.submission.state, 'NOT_STARTED');

  const personalInbox = (actor) => actor.api('?category=homework', { resource: 'notifications' });
  const personalNotice = async (actor, kind) => {
    const matching = (await personalInbox(actor)).items.filter(
      (notice) => notice.resourceId === assignment && notice.kind === kind,
    );
    assert.equal(matching.length, 1, `Expected one canonical ${kind} event.`);
    return matching[0];
  };
  const published = await personalNotice(student, 'homework_published');
  assert.equal(published.readAt, null);
  assert.equal(published.resourcePath, `/student/homework/${assignment}`);
  await teacher.api(`/${published.id}/read`, { resource: 'notifications', method: 'POST', status: 404 });
  await navigateClientSide(studentPage, '/student/notifications');
  const noticeRow = studentPage.getByTestId('notif-item').filter({ hasText: title });
  await noticeRow.waitFor();
  const disclosure = noticeRow.locator('.app-disclosure__trigger');
  if (await disclosure.count()) await disclosure.click();
  await noticeRow.getByTestId('notif-open-target').click();
  await studentPage.waitForURL((url) => url.pathname === published.resourcePath);
  assert.ok((await personalNotice(student, 'homework_published')).readAt);
  const studentMaterial = studentPage.locator('.edu-homework-files li').filter({ hasText: materialName });
  await verifyMaterialViewer(studentPage,
    studentMaterial.getByRole('button', { name: materialPreview }), materialName, materialText);
  await student.api('/student/notifications', { status: 404 });
  await studentPage.locator('textarea').fill(text);
  await afterMutation(
    studentPage,
    'PUT',
    `/api/education/student/homework/${assignment}/draft`,
    () => studentPage.getByRole('button', { name: /^(В черновик|Save draft)$/ }).click(),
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
  const draftActions = studentPage.getByRole('button', {
    name: /^(Действия для|Actions for) homework-example\.txt$/i,
  });
  await draftActions.click();
  const download = studentPage.getByRole('menuitem', { name: /^(Скачать|Download)$/i });
  await download.waitFor();
  assert.ok(await download.isEnabled(), 'The student can download their draft attachment.');
  await studentPage.getByRole('menuitem', { name: /^(Убрать из черновика|Remove from draft)$/i }).waitFor();
  await studentPage.keyboard.press('Escape');
  await download.waitFor({ state: 'hidden' });
  const submitted = await afterMutation(
    studentPage,
    'POST',
    `/api/education/student/homework/${assignment}/submit`,
    () => confirm(studentPage, /^(Сдать работу|Submit work)$/),
  );
  assert.equal(submitted.submission.state, 'SUBMITTED');
  const submittedText = studentPage.locator('#student-homework-text[readonly]:enabled');
  await submittedText.waitFor();
  assert.equal(await submittedText.inputValue(), text);
  const submittedNotice = await personalNotice(teacher, 'homework_submitted');
  await teacher.api(`/${submittedNotice.id}/read`, { resource: 'notifications', method: 'POST' });
  assert.ok((await personalNotice(teacher, 'homework_submitted')).readAt);
  const roster = await teacher.api(`/homework/${assignment}/submissions`);
  const recipient = roster.items.find((row) => row.studentId === first.id);
  const submission = recipient?.submissionId;
  assert.ok(submission, 'Published homework has no submission for the fixture student.');
  await teacher.reopen();
  await clickTableRowLink(teacherPage.locator(`a[href="/homework/submissions/${submission}"]`));
  await teacherPage.waitForURL((url) => url.pathname === `/homework/submissions/${submission}`);
  assert.ok(recipient.name);
  await teacherPage.getByText(recipient.name + ' · ' + first.id, { exact: true }).first().waitFor();
  const currentAnswer = teacherPage
    .getByRole('heading', { name: title, exact: true })
    .locator('xpath=ancestor::section[1]');
  await currentAnswer.getByText(text, { exact: true }).waitFor();
  await currentAnswer.getByRole('button', { name: evidenceAttachment }).waitFor();
  await teacherPage.locator('form textarea').fill(feedback);
  await selectDropdown(teacherPage, 'homework-review-result', 'mastered');
  await afterMutation(
    teacherPage,
    'POST',
    `/api/education/homework/submissions/${submission}/review`,
    () => confirm(teacherPage, /^(Принять|Accept)$/),
  );
  await studentPage.bringToFront();
  await studentPage.getByText(feedback, { exact: true }).waitFor();
  await student.reopen();
  await studentPage.getByText(feedback, { exact: true }).waitFor();
  const reviewed = await student.api(`/student/homework/${assignment}`);
  assert.equal(reviewed.submission.state, 'REVIEWED');
  assert.equal(reviewed.submission.currentVersion.text, text);
  assert.ok(reviewed.submission.currentVersion.files.some((file) => file.name === fileName));
  assert.ok(
    reviewed.submission.reviews.some(
      (review) => review.decision === 'accepted' && review.resultStatus === 'mastered' && review.comment === feedback,
    ),
  );
  const journal = await teacher.api(`/groups/${groupId}/journal`);
  const journalReview = journal.items.find(({ id }) => id === lesson.id)?.homeworkResults
    .find(({ submissionId }) => submissionId === submission);
  assert.equal(journalReview?.resultStatus, 'mastered');
  assert.equal(journalReview?.comment, feedback);
  await navigateClientSide(teacherPage, `/groups/${groupId}/journal`);
  const journalLesson = teacherPage.locator('section').filter({
    has: teacherPage.getByRole('heading', { name: lesson.title, exact: true }),
  });
  await journalLesson.getByText('Проверенные работы', { exact: true }).click();
  await journalLesson.locator(`a[href="/homework/submissions/${submission}"]`).waitFor();
  await journalLesson.getByText(feedback, { exact: true }).waitFor();

  const reviewedNotice = await personalNotice(student, 'homework_reviewed');
  await student.api(`/${reviewedNotice.id}/read`, { resource: 'notifications', method: 'POST' });
  assert.ok((await personalNotice(student, 'homework_reviewed')).readAt);
  const childPath = `/parent/children/${first.id}`;
  const parentWork = (await parent.api(`${childPath}/homework`)).items.find(({ id }) => id === assignment);
  assert.equal(parentWork?.review?.resultStatus, 'mastered');
  assert.equal(parentWork?.review?.comment, feedback);
  assert.ok(parentWork?.materials.some(({ name }) => name === materialName));
  const parentPage = parent.page;
  await parentPage.getByRole('button', { name: 'Открыть меню', exact: true }).click();
  const parentNavigation = parentPage.getByRole('dialog', { name: 'Меню', exact: true });
  const parentHomework = parentNavigation.locator('a[href^="/parent/homework?"]');
  const [parentResponse] = await Promise.all([
    parentPage.waitForResponse((response) =>
      new URL(response.url()).pathname === `/api/education${childPath}/homework`),
    parentHomework.click(),
  ]);
  assert.equal(parentResponse.status(), 200);
  await parentNavigation.waitFor({ state: 'hidden' });
  const parentMaterial = parentPage.getByRole('button', { name: materialPreview });
  await verifyMaterialViewer(parentPage, parentMaterial, materialName, materialText);
  console.log('Private homework material preview passed for teacher, student and guardian.');
  const familyInbox = { resource: 'notifications', studentId: first.id };
  const parentInbox = await parent.api('', familyInbox);
  const parentReview = parentInbox.items.find(
    (notice) => notice.resourceId === assignment && notice.kind === 'parent_homework_reviewed',
  );
  assert.ok(parentReview);
  assert.equal(parentReview.readAt, null);
  assert.equal((await personalInbox(parent)).items.some(({ id }) => id === parentReview.id), false);
  await parent.api('/' + parentReview.id + '/read', { ...familyInbox, method: 'POST' });
  assert.ok((await parent.api('', familyInbox)).items.find(({ id }) => id === parentReview.id)?.readAt);
  console.log('Teacher publication, canonical notification, student submission, journal review and guardian read state agree.');
  return { created, published: publication, notStarted, submitted, reviewed };
}

async function assignLearningActivity(teacher, groupId, code) {
  const page = teacher.page;
  await navigateClientSide(page, `/groups/${groupId}/activities`);
  const form = page
    .locator('form')
    .filter({ has: page.locator('#group-activity') })
    .first();
  try {
    await form.waitFor({ state: 'visible' });
    await selectDropdown(page, 'group-activity', code);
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
  const assignments = { name: 'Учебные назначения', exact: true };
  const toggle = page.getByRole('button', assignments);
  // A second assignment for the same group keeps the existing disclosure open.
  if ((await toggle.getAttribute('aria-expanded')) === 'false') await toggle.click();
  assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
  await page.getByRole('region', assignments)
    .getByText(assigned.activityName, { exact: true })
    .waitFor();
  return assigned.id;
}

async function openLearningAssignment(student, code, assignment, path) {
  const { page } = student;
  await navigateClientSide(page, '/student/activities');
  await page.locator(`.app-card-grid a[href="${path}"]`).click();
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
  const input = page.locator('.uact-arena__input');
  const typeAndSave = (text, expected) => afterMutation(
    page,
    'PUT',
    `/api/activity/attempts/${typingId}/draft`,
    () => input.pressSequentially(text),
    200,
    (request) => request.postDataJSON()?.answers?.typedText === expected,
  );
  // A bulk first draft cannot establish a measured personal best.
  const [{ segment: firstKey }] = new Intl.Segmenter().segment(target);
  const clockStart = await typeAndSave(firstKey, firstKey);
  assert.ok(clockStart.saved);
  assert.ok(clockStart.revision > startedTyping.revision);
  assert.equal(clockStart.typingClock.state, 'running');
  const checkpoint = await typeAndSave(target.slice(firstKey.length), target);
  assert.ok(checkpoint.saved);
  assert.ok(checkpoint.revision > clockStart.revision);
  const typingResult = await afterMutation(
    page,
    'POST',
    `/api/activity/attempts/${typingId}/submit`,
    () => page.getByRole('button', { name: finishTraining }).click(),
  );
  await page.getByRole('heading', { name: typingResultTitle }).waitFor();
  assert.equal(typingResult.evaluation.metrics.speedMeasured, true);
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
  const chooseFirstOption = async (index) => {
    const option = radio(index);
    await option.locator('xpath=ancestor::label[1]').click();
    assert.equal(await option.isChecked(), true);
  };
  const firstRound = startedLogic.exercise.rounds[0];
  const firstAnswer = await afterMutation(
    page,
    'PUT',
    statePath,
    () => chooseFirstOption(0),
    200,
    (request) => request.postDataJSON()?.answers?.[firstRound.id] === firstRound.options[0],
  );
  assert.ok(firstAnswer.saved);
  assert.ok(firstAnswer.revision > startedLogic.revision);
  await student.reopen();
  await radio(0).waitFor();
  assert.equal(await radio(0).isChecked(), true, 'Logic answer did not survive reload.');
  const count = startedLogic.exercise.rounds.length;
  assert.ok(count > 1);
  for (let round = 1; round < count; round++) await chooseFirstOption(round);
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
  const roundHistory = progress.logic.history.find((entry) => entry.attemptId === logicId);
  assert.ok(roundHistory);
  assert.equal(roundHistory.errors, count - logicResult.evaluation.metrics.correctAnswers);
  const achievements = await student.api('/student/achievements');
  await navigateClientSide(page, '/student/progress');
  const history = page.locator('.app-item-list__row');
  await history.filter({ hasText: typingResult.activityTitle }).last().waitFor();
  await history.filter({ hasText: logicResult.activityTitle }).last().waitFor();
  const typingOnly = page.getByRole('switch', { name: /^(Только результаты печати|Typing results only)$/ });
  const typingPage = await afterMutation(page, 'GET', '/api/education/student/typing', () =>
    typingOnly.press('Space'));
  assert.equal(typingPage.best?.attemptId, typingId);
  assert.ok(typingPage.items.some(row => row.attemptId === typingId && row.accuracy === 100));
  await page.getByText(/Рекорд печати за всё время|All-time typing best/).waitFor();
  assert.equal(await history.filter({ hasText: logicResult.activityTitle }).count(), 0);
  await typingOnly.press('Space');
  await history.filter({ hasText: logicResult.activityTitle }).last().waitFor();
  await navigateClientSide(page, '/student/achievements');
  for (const [code, original, label] of [
    ['first-training', 'First training', 'Первая тренировка'],
    ['first-logic', 'Logic explorer', 'Знакомство с логикой'],
  ]) {
    const confirmed = achievements.items.find((item) => item.code === code && item.unlockedAt);
    assert.ok(confirmed, `Server did not confirm achievement ${code}.`);
    assert.match(confirmed.unlockedAt, /^\d{4}-\d{2}-\d{2}T/);
    assert.equal(confirmed.name, original);
    assert.equal(confirmed.ruleVersion, 1);
    const unlocked = page.locator('.edu-achievement--unlocked');
    await unlocked.getByText(label, { exact: true }).waitFor();
    assert.equal(await unlocked.getByText(original, { exact: true }).count(), 0);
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

async function submitTypingHomework(teacher, student, groupId) {
  const { assignment } = await teacher.api('/homework', {
    method: 'POST', status: 201,
    body: {
      groupId, title: 'Печать в домашнем задании', type: 'typing',
      maxAttempts: 3, attemptPolicy: 'best', activityConfig: { timeLimitSeconds: 15, language: 'ru' },
    },
  });
  const path = `/homework/${assignment.id}`;
  await teacher.api(`${path}/publish`, { method: 'POST', body: { version: assignment.version } });
  const { attempt, exercise } = await student.api(`/student${path}/activity/start`, { method: 'POST', body: {} });
  await student.api(`/student/attempts/${attempt.id}/finish`, {
    method: 'PUT', body: { typed: exercise.text.slice(0, 35), elapsedSeconds: exercise.timeLimitSeconds },
  });
  const { submission } = await student.api(`/student${path}/activity/attach`, {
    method: 'POST', body: { attemptId: attempt.id },
  });
  assert.equal(submission.activityResult.attemptId, attempt.id);
  assert.equal(submission.activityResult.speedMeasured, false, 'A direct HTTP submission has no observed typing clock.');
  const result = await student.api(`/student${path}/submit`, {
    method: 'POST', body: { version: submission.version, idempotencyKey: randomUUID() },
  });
  assert.deepEqual(result.submission.currentVersion.activityResult, submission.activityResult);
  return result;
}

async function verifyHomeworkContract(evidence) {
  const { createVitest } = await import('vitest/node');
  const runner = await createVitest({
    root: fileURLToPath(new URL('../', import.meta.url)), watch: false, maxWorkers: 1, cache: false,
  }, { envDir: false });
  try {
    runner.provide('homeworkEvidence', evidence);
    const { testModules, unhandledErrors } = await runner.start(['src/modules/education/homework/liveContract.spec.ts']);
    assert.equal(unhandledErrors.length, 0);
    assert.equal(testModules.length, 1);
    assert.equal(testModules[0].state(), 'passed');
    const tests = [...testModules[0].children.allTests()];
    assert.ok(tests.length >= 2 && tests.every(test => test.result().state === 'passed'),
      'Every homework contract test must run against the current HTTP responses.');
  } finally {
    await runner.close();
  }
}

export async function verifyLearning({ teacher, student, parent, first }) {
  const homework = await verifyHomework(teacher, student, parent, first);
  await verifyActivities(teacher, student, first);
  const path = `/homework/${homework.created.assignment.id}`;
  await verifyHomeworkContract({
    ...homework,
    typing: await submitTypingHomework(teacher, student, first.groupId),
    teacherList: await teacher.api('/homework'),
    studentList: await student.api('/student/homework'),
    studentProgress: await student.api('/student/homework/progress'),
    teacherProgress: await teacher.api('/homework/progress'),
    history: await teacher.api(`${path}/history`),
    recipients: await teacher.api(`${path}/submissions`),
    teacherNotifications: await teacher.api('', { resource: 'notifications' }),
    studentNotifications: await student.api('', { resource: 'notifications' }),
    studentCard: await teacher.api(`/students/${first.id}`),
  });
}
