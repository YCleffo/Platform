import assert from 'node:assert/strict';
import { localDateTime as wallTime, navigateClientSide, openTableControls, selectDropdown } from './e2e-support.mjs';

function waitForWrite(page, method, path) {
  return page.waitForResponse(
    (response) =>
      response.request().method() === method &&
      new URL(response.url()).pathname === `/api/education${path}`,
  );
}

async function saved(response) {
  assert.ok(response.ok(), `Education write returned HTTP ${response.status()}`);
  return (await response.json()).data;
}

async function checkJournalResult(page, title, studentName, studentId, comment, status) {
  const entry = page.locator('.app-page-section').filter({ has: page.getByRole('heading', { name: title, exact: true }) });
  const result = entry.locator(`[data-row-key="${studentId}"]`);
  const summary = result.getByRole('button', { name: new RegExp(studentName) });
  await summary.waitFor();
  assert.equal(await summary.getAttribute('aria-expanded'), 'false');
  if (status) await summary.getByText(status, { exact: true }).waitFor();
  await summary.press('Enter');
  const details = result.getByRole('region');
  await details.getByText(comment, { exact: true }).waitFor();
  assert.ok((await details.getByRole('link').getAttribute('href')).endsWith(`#result-student-${studentId}`));
  await details.getByRole('link').focus();
  await page.keyboard.press('Escape');
  await details.waitFor({ state: 'hidden' });
  assert.ok(await summary.evaluate((button) => button === document.activeElement));

  const viewport = page.viewportSize();
  try {
    await page.setViewportSize({ width: 1440, height: 900 });
    const open = result.getByRole('button', { name: new RegExp(`Результат · .*${studentName}`) });
    await open.click();
    const dialog = page.getByRole('dialog');
    await dialog.getByText(comment, { exact: true }).waitFor();
    if (status) await dialog.getByText(status, { exact: true }).waitFor();
    await page.keyboard.press('Escape');
    assert.ok(await open.evaluate((button) => button === document.activeElement));
  } finally {
    await page.setViewportSize(viewport);
  }
}


export async function verifyEnrollmentToJournal({ page, api }, { otherOrganizationId } = {}) {
  const familyName = 'Новикова';
  const givenName = 'Вера';
  const title = 'Практика работы с таблицами';
  const comment = 'Самостоятельно построила таблицу и проверила формулы.';
  const submit = async () => {
    const button = page.locator('main .app-form button[type=submit]');
    const invalid = await button.evaluate((control) =>
      Array.from(control.form.elements)
        .filter((field) => field.willValidate && !field.validity.valid)
        .map((field) => ({ id: field.id, message: field.validationMessage })),
    );
    assert.deepEqual(invalid, [], 'A valid Education form must allow native submission');
    await button.click();
  };

  await navigateClientSide(page, '/people?tab=groups');
  await openTableControls(page);
  await page.locator('main a[href="/groups/new"]').first().click();
  await page.locator('#education-create-title').fill('Группа · зачисление и журнал');
  const [groupResponse] = await Promise.all([waitForWrite(page, 'POST', '/groups'), submit()]);
  const group = await saved(groupResponse);
  const groupPath = `/groups/${group.id}`;
  const enroll = async () => {
    try {
      await page.locator(`a[href="/students/new?group=${group.id}"]`).click();
    } catch (error) {
      const message = await page.locator('main [role="alert"]').first().textContent({ timeout: 1500 }).catch(() => '');
      throw new Error(`Group enrollment link unavailable at ${new URL(page.url()).pathname}${message ? ` (${message.trim()})` : ''}.`, { cause: error });
    }
  };
  await page.waitForURL((url) => url.pathname === groupPath);
  await enroll();
  const newStudentForm = page.getByRole('tabpanel', { name: 'Новый ученик', exact: true });
  const familyField = { name: 'Фамилия', exact: true };
  await newStudentForm.getByRole('textbox', familyField).fill(familyName);
  await newStudentForm.getByRole('textbox', { name: 'Имя', exact: true }).fill(givenName);
  await page.locator('#student-birth-date').fill('12.04.2013');
  await page.locator('#student-birth-date').press('Tab');
  const [createdResponse] = await Promise.all([
    waitForWrite(page, 'POST', '/students/new'),
    submit(),
  ]);
  const student = await saved(createdResponse);
  assert.ok(student.id && student.personId);
  assert.notEqual(student.id, student.personId, 'Education Student and Core Person IDs must differ');

  const studentPath = `/students/${student.id}`;
  await page.waitForURL((url) => url.pathname === groupPath);
  const studentLink = () => page.locator(`a[href="${studentPath}"]`);
  await studentLink().getByText(new RegExp(givenName)).waitFor();
  let roster = (await api(`${groupPath}/students`)).items;
  assert.deepEqual(roster.map(({ id, personId }) => ({ id, personId })), [
    { id: student.id, personId: student.personId },
  ]);
  const card = await api(studentPath);
  assert.equal(card.personId, student.personId);
  assert.equal(card.account, null, 'Enrolling a person must not provision a Core account');
  assert.deepEqual(card.groups.map(({ id }) => id), [group.id]);

  await enroll();
  const existingMode = 'Выбрать существующего';
  await page.getByRole('tab', { name: 'Новый ученик', exact: true, selected: true }).press('End');
  await page.getByRole('tab', { name: existingMode, exact: true, selected: true }).waitFor();
  await page.getByRole('tabpanel', { name: existingMode, exact: true }).getByRole('button', {
    name: /^Выберите участника организации/,
  }).waitFor();
  assert.equal(await page.getByRole('textbox', familyField).count(), 0);
  await selectDropdown(page, 'education-create-person', student.personId);
  const [enrolledResponse] = await Promise.all([
    waitForWrite(page, 'POST', '/students'),
    submit(),
  ]);
  const enrolled = await saved(enrolledResponse);
  assert.equal(enrolled.id, student.id);
  assert.equal(enrolled.personId, student.personId);
  await page.waitForURL((url) => url.pathname === groupPath);
  roster = (await api(`${groupPath}/students`)).items;
  assert.deepEqual(roster.map(({ id }) => id), [student.id]);
  const people = (await api('/people/candidates')).items;
  assert.deepEqual(
    people.filter(({ name }) => name.includes(familyName) && name.includes(givenName)).map(({ id }) => id),
    [student.personId],
    'Re-enrollment must reuse the existing Core Person',
  );
  await api(`/persons/${student.personId}`, { resource: 'core', status: 403 });
  if (otherOrganizationId) {
    await api(studentPath, { organizationId: otherOrganizationId, status: 403 });
  }

  const header = await api('/today/header');
  const start = Date.parse(header.now) - 10 * 60_000;
  await navigateClientSide(page, `/lessons/new?group=${group.id}`);
  await page.locator('#education-create-title').fill(title);
  await page.locator('#education-starts-at').fill(wallTime(start, header.timezone));
  await page.locator('#education-starts-at').press('Tab');
  await page.locator('#education-ends-at').fill(wallTime(start + 30 * 60_000, header.timezone));
  await page.locator('#education-ends-at').press('Tab');
  await page.locator('#education-location').fill('Каб. 7');
  const [lessonResponse] = await Promise.all([
    waitForWrite(page, 'POST', '/lessons'),
    submit(),
  ]);
  const lesson = await saved(lessonResponse);
  assert.equal(lesson.groupId, group.id);
  assert.equal(lesson.studentCount, 1);
  const lessonPath = `/lessons/${lesson.id}`;
  await page.waitForURL((url) => url.pathname === lessonPath);
  await page.getByRole('link', { name: 'Список', exact: true }).click();
  const [attendanceResponse] = await Promise.all([
    waitForWrite(page, 'PUT', `${lessonPath}/participants/${student.id}`),
    selectDropdown(page, `education-attendance-${student.id}`, 'present'),
  ]);
  await saved(attendanceResponse);
  const participants = (await api(`${lessonPath}/participants`)).items;
  assert.equal(participants.find(({ id }) => id === student.id)?.status, 'present');

  await page.getByRole('navigation', { name: 'Открыть занятие', exact: true })
    .getByRole('link', { name: 'Занятие', exact: true }).click();
  await page.waitForURL((url) => url.pathname === lessonPath);
  await page.getByRole('button', { name: 'Завершить занятие', exact: true }).click();
  const [completeResponse] = await Promise.all([
    waitForWrite(page, 'POST', `${lessonPath}/complete`),
    page.getByRole('dialog').getByRole('button', { name: 'Завершить занятие', exact: true }).click(),
  ]);
  await saved(completeResponse);
  await page.getByText('Завершено', { exact: true }).waitFor();
  const completed = await api(lessonPath);
  assert.equal(completed.status, 'completed');
  assert.ok(completed.completedAt);

  await page.getByRole('link', { name: 'Результаты', exact: true }).click();
  const resultRow = page.locator('[data-result-student]').filter({ hasText: givenName });
  await selectDropdown(page, `education-result-${student.id}`, 'mastered');
  await resultRow.getByRole('textbox').fill(comment);
  const [resultResponse] = await Promise.all([
    waitForWrite(page, 'PUT', `${lessonPath}/results/${student.id}`),
    resultRow.getByRole('button', { name: 'Сохранить', exact: true }).click(),
  ]);
  const result = await saved(resultResponse);
  assert.equal(result.studentId, student.id);
  assert.equal(result.status, 'mastered');
  assert.equal(result.comment, comment);

  await page.locator(`a[href="${groupPath}"]`).click();
  await studentLink().click();
  await page.getByText(comment, { exact: true }).first().waitFor();
  await page.getByText('Аккаунт не активирован', { exact: true }).waitFor();
  const results = (await api(`${studentPath}/results`)).items;
  const studentResult = results.find(({ lessonId }) => lessonId === lesson.id);
  assert.equal(studentResult?.status, 'mastered');
  assert.equal(studentResult.comment, comment);
  await page.getByRole('link', { name: 'Журнал', exact: true }).click();
  await checkJournalResult(page, title, givenName, student.id, comment, 'Освоено');
  const journal = (await api(`${groupPath}/journal`)).items;
  const journalResult = journal
    .find(({ id }) => id === lesson.id)?.results.find(({ studentId }) => studentId === student.id);
  assert.equal(journalResult?.status, 'mastered');
  assert.equal(journalResult.comment, comment);
  console.log('Teacher enrollment, attendance, assessment, student card and journal verified.');
  return { group, student, lesson, comment };
}

export async function verifyGroupLifecycle(teacher, first, { personId, openTeacher, openPortals, verifyRoles }) {
  const { page, api, reopen } = teacher;
  const sourcePath = `/groups/${first.group.id}`;
  const firstLessonPath = `/lessons/${first.lesson.id}`;
  const studentName = 'Мира';
  async function write(method, path, action) {
    try {
      const [result] = await Promise.all([waitForWrite(page, method, path), action()]);
      return saved(result);
    } catch (cause) {
      throw new Error(`${method} ${path} was not observed at ${new URL(page.url()).pathname}.`, { cause });
    }
  }
  const submit = () => page.locator('main form button[type="submit"]').first().click();
  const rows = async (groupId) => (await api(`/groups/${groupId}/students`)).items;
  const attendance = async (lessonId, id) =>
    (await api(`/lessons/${lessonId}/participants`)).items.find((person) => person.id === id)?.status;
  async function groupSelect(id, group) {
    const requests = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return response.ok() && url.pathname === '/api/education/groups' && url.searchParams.get('q') === group.name;
    });
    await page.locator(`#${id}-search`).fill(group.name);
    await requests;
    await selectDropdown(page, id, group.id);
  }
  function linkPanel(targetPage = page) {
    return targetPage.locator('section').filter({
      has: targetPage.getByRole('heading', { name: 'Связанные группы', exact: true }),
    }).last();
  }
  async function groupAction(action) {
    await page.getByRole('button', { name: 'Действия с группой' }).click();
    await page.locator(`[data-menu-id="${action}"]`).click();
  }
  async function rosterAction(studentId, action) {
    await page.locator(`[data-row-key="${studentId}"]`)
      .getByRole('button', { name: /^Действия для / }).click();
    await page.locator(`[data-menu-id="${action}"]`).click();
  }
  await navigateClientSide(page, sourcePath);
  const renamed = 'Кружок · первая группа';
  await groupAction('rename');
  await page.locator('#education-group-name').fill(renamed);
  await write('PUT', sourcePath, () => page.locator('#education-group-name').press('Enter'));
  await page.getByRole('heading', { level: 1, name: renamed }).waitFor();
  assert.equal((await api(sourcePath)).name, renamed);

  await navigateClientSide(page, '/people?tab=groups');
  await openTableControls(page);
  await page.locator('main a[href="/groups/new"]').first().click();
  await page.locator('#education-create-title').fill('Кружок · вторая группа');
  const second = await write('POST', '/groups', submit);
  const targetPath = `/groups/${second.id}`;
  assert.ok(!(await api('/groups')).items.some(({ id }) => id === second.id));
  assert.equal((await api('/groups?q=' + encodeURIComponent(second.name))).items.length, 2);
  await navigateClientSide(page, sourcePath);
  await linkPanel().getByRole('button', { name: 'Связать группу', exact: true }).click();
  await groupSelect('education-link-target', second);
  await write('PUT', `${sourcePath}/links/${second.id}`, () =>
    linkPanel().getByRole('button', { name: 'Связать группу', exact: true }).click());
  await linkPanel().locator(`a[href="${targetPath}"]`).click();
  await linkPanel().locator(`a[href="${sourcePath}"]`).waitFor();
  await Promise.all([
    api(`${targetPath}/links/${first.group.id}`, { method: 'PUT' }),
    api(`${sourcePath}/links/${second.id}`, { method: 'PUT' }),
  ]);
  assert.deepEqual((await api(`${sourcePath}/links`)).items.map(({ id }) => id), [second.id]);

  const beforeMatrix = [];
  const observe = (request) => beforeMatrix.push(new URL(request.url()).pathname);
  const zone = (await api('/today/header')).timezone;
  const weekDate = wallTime(first.lesson.startsAt, zone).slice(0, 10);
  await verifyRoles({ sourcePath, targetPath, first, weekDate });
  await linkPanel().locator(`a[href="${sourcePath}"]`).click();
  const apiAttendance = `/api/education${sourcePath}/attendance`;
  page.on('request', observe);
  await page.locator(`a[href="${sourcePath}/attendance"]`).first().click();
  const weekInput = page.locator('#attendance-week');
  await weekInput.waitFor();
  const todayDate = wallTime((await api('/today/header')).now, zone).slice(0, 10);
  if (weekDate !== todayDate) {
    await weekInput.fill(weekDate);
    await weekInput.press('Tab');
  }
  const firstCell = `attendance-${first.lesson.id}-${first.student.id}`;
  await page.locator(`#${firstCell}`).waitFor();
  page.off('request', observe);
  const weekRequests = beforeMatrix.filter((path) => path === apiAttendance).length;
  assert.ok(weekRequests >= 1 && weekRequests <= (weekDate === todayDate ? 1 : 2));
  assert.ok(!beforeMatrix.some((path) => path === '/api/education/schedule' || path.endsWith('/participants')));
  await page.setViewportSize({ width: 390, height: 852 });
  await page.locator('#attendance-lesson').waitFor();
  if (!(await page.locator(`#${firstCell}`).isVisible()))
    await selectDropdown(page, 'attendance-lesson', first.lesson.id);
  assert.equal(await page.locator('.edu-attendance-matrix').count(), 0);
  assert.ok(await page.locator(`#${firstCell}`).isVisible());
  for (const next of ['absent', 'pending', 'present']) {
    try {
      await write('PUT', `${firstLessonPath}/participants/${first.student.id}`, () =>
        selectDropdown(page, firstCell, next));
    } catch (cause) {
      throw new Error(`Could not mark ${next} from the weekly mobile list; cell: ${await page.locator(`#${firstCell}`).textContent({ timeout: 1000 }).catch(() => '(unmounted)')}`, { cause });
    }
    assert.equal(await attendance(first.lesson.id, first.student.id), next);
    await reopen();
    await page.locator('#attendance-lesson').waitFor();
    if (!(await page.locator(`#${firstCell}`).isVisible()))
      await selectDropdown(page, 'attendance-lesson', first.lesson.id);
    await page.locator(`#${firstCell}`).getByText({
      absent: 'Отсутствует', pending: 'Не отмечено', present: 'Присутствует',
    }[next], { exact: true }).waitFor();
  }

  const attendanceTrigger = page.locator(`#${firstCell}`);
  const attendanceRow = attendanceTrigger.locator('xpath=ancestor::tr');
  try {
    await page.context().setOffline(true);
    await page.waitForFunction(() => !navigator.onLine);
    await selectDropdown(page, firstCell, 'absent');
    await attendanceRow.getByRole('alert').waitFor();
  } finally {
    await page.context().setOffline(false);
  }
  await page.waitForFunction(() => navigator.onLine);
  const reconcile = attendanceRow.getByRole('button', { name: 'Проверить список', exact: true });
  if (await reconcile.isVisible()) await reconcile.click();
  await attendanceTrigger.getByText('Присутствует', { exact: true }).waitFor();
  assert.equal(await attendance(first.lesson.id, first.student.id), 'present');

  // Lose only the browser response. The actual isolated API applies the write.
  const participantPath = `${firstLessonPath}/participants/${first.student.id}`;
  const exactWrite = `**/api/education${participantPath}`;
  let sent = 0;
  let interceptedWrite;
  const dropAppliedResponse = async (route) => {
    // Keep the upstream request observable if the validation fails before reconciliation.
    interceptedWrite = route.fetch({ timeout: 10000 }).then(
      (response) => response.status(),
      (error) => error,
    );
    const outcome = await interceptedWrite;
    if (outcome === 200) sent++;
    await route.abort('failed');
  };
  await page.route(exactWrite, dropAppliedResponse);
  try {
    await Promise.all([
      page.waitForResponse((response) =>
        interceptedWrite &&
        response.ok() &&
        response.request().method() === 'GET' &&
        new URL(response.url()).pathname === `/api/education${firstLessonPath}/participants`,
      ),
      selectDropdown(page, firstCell, 'absent'),
    ]);
    assert.equal(await interceptedWrite, 200, 'The isolated API must apply the interrupted write.');
    await attendanceTrigger.getByText('Отсутствует', { exact: true }).waitFor();
    assert.equal(sent, 1);
    assert.equal(await attendance(first.lesson.id, first.student.id), 'absent');
  } finally {
    await page.unroute(exactWrite, dropAppliedResponse);
    await interceptedWrite;
  }
  await write('PUT', participantPath, () => selectDropdown(page, firstCell, 'present'));

  const student = await api('/students', { method: 'POST', status: 201,
    body: { personId, groupId: first.group.id } });
  const cardPath = `/students/${student.id}`;
  await navigateClientSide(page, cardPath);
  await page.getByRole('link', { name: 'Добавить в группу', exact: true }).click();
  await groupSelect('education-create-group', second);
  const added = await write('POST', '/students', submit);
  assert.equal(added.id, student.id);
  assert.equal(added.personId, personId);
  await page.waitForURL((url) => url.pathname === cardPath);
  assert.deepEqual((await api(cardPath)).groups.map(({ id }) => id), [first.group.id, second.id]);
  const header = await api('/today/header');
  const now = Date.parse(header.now);
  const schedule = (groupId, title, minutes, length) => api('/lessons', {
    method: 'POST', status: 201, body: { groupId, title,
      startsAt: new Date(now + minutes * 60_000).toISOString(),
      endsAt: new Date(now + (minutes + length) * 60_000).toISOString(),
    },
  });
  const historical = await schedule(first.group.id, 'История первой группы', -90, 30);
  const historicalPath = `/lessons/${historical.id}`;
  const futureA = await schedule(first.group.id, 'Будущее занятие первой группы', 180, 30);
  const futureB = await schedule(second.id, 'Будущее занятие второй группы', 240, 30);
  await navigateClientSide(page, `${historicalPath}/participants`);
  await write('PUT', `${historicalPath}/participants/${student.id}`, () =>
    selectDropdown(page, `education-attendance-${student.id}`, 'present'));
  await api(`${historicalPath}/complete`, { method: 'POST', body: {} });
  await navigateClientSide(page, `${historicalPath}/results`);
  const comment = 'Исторический результат сохраняется после перевода';
  await selectDropdown(page, `education-result-${student.id}`, 'mastered');
  const resultRow = page.locator('[data-result-student]').filter({ hasText: studentName });
  await resultRow.getByRole('textbox').fill(comment);
  await write('PUT', `${historicalPath}/results/${student.id}`, () =>
    resultRow.getByRole('button', { name: 'Сохранить' }).click());
  const portals = await openPortals({ ...student, title: historical.title });

  await navigateClientSide(page, sourcePath);
  await groupAction('archive');
  const archive = () => page.getByRole('dialog').getByRole('button', { name: 'Архивировать группу', exact: true }).click();
  const [blocked] = await Promise.all([waitForWrite(page, 'POST', `${sourcePath}/archive`), archive()]);
  assert.equal(blocked.status(), 409);
  assert.equal((await blocked.json()).error.meta.educationCode, 'group_has_scheduled_lessons');
  await page.getByRole('link', { name: futureA.title, exact: true }).waitFor();
  assert.equal(await page.getByRole('dialog').count(), 0);

  await rosterAction(student.id, 'transfer');
  await groupSelect('education-transfer-target', second);
  await write('POST', `${sourcePath}/students/${student.id}/transfer`, () =>
    page.getByRole('dialog').getByRole('button', { name: 'Перевести', exact: true }).click());
  assert.ok(!(await rows(first.group.id)).some(({ id }) => id === student.id));
  assert.equal((await rows(second.id)).filter(({ id }) => id === student.id).length, 1);
  assert.equal(await attendance(futureA.id, student.id), undefined);
  assert.equal(await attendance(futureB.id, student.id), 'pending');
  assert.equal(await attendance(historical.id, student.id), 'present');

  await navigateClientSide(page, targetPath);
  await rosterAction(student.id, 'add');
  await groupSelect('education-create-group', { ...first.group, name: renamed });
  await write('POST', '/students', submit);
  await navigateClientSide(page, sourcePath);
  await rosterAction(student.id, 'remove');
  await write('DELETE', `${sourcePath}/students/${student.id}`, () =>
    page.getByRole('dialog').getByRole('button', { name: 'Исключить ученика', exact: true }).click());
  assert.ok(!(await rows(first.group.id)).some(({ id }) => id === student.id));
  assert.equal((await rows(second.id)).filter(({ id }) => id === student.id).length, 1);
  await api(`/lessons/${futureA.id}/cancel`, { method: 'POST', body: {} });
  await groupAction('archive');
  await write('POST', `${sourcePath}/archive`, archive);
  const fresh = await openTeacher(`${sourcePath}/journal`);
  await checkJournalResult(fresh.page, historical.title, studentName, student.id, comment, 'Освоено');
  const archived = await fresh.api(sourcePath);
  assert.ok(archived.archivedAt);
  assert.equal(archived.name, renamed);
  assert.deepEqual((await fresh.api(`${sourcePath}/links`)).items.map(({ id }) => id), [second.id]);
  await linkPanel(page).locator(`a[href="${targetPath}"]`).click();
  await linkPanel(page).getByText('Архив', { exact: true }).waitFor();
  await linkPanel(page).getByRole('button', { name: `Разорвать связь с группой «${renamed}»` }).click();
  await write('DELETE', `${targetPath}/links/${first.group.id}`, () =>
    page.getByRole('dialog').getByRole('button', { name: 'Разорвать связь', exact: true }).click());
  assert.deepEqual((await fresh.api(`${sourcePath}/links`)).items, []);
  assert.deepEqual((await fresh.api(`${targetPath}/links`)).items, []);
  await portals.verify({ historical, futureA, futureB, comment, student });

  await navigateClientSide(page, `${sourcePath}/attendance?date=${weekDate}`);
  for (const width of [320, 360, 390, 1440]) {
    await page.setViewportSize({ width, height: 852 });
    if (width < 768) {
      await page.locator('#attendance-lesson').waitFor();
      assert.equal(await page.locator('.edu-attendance-matrix').count(), 0);
    } else {
      const header = page.locator('.edu-attendance-matrix table thead th').first();
      await header.waitFor();
      assert.equal(await header.evaluate((el) => getComputedStyle(el).position), 'sticky');
    }
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1),
      `Attendance page overflows at ${width}px`);
    assert.equal(await page.getByRole('heading', { level: 1 }).count(), 1);
    assert.equal(await page.locator(`main a[aria-current="page"][href^="${sourcePath}/attendance"]`).count(), 1);
    assert.doesNotMatch(await page.locator('main').innerText(), /прокрутите таблицу|scroll the table/i);
  }
  console.log('Groups A/B, bidirectional links, page 2 search, both attendance editors, transfer, exclusion, archived history and both cabinets verified.');
}
