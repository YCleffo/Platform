// Browser acceptance against disposable Core, PostgreSQL and object storage.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { request as playwrightRequest } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { evaluateCoreMutationGate } from './core-e2e-guard.mjs';
import { shellAction,
  launchBrowser,
  localDateTime,
  navigateClientSide,
  openTableControls,
  revealTableRow,
  selectDropdown,
  studentDocumentInput,
  waitForStableAppearance,
} from './e2e-support.mjs';
import { verifyLearning } from './e2e-education-learning.mjs';
import { captureAuthenticated, observeAuthenticated } from './frontend09-authenticated-evidence.mjs';

const env = process.env;
const role = process.argv[2];
if (role === '--check-guard') {
  assert.equal((await evaluateCoreMutationGate(env)).allowed, false);
  console.log('Education role suites refuse mutations without a proven disposable runtime.');
  process.exit(0);
}
assert.ok(
  ['student', 'parent', 'device', 'teacher', 'storage', 'classroom'].includes(role),
  'Choose student, parent, device, teacher, storage or classroom.',
);
const proof = await playwrightRequest.newContext({ ignoreHTTPSErrors: true });
try {
  const gate = await evaluateCoreMutationGate(env, async (url) => {
    const response = await proof.get(url, { timeout: 15000 });
    return { status: response.status(), json: () => response.json() };
  });
  assert.equal(gate.allowed, true, gate.reasons.join('; '));
} finally {
  await proof.dispose();
}

function runFixture(command, ...args) {
  assert.ok(env.CORE_TEST_CONTAINER);
  try {
    return JSON.parse(
      execFileSync(
        'docker',
        [
          'exec',
          env.CORE_TEST_CONTAINER,
          'php',
          'tests/e2e/education-fixture.php',
          command,
          createHash('sha256').update(env.E2E_ISOLATION_PROOF).digest('hex'),
          ...args,
        ],
        { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] },
      ),
    );
  } catch {
    throw new Error('Disposable Education role fixture failed. Private output suppressed.');
  }
}

const fixture = runFixture('seed-roles', role);
const organization = fixture.organizationId;
const browser = await launchBrowser();
const errors = [];
const origin = env.APP_URL.replace(/\/$/, '');

async function login(actor, redirect) {
  const context = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 393, height: 852 },
  });
  await context.addInitScript(() => localStorage.setItem('platform.locale', 'ru'));
  const page = await context.newPage();
  page.setDefaultTimeout(30000);
  const contextStatuses = [];
  page.on('response', (response) => {
    if (new URL(response.url()).pathname === '/api/education/context')
      contextStatuses.push(response.status());
  });
  page.on('pageerror', (error) => errors.push(error.message));
  if (redirect === '/parent/activate') {
    await page.goto(`${origin}${redirect}`);
    await page.locator('main a[href^="/education/login?"]').click();
  } else {
    await page.goto(`${origin}/education/login?redirect=${encodeURIComponent(redirect)}`);
  }
  let accessToken;
  let headers;
  let refreshedAccess = Promise.resolve();
  page.on('response', (response) => {
    if (new URL(response.url()).pathname !== '/api/auth/refresh' || !response.ok()) return;
    refreshedAccess = response.json().then(({ data }) => {
      if (typeof data?.accessToken === 'string') accessToken = data.accessToken;
    }).catch(() => {
      accessToken = undefined;
    });
  });
  async function authenticate(target) {
    const email = page.locator('#education-email');
    try {
      await email.fill(actor.email);
    } catch (cause) {
      throw new Error(`Education login did not render for ${target}. Browser path: ${new URL(page.url()).pathname}.`, { cause });
    }
    await page.locator('#education-password').fill(actor.password);
    const [response] = await Promise.all([
      page.waitForResponse((result) => new URL(result.url()).pathname === '/api/auth/login'),
      page.locator('form button[type="submit"]').click(),
    ]);
    assert.equal(response.status(), 200, 'Core login failed');
    accessToken = (await response.json()).data.accessToken;
    headers = Object.fromEntries(
      Object.entries(await response.request().allHeaders()).filter(([key]) =>
        key.startsWith('x-client-'),
      ),
    );
    try {
      await page.waitForURL((url) => url.pathname + url.search === target);
    } catch (error) {
      const loginFeedback = (await page.locator('.app-sign-in [role="alert"]').allTextContents())
        .map((message) => message.trim()).filter(Boolean).join(' ').slice(0, 200);
      throw new Error(
        `Expected ${target}, reached ${new URL(page.url()).pathname}; Education context HTTP statuses: ${contextStatuses.join(', ') || 'none'}; sign-in feedback: ${loginFeedback || 'none'}.`,
        { cause: error },
      );
    }
  }
  await authenticate(redirect);
  async function reopen() {
    const { pathname, search } = new URL(page.url());
    const target = pathname + search;
    const [refresh, response] = await Promise.all([
      page.waitForResponse((result) =>
        new URL(result.url()).pathname === '/api/auth/refresh' && result.request().method() === 'POST'),
      page.reload({ waitUntil: 'domcontentloaded' }),
    ]);
    assert.ok(response?.ok() || response?.status() === 304, `Reload of ${pathname} returned ${response?.status() ?? 'no response'}`);
    assert.ok(refresh.ok(), `Core session refresh on reload returned ${refresh.status()}`);
    await refreshedAccess;
    assert.ok(accessToken, 'Refresh did not supply the current Core access token');
    await page.waitForURL((url) => url.pathname + url.search === target);
  }
  async function api(path, {
    method = 'GET', body, status = 200, resource = 'education', organizationId = organization, studentId,
    scopeHeaders, conflictCode,
  } = {}) {
    await refreshedAccess;
    assert.ok(accessToken, 'No current Core access token observed');
    const result = await context.request.fetch(`${origin}/api/${resource}${path}`, {
      method,
      headers: {
        ...headers,
        authorization: `Bearer ${accessToken}`,
        ...(scopeHeaders ?? { 'X-Platform-Organization': organizationId }),
        ...(studentId ? { 'x-platform-student': studentId } : {}),
      },
      ...(body === undefined ? {} : { data: body }),
    });
    assert.ok(
      [status].flat().includes(result.status()),
      `${method} ${path} returned ${result.status()}`,
    );
    assert.equal(result.headers()['cache-control'], 'no-store');
    const response = await result.json();
    if (conflictCode) assert.equal(response.error?.meta?.[conflictCode], 'conflicting_organization_context');
    return response.data;
  }
  async function signIn(target) {
    await page.goto(`${origin}/education/login?redirect=${encodeURIComponent(target)}`);
    await page.waitForFunction(
      () => document.querySelector('#education-email') !== null || window.location.pathname !== '/education/login',
    );
    if (new URL(page.url()).pathname === '/education/login') {
      await authenticate(target);
    } else {
      await page.waitForURL((url) => url.pathname + url.search === target);
    }
  }
  return { page, api, reopen, signIn };
}

async function schedule(teacher, personId, title, hours = 2) {
  const group = await teacher.api('/groups', {
    method: 'POST',
    body: { name: `Группа · ${title}` },
    status: 201,
  });
  const student = await teacher.api('/students', {
    method: 'POST',
    body: { groupId: group.id, personId },
    status: 201,
  });
  const startsAt = new Date(Date.now() + hours * 3600000);
  const lesson = await teacher.api('/lessons', {
    method: 'POST',
    status: 201,
    body: {
      groupId: group.id,
      title,
      startsAt: startsAt.toISOString(),
      endsAt: new Date(startsAt.getTime() + 1800000).toISOString(),
    },
  });
  return { id: student.id, groupId: group.id, lesson, title };
}

async function inviteParent(page, student, parent) {
  await navigateClientSide(page, `/students/${student.id}`);
  const family = page.locator('.edu-family');
  await family.locator('#family-person-search').fill('Александра');
  const search = family.locator('form').filter({ has: page.locator('#family-person-search') });
  await search.getByRole('button', { name: 'Поиск', exact: true }).click();
  await selectDropdown(page, 'family-person', parent.personId);
  for (const [action, suffix] of [
    ['Добавить представителя', ''],
    ['Подтвердить полномочия', `/${parent.personId}/confirm`],
  ]) {
    const button = family.getByRole('button', { name: action });
    await button.waitFor();
    const [response] = await Promise.all([
      page.waitForResponse(
        (response) =>
          response.request().method() === 'POST' &&
          new URL(response.url()).pathname ===
            `/api/education/students/${student.id}/guardians${suffix}`,
      ),
      button.click(),
    ]);
    if (!response.ok()) {
      const failure = await response.json();
      throw new Error(`${action}: HTTP ${response.status()} (${failure.error?.code ?? 'unknown'})`);
    }
  }
  return issueParentCode(page, student.id, parent.personId, 'Выдать приглашение');
}

async function issueParentCode(page, studentId, parentId, label) {
  const family = page.locator('.edu-family');
  await openGuardianActions(page, parentId);
  const [response] = await Promise.all([
    page.waitForResponse(
      (result) =>
        result.request().method() === 'POST' &&
        new URL(result.url()).pathname ===
          `/api/education/students/${studentId}/guardians/${parentId}/invite`,
    ),
    page.getByRole('menuitem', { name: label, exact: true }).click(),
  ]);
  assert.ok(response.ok(), `Parent invitation issuance returned HTTP ${response.status()}`);
  const { data } = await response.json();
  const shown = await family.locator('.edu-family-invite code').innerText();
  assert.ok(shown.trim() === data.code, 'The parent invitation code was not shown to the issuer.');
  return data;
}

async function openGuardianActions(page, parentId) {
  const guardian = page.locator('.edu-family .app-item-list__row').filter({
    has: page.locator(`#family-relationship-${parentId}`),
  });
  await guardian.getByRole('button', { name: /^Действия для / }).click();
}

async function activateParent(page, code, success) {
  await page.locator('#parent-invite-code').fill(code);
  const [response] = await Promise.all([
    page.waitForResponse(
      (response) => new URL(response.url()).pathname === '/api/education/parent/activate',
    ),
    page.locator('form button[type="submit"]').click(),
  ]);
  assert.equal(response.status(), success ? 200 : 404);
  if (success) await page.waitForURL((url) => url.pathname === '/parent/home');
  else await page.locator('main form').getByRole('alert').waitFor();
}

async function verifyPortalCalendarDay(page, lesson, timezone, { href, note } = {}) {
  const day = localDateTime(lesson.startsAt, timezone).slice(0, 10);
  const views = page.getByRole('tablist', { name: 'Вид учебных данных', exact: true });
  await views.getByRole('tab', { name: 'Календарь', exact: true }).click();
  const month = page.locator('.app-calendar-month');
  const dayButton = month.locator(`button[data-day="${day}"]`);
  await month.waitFor();
  if (await dayButton.count() === 0) {
    const first = await month.locator('button[data-day]').first().getAttribute('data-day');
    const direction = day < first ? 'Предыдущий период' : 'Следующий период';
    await page.locator('.app-calendar__nav').getByRole('button', { name: direction, exact: true }).click();
  }
  await dayButton.click();
  const agenda = page.locator('.app-calendar-agenda');
  const entry = agenda.getByRole('listitem').filter({
    has: page.getByText(lesson.title, { exact: true }),
  });
  await entry.waitFor();
  const link = entry.getByRole('link', { name: lesson.title, exact: true });
  if (href) assert.equal(await link.getAttribute('href'), href);
  else assert.equal(await link.count(), 0, 'A parent calendar lesson must not open a restricted route.');
  if (note) await entry.getByText(note, { exact: false }).waitFor();
  await views.getByRole('tab', { name: 'Список', exact: true }).click();
  await agenda.waitFor({ state: 'hidden' });
}

async function activateStudent(teacher, first) {
  await navigateClientSide(teacher.page, `/students/${first.id}`);
  const issue = teacher.page.getByRole('button', { name: 'Пригласить ученика' });
  await issue.waitFor();
  const [response] = await Promise.all([
    teacher.page.waitForResponse(
      (response) =>
        new URL(response.url()).pathname === `/api/education/students/${first.id}/invite`,
    ),
    issue.click(),
  ]);
  assert.ok(response.ok(), 'Teacher could not issue a student invitation.');
  const {
    data: { code },
  } = await response.json();
  const displayedCode = teacher.page
    .locator('p')
    .filter({ hasText: 'Код приглашения (одноразовый, действует 72 часа)' })
    .locator('strong');
  assert.ok(
    (await displayedCode.innerText()).trim() === code,
    'The UI did not show the issued student invite.',
  );
  const student = await login(fixture.accounts.student, '/education/student-activate');
  const { page } = student;
  await page.locator('#education-student-invite:focus').waitFor();
  await page.keyboard.insertText(code);
  let activated;
  try {
    [activated] = await Promise.all([
      page.waitForResponse(
        (response) => new URL(response.url()).pathname === '/api/education/student-activate',
      ),
      page.locator('form button[type="submit"]').click(),
    ]);
  } catch (error) {
    const path = new URL(page.url()).pathname;
    const alert = await page
      .locator('main .app-feedback-error[role="alert"]')
      .first()
      .textContent({ timeout: 1000 })
      .catch(() => '');
    throw new Error(
      `Student activation did not reach Core at ${path}${alert ? `; UI: ${alert}` : ''}.`,
      { cause: error },
    );
  }
  if (!activated.ok()) {
    const failure = await activated.json();
    throw new Error(
      `Student activation: HTTP ${activated.status()} (${failure.error?.meta?.educationCode ?? failure.error?.code ?? 'unknown'})`,
    );
  }
  await page.waitForURL((url) => url.pathname === '/student/home');
  return student;
}

async function verifyStudent(teacher, first) {
  const student = await activateStudent(teacher, first);
  const { page, api } = student;
  await page.getByText(first.title, { exact: true }).waitFor();
  const dashboard = await api('/dashboard?view=student', { resource: 'workspace' });
  const education = dashboard.widgets.find((widget) => widget.id === 'education.student');
  assert.equal(education.data.nextLesson.id, first.lesson.id);
  assert.ok(education.data.groups.some((group) => group.id === first.groupId));
  assert.equal(typeof education.data.homeworkOverview.progress.assigned, 'number');
  assert.ok(dashboard.widgets.every((widget) => ['education.student', 'notifications.unread'].includes(widget.id)));
  const checkPath = (expected) => page.waitForURL((url) => url.pathname === expected && !url.search);
  await page.locator('.edu-homework-summary header a[href="/student/homework"]').click();
  await checkPath('/student/homework');
  await page.locator('.app-bottom-nav a[href="/student/homework"][aria-current="page"]').waitFor();
  await page.goBack();
  await checkPath('/student/home');
  await page.goForward();
  await checkPath('/student/homework');
  await page.goBack();
  await checkPath('/student/home');
  const contextualHeader = page.locator('header').filter({ has: page.getByRole('heading') });
  const contextualLink = (path) => contextualHeader.getByRole('link').and(page.locator(`a[href="${path}"]`));
  const portalMenu = async (path) => {
    await page.locator('.app-layout__menu-button').click();
    await page.locator(`.mobile-menu a[href="${path}"]`).click();
    await checkPath(path);
  };
  await portalMenu('/student/notifications');
  await page.locator('.app-layout__menu-button').click();
  await page.locator('.mobile-menu a[href="/student/notifications"][aria-current="page"]').waitFor();
  await page.keyboard.press('Escape');
  await page.getByRole('banner').getByRole('link', { name: 'Сегодня', exact: true })
    .and(page.locator('a[data-page-back][href="/student/home"]')).click();
  await checkPath('/student/home');
  await portalMenu('/student/schedule');
  await checkPath('/student/schedule');
  const { timezone } = await api('/context');
  await verifyPortalCalendarDay(page, first.lesson, timezone, {
    href: `/student/diary/${first.lesson.id}`,
  });
  await contextualLink('/student/diary').click();
  await checkPath('/student/diary');
  await contextualLink('/student/schedule').click();
  await checkPath('/student/schedule');
  await page.locator('.app-bottom-nav a[href="/student/home"]').click();
  await checkPath('/student/home');
  console.log('Navigation: Student homework summary links to the active homework tab with Back and Forward; Notifications and Diary/Schedule contextual links resolve.');
  await page.locator(`a[href="/student/diary/${first.lesson.id}"]`).click();
  await page.getByRole('heading', { name: first.title }).waitFor();
  await page.locator('.app-bottom-nav a[aria-current="page"][href="/student/diary"]:visible').waitFor();
  await page.setViewportSize({ width: 1280, height: 800 });
  await page.locator('.app-workspace-sidebar__nav a[aria-current="page"][href="/student/diary"]:visible').waitFor();
  assert.equal(await page.locator('.app-workspace-sidebar__nav a[href="/student/schedule"]').isVisible(), true);
  assert.equal(await page.locator('main nav a[href="/student/schedule"]').count(), 0, 'Desktop navigation is shown once');
  assert.equal(await page.locator('main .app-page .app-page').count(), 0, 'Portal route has one page frame');
  assert.equal(await page.locator('.app-bottom-nav').isVisible(), false);
  await page.setViewportSize({ width: 393, height: 852 });
  assert.equal((await api('/student/home')).nextLesson.id, first.lesson.id);
  await portalMenu('/student/documents');
  const bytes = Buffer.from('Disposable student document\n');
  const name = 'student-document.txt';
  const file = page.locator('.app-item-list__row').filter({ hasText: name });
  try {
    const [uploaded] = await Promise.all([
      page.waitForResponse(
        (response) =>
          response.request().method() === 'POST' &&
          /^\/api\/storage\/transfers\/[^/]+\/complete$/.test(new URL(response.url()).pathname),
      ),
      studentDocumentInput(page).setInputFiles({ name, mimeType: 'text/plain', buffer: bytes }),
    ]);
    assert.equal(uploaded.status(), 200);
    await file.waitFor();
  } catch (cause) {
    const issue = await page.getByRole('main').getByRole('alert').first()
      .textContent({ timeout: 1000 }).catch(() => '');
    throw new Error('Private document upload was not confirmed. ' +
      (issue?.trim() || 'No error message was shown.'), { cause });
  }
  await student.reopen();
  await file.waitFor();
  const preview = page.getByRole('dialog', { name });
  const storageFailures = [];
  const failed = (request) => {
    const host = new URL(request.url()).host;
    if (host.endsWith(':18339')) storageFailures.push(request.failure()?.errorText ?? 'transport failure');
  };
  const response = (result) => {
    const url = new URL(result.url());
    if ((url.host.endsWith(':18339') || url.pathname.startsWith('/api/storage/')) && result.status() >= 400)
      storageFailures.push(`${result.request().method()} ${result.status()}`);
  };
  page.on('requestfailed', failed);
  page.on('response', response);
  try {
    await file.getByRole('button', { name: `Предпросмотр ${name}`, exact: true }).click();
    await preview.getByText('Disposable student document').waitFor();
  } catch (cause) {
    const content = await preview.innerText({ timeout: 1000 }).catch(() => 'No preview dialog');
    throw new Error(`Private document preview did not render. ${content.slice(0, 180)}. Storage: ${storageFailures.join(', ') || 'no failed transport reported'}.`, { cause });
  } finally {
    page.off('requestfailed', failed);
    page.off('response', response);
  }
  await page.keyboard.press('Escape');
  await preview.waitFor({ state: 'hidden' });
  const downloadButton = file.getByRole('button', { name: 'Скачать', exact: true });
  const downloaded = page.waitForEvent('download');
  await downloadButton.click();
  const download = await downloaded;
  assert.deepEqual(readFileSync(await download.path()), bytes);
  // The button changes its accessible name during transfer. Start a fresh
  // hover after it returns and capture the tooltip, including its contrast.
  await page.mouse.move(0, 0);
  await downloadButton.hover();
  const downloadHint = page.getByRole('tooltip', { name: 'Скачать', exact: true });
  await downloadHint.waitFor();
  await waitForStableAppearance(page);
  assert.equal(await downloadHint.evaluate(el => getComputedStyle(el).opacity), '1');
  mkdirSync('screenshots/education-real', { recursive: true });
  await page.screenshot({
    path: 'screenshots/education-real/student-documents.png',
    animations: 'disabled',
  });
  await captureAuthenticated(page, { suite: 'education-student', screen: 'documents' });
  console.log(
    'Student invitation, login, lesson details and private S3 upload/download verified after reload.',
  );
  const invitation = await inviteParent(teacher.page, first, fixture.accounts.parent);
  const parent = await login(fixture.accounts.parent, '/parent/activate');
  await activateParent(parent.page, invitation.code, true);
  await verifyLearning({ teacher, student, parent, first });
}

async function verifyParent(teacher, first) {
  const second = await schedule(teacher, fixture.candidates[0].id, 'Занятие второго ребёнка', 3);
  const other = await schedule(teacher, fixture.candidates[1].id, 'Занятие другого ученика', 4);
  const firstInvite = await inviteParent(teacher.page, first, fixture.accounts.parent);
  const expired = await inviteParent(teacher.page, second, fixture.accounts.parent);
  assert.equal(runFixture('expire-parent-invite', expired.id).updated, true);
  const guest = await playwrightRequest.newContext({ ignoreHTTPSErrors: true });
  try {
    const response = await guest.get(`${origin}/api/education/parent/context`);
    assert.equal(response.status(), 401);
  } finally {
    await guest.dispose();
  }
  const { page, api } = await login(fixture.accounts.parent, '/parent/activate');
  await observeAuthenticated(page);
  await page.locator('#parent-invite-code:focus').waitFor();
  await activateParent(page, 'invalid-disposable-invitation', false);
  await activateParent(page, expired.code, false);
  const secondInvite = await issueParentCode(
    teacher.page,
    second.id,
    fixture.accounts.parent.personId,
    'Повторить приглашение',
  );
  const [rights, scope] = await Promise.all([
    page.waitForResponse(response => new URL(response.url()).pathname === '/api/auth/me'),
    page.waitForResponse(response => new URL(response.url()).pathname === '/api/workspace/context'),
    activateParent(page, firstInvite.code, true),
  ]);
  assert.equal(rights.status(), 200);
  assert.equal(scope.status(), 200);
  await page.getByText(first.title, { exact: true }).waitFor();
  await page.getByRole('button', { name: 'Открыть меню', exact: true }).click();
  const mobileMenu = page.getByRole('dialog').filter({ has: page.locator('.mobile-menu') });
  await mobileMenu.locator('a[href^="/parent/notifications"]').waitFor();
  await mobileMenu.locator('a[href="/drive"]').waitFor();
  await mobileMenu.locator('a[href="/chat"]').waitFor();
  await page.keyboard.press('Escape');
  await mobileMenu.waitFor({ state: 'detached' });
  await page.locator('a[href="/parent/activate"]').click();
  await activateParent(page, firstInvite.code, false);
  await activateParent(page, secondInvite.code, true);

  for (const width of [320, 393, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 852 });
    await selectDropdown(page, 'education-parent-child', `${organization}:${first.id}`);
    await page.getByText(first.title, { exact: true }).waitFor();
    assert.equal(await page.getByText(second.title, { exact: true }).count(), 0);
    assert.ok(
      await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1),
      `Parent home overflow at ${width}px`,
    );
    await selectDropdown(page, 'education-parent-child', `${organization}:${second.id}`);
    await page.getByText(second.title, { exact: true }).waitFor();
    assert.equal(await page.getByText(first.title, { exact: true }).count(), 0);
  }

  const parentHome = new URL(page.url());
  const timeOrigin = await page.evaluate(() => performance.timeOrigin);
  const parentContext = await api('/parent/context');
  assert.equal(parentContext.locale, 'ru-RU');
  async function checkLanguage(expected) {
    const profile = page.locator('header [data-shell-profile]');
    await profile.click();
    const language = page.locator('[role="menuitem"][data-menu-id="locale"]');
    await language.waitFor();
    assert.equal((await language.textContent())?.trim().split(':')[0], expected);
    await page.keyboard.press('Escape');
    await language.waitFor({ state: 'hidden' });
  }
  await checkLanguage('RU');
  await shellAction(page, 'locale');
  await page.getByRole('heading', { name: 'Home', level: 1, exact: true }).waitFor();
  await checkLanguage('EN');
  assert.equal(await page.locator('html').getAttribute('lang'), 'en');
  assert.equal(page.url(), parentHome.href);
  await page.getByText(second.title, { exact: true }).waitFor();
  const languageAxe = await new AxeBuilder({ page }).include('header.app-header')
    .withRules(['label-content-name-mismatch']).analyze();
  assert.deepEqual(languageAxe.violations.map(({ id }) => id), []);
  await captureAuthenticated(page, { suite: 'education-parent', screen: 'home' });

  await page.locator('a[href="/parent/activate"]').click();
  await page.waitForURL((url) => url.pathname === '/parent/activate');
  await Promise.all([
    page.waitForResponse((response) =>
      response.ok() && new URL(response.url()).pathname === '/api/education/parent/context'),
    navigateClientSide(page, parentHome.pathname + parentHome.search),
  ]);
  await page.getByText(second.title, { exact: true }).waitFor();
  assert.equal(await page.locator('html').getAttribute('lang'), 'en');
  assert.equal(await page.evaluate(() => performance.timeOrigin), timeOrigin);
  await checkLanguage('EN');
  await shellAction(page, 'locale');
  await page.getByRole('heading', { name: 'Главная', level: 1, exact: true }).waitFor();
  await checkLanguage('RU');
  assert.equal(await page.locator('html').getAttribute('lang'), 'ru');
  assert.equal(page.url(), parentHome.href);
  console.log('Parent RU/EN, selected child and language persistence after context refresh verified.');

  for (const section of ['schedule', 'diary', 'homework', 'progress', 'notifications']) {
    const expectedPath = section === 'notifications'
      ? '/api/notifications'
      : `/api/education/parent/children/${second.id}/${section}`;
    const [opened] = await Promise.all([
      page.waitForResponse((response) => new URL(response.url()).pathname === expectedPath),
      page.locator(`.app-workspace-sidebar__nav a[href^="/parent/${section}"]`).click(),
    ]).catch((cause) => {
      throw new Error(`Parent ${section} did not request the selected child's content`, { cause });
    });
    assert.equal(opened.status(), 200, `Parent ${section} returned HTTP ${opened.status()}`);
    const scope = opened.request().headers();
    assert.equal(scope['x-platform-organization'], organization);
    if (section === 'notifications') assert.equal(scope['x-platform-student'], second.id);
    await page.locator(`.app-workspace-sidebar__nav a[aria-current="page"][href^="/parent/${section}"]`).waitFor();
    if (section === 'schedule')
      await verifyPortalCalendarDay(page, second.lesson, parentContext.timezone);
    if (section === 'diary') {
      await page.locator('#parent-schedule-from').fill('01.04.2026');
      await page.locator('#parent-schedule-to').fill('14.04.2026');
      const [filtered] = await Promise.all([
        page.waitForResponse((response) => {
          const url = new URL(response.url());
          return url.pathname === expectedPath &&
            url.searchParams.get('from') === '2026-04-01' &&
            url.searchParams.get('to') === '2026-04-14';
        }),
        page.getByRole('button', { name: 'Применить', exact: true }).click(),
      ]);
      assert.equal(filtered.status(), 200);
      assert.equal(new URL(filtered.url()).searchParams.get('offset'), '0');
    }
  }
  await api(`/parent/children/${second.id}/notifications`, { status: 404 });
  await page.setViewportSize({ width: 320, height: 740 });
  const parentBottomNav = page.locator('.app-bottom-nav');
  await parentBottomNav.waitFor();
  assert.ok(await parentBottomNav.evaluate((nav) => {
    const viewport = nav.getBoundingClientRect();
    return nav.scrollWidth <= nav.clientWidth + 1 && [...nav.querySelectorAll('a')].every((link) => {
      const target = link.getBoundingClientRect();
      return target.height >= 44 && target.width >= 44 && target.left >= viewport.left &&
        target.right <= viewport.right + 1;
    });
  }), 'Parent bottom tabs should fit within the viewport and remain touch targets at 320px');
  await page.getByRole('button', { name: 'Открыть меню', exact: true }).click();
  const parentMenu = page.getByRole('dialog', { name: 'Меню', exact: true });
  await parentMenu.locator('a[aria-current="page"][href^="/parent/notifications"]').waitFor();
  await page.keyboard.press('Escape');
  await parentMenu.waitFor({ state: 'hidden' });
  await page.setViewportSize({ width: 393, height: 852 });
  assert.equal(await page.locator('a[href^="/student/"], a[href^="/lessons/"]').count(), 0);
  const secondHome = `**/api/education/parent/children/${second.id}/home`;
  const disconnect = (route) => route.abort('failed');
  await page.route(secondHome, disconnect);
  await parentBottomNav.locator('a[href^="/parent/home"]').click();
  const retry = page.getByRole('alert').getByRole('button', { name: 'Повторить' });
  await retry.waitFor();
  await page.unroute(secondHome, disconnect);
  await retry.click();
  await page.getByText(second.title, { exact: true }).waitFor();

  const firstHome = `**/api/education/parent/children/${first.id}/home`;
  const firstRead = Promise.withResolvers();
  const releaseRead = Promise.withResolvers();
  const firstReadFinished = Promise.withResolvers();
  await page.route(
    firstHome,
    async (route) => {
      try {
        const response = await route.fetch({ timeout: 10000 });
        firstRead.resolve();
        await releaseRead.promise;
        await route.fulfill({ response }).catch(() => {});
      } catch (error) {
        firstRead.reject(error);
      } finally {
        firstReadFinished.resolve();
      }
    },
    { times: 1 },
  );
  try {
    await Promise.all([
      page.waitForRequest(firstHome),
      selectDropdown(page, 'education-parent-child', `${organization}:${first.id}`),
      firstRead.promise,
    ]);
    await selectDropdown(page, 'education-parent-child', `${organization}:${second.id}`);
    await page.getByText(second.title, { exact: true }).waitFor();
  } finally {
    releaseRead.resolve();
  }
  await firstReadFinished.promise;
  assert.equal(await page.getByText(first.title, { exact: true }).count(), 0);
  await api(`/parent/children/${other.id}/home`, { status: [403, 404] });
  await navigateClientSide(page, `/parent/home?child=${other.id}&organization=${organization}`);
  const unavailable = page.getByText(/Доступ к выбранному ребёнку отсутствует/);
  await unavailable.waitFor();
  assert.equal(await page.getByText(other.title, { exact: true }).count(), 0);

  await navigateClientSide(page, `/parent/home?child=${first.id}&organization=${organization}`);
  await page.getByText(first.title, { exact: true }).waitFor();
  await navigateClientSide(teacher.page, `/students/${first.id}`);
  const family = teacher.page.locator('.edu-family');
  await openGuardianActions(teacher.page, fixture.accounts.parent.personId);
  await teacher.page.getByRole('menuitem', { name: 'Отозвать связь', exact: true }).click();
  await teacher.page
    .getByRole('dialog', { name: 'Отозвать связь' })
    .getByRole('button', { name: 'Подтвердить', exact: true })
    .click();
  await family.getByText('Представитель · Отозвана', { exact: true }).waitFor();
  if (!(await unavailable.isVisible())) {
    const refresh = page.getByRole('main').getByRole('button', { name: 'Обновить', exact: true });
    await Promise.race([unavailable.waitFor(), refresh.click()]);
  }
  await unavailable.waitFor();
  assert.equal(await page.getByText(first.title, { exact: true }).count(), 0);
  await api(`/parent/children/${first.id}/home`, { status: [403, 404] });
  const secondHomePath = `/parent/children/${second.id}/home`;
  const remaining = await api(secondHomePath);
  assert.equal(remaining.nextLesson?.title, second.title, 'Revocation must preserve the other child’s schedule.');
  const outcomes = [];
  const recordHome = (response) => {
    if (new URL(response.url()).pathname === `/api/education${secondHomePath}`) outcomes.push(response.status());
  };
  page.on('response', recordHome);
  const hasSecondChild = (url) => url.pathname === '/parent/home'
    && url.searchParams.get('child') === second.id
    && url.searchParams.get('organization') === organization;
  try {
    await selectDropdown(page, 'education-parent-child', `${organization}:${second.id}`);
    await page.waitForURL(hasSecondChild);
    await page.getByText(second.title, { exact: true }).waitFor();
  } catch (error) {
    throw new Error(
      `Switch after revocation: URL selected remaining child=${hasSecondChild(new URL(page.url()))}, home HTTP statuses=${outcomes.join(', ') || 'none'}, unavailable message=${await unavailable.isVisible()}.`,
      { cause: error },
    );
  } finally {
    page.off('response', recordHome);
  }
  console.log(
    'Parent invitation, replay rejection, child reads, switching, unrelated-child denial and revocation verified.',
  );
}

async function verifyDevice(teacher, student, next) {
  const { page, api } = teacher;
  const classroomReads = [];
  const watchRooms = (request) => {
    const url = new URL(request.url());
    if (request.method() === 'GET' && url.pathname === '/api/device-management/classrooms') {
      classroomReads.push(url.searchParams.get('search') ?? '');
    }
  };
  page.on('request', watchRooms);
  let classroomId;
  await navigateClientSide(page, '/devices');
  await page.getByText('Нет компьютеров', { exact: true }).waitFor();
  assert.equal(await page.locator('#search-filter').count(), 0);
  await openTableControls(page);
  assert.deepEqual(classroomReads, [], 'Closed classroom controls must not fetch classroom pages.');
  if (next) {
    await page.getByRole('button', { name: 'Классы', exact: true }).click();
    const classrooms = page.getByRole('dialog', { name: 'Классы', exact: true });
    const initialName = 'Класс для сквозной проверки';
    const renamedClass = 'Класс после переименования 0';
    await classrooms.locator('#new-classroom-name').fill(initialName);
    const [created] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' &&
        new URL(response.url()).pathname === '/api/device-management/classrooms'
      ),
      classrooms.getByRole('button', { name: 'Создать класс', exact: true }).click(),
    ]);
    assert.equal(created.status(), 201);
    const classroom = (await created.json()).data;
    assert.equal(classroom.name, initialName);
    classroomId = classroom.id;
    await classrooms.getByRole('listitem').filter({ hasText: initialName })
      .getByRole('button', { name: 'Изменить', exact: true }).click();
    await classrooms.locator(`#rename-${classroom.id}`).fill(renamedClass);
    const [updated] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'PUT' &&
        new URL(response.url()).pathname === `/api/device-management/classrooms/${classroom.id}`
      ),
      classrooms.locator(`#rename-${classroom.id}`).press('Enter'),
    ]);
    assert.equal(updated.status(), 200);
    assert.equal((await updated.json()).data.name, renamedClass);
    await classrooms.getByText(renamedClass, { exact: true }).waitFor();
    await page.keyboard.press('Escape');
    await classrooms.waitFor({ state: 'hidden' });
  }
  await page.getByRole('button', { name: 'Добавить компьютер', exact: true }).click();
  const form = page.getByRole('dialog', { name: 'Добавить компьютер', exact: true });
  await form.locator('#education-device-number').fill('F06-1');
  await form.locator('#education-device-name').fill('Учебный компьютер');
  if (classroomId) {
    classroomReads.length = 0;
    await form.locator('#education-device-classroom').click();
    const menu = page.locator('#education-device-classroom-menu');
    await menu.locator(`[data-menu-id="${classroomId}"]`).waitFor();
    await Promise.all([
      page.waitForResponse(response => {
        const url = new URL(response.url());
        return response.status() === 200 && url.pathname === '/api/device-management/classrooms'
          && url.searchParams.get('search') === '0';
      }),
      page.locator('.app-menu').filter({ has: menu }).getByRole('searchbox').fill('0'),
    ]);
    await selectDropdown(page, 'education-device-classroom', classroomId);
    await menu.waitFor({ state: 'hidden' });
    assert.deepEqual(classroomReads, ['', '0']);
    assert.match(await form.locator('#education-device-classroom').innerText(), /после переименования 0/);
  }
  page.off('request', watchRooms);
  await form.getByRole('button', { name: 'Сохранить', exact: true }).click();
  const card = page.getByTestId('device-row').filter({ hasText: 'Учебный компьютер' });
  await revealTableRow(card);
  await page.locator('#search-filter').waitFor({ state: 'attached' });
  await card.getByText('нет на связи', { exact: true }).waitFor();

  const resource = 'device-management';
  const listing = await api('/devices', { resource });
  const device = listing.items.find((item) => item.number === 'F06-1');
  assert.ok(device, 'Created device is missing from the scoped backend list.');
  assert.equal(device.classroomId, classroomId ?? null);
  const deviceDetails = () => api(`/devices/${device.id}`, { resource });
  const path = `/devices/${device.id}`;
  const previousHeader = { 'X-Education-Organization': organization };
  assert.equal((await api(path, { resource, scopeHeaders: previousHeader })).id, device.id);
  assert.notEqual(fixture.otherOrganizationId, organization);
  assert.ok(fixture.otherOrganizationId);
  await api(path, {
    resource, status: 400, conflictCode: 'deviceCode',
    scopeHeaders: { ...previousHeader, 'X-Platform-Organization': fixture.otherOrganizationId },
  });
  await api(path + '?organizationId=' + fixture.otherOrganizationId, {
    resource, status: 400, conflictCode: 'deviceCode',
  });
  const dialog = page.getByRole('dialog', { name: 'Подробнее' });
  await navigateClientSide(page,'/search?category=devices&q=F06-1');
  const deviceResult=page.getByTestId('search-result-item').filter({hasText:'Учебный компьютер'});
  await deviceResult.waitFor();
  const deviceLink=new URL(await deviceResult.getAttribute('href'),page.url());
  assert.equal(deviceLink.pathname,'/devices');
  assert.equal(deviceLink.searchParams.get('deviceId'),device.id);
  assert.equal(deviceLink.searchParams.get('workspaceOrg'),organization);
  const [openedDevice]=await Promise.all([
    page.waitForResponse(response=>new URL(response.url()).pathname==='/api/device-management/devices/'+device.id),
    deviceResult.click(),
  ]);
  assert.equal(openedDevice.status(),200);
  assert.equal(openedDevice.request().headers()['x-platform-organization'],organization);
  await dialog.waitFor();
  await page.keyboard.press('Escape');
  await dialog.waitFor({state:'hidden'});
  await page.waitForURL(url => !url.searchParams.has('deviceId') && url.searchParams.get('workspaceOrg') === organization);
  await revealTableRow(card);
  await card.getByRole('button', { name: 'Подробнее' }).click();
  await dialog.getByRole('button', { name: 'Код регистрации' }).click();
  const code = (await dialog.locator('.edu-invite-pill code').innerText()).trim();

  // Only the Agent protocol is simulated. Operator actions still happen through Vue and Core.
  const agent = await playwrightRequest.newContext({ ignoreHTTPSErrors: true });
  let credential;
  async function reportAgent(path, data, credential, expected = 200) {
    const response = await agent.post(`${env.CORE_API_URL}/api/device-agent/${path}`, {
      data,
      ...(credential ? { headers: { Authorization: `Bearer ${credential}` } } : {}),
    });
    assert.equal(response.status(), expected, `Device test adapter failed on ${path}`);
    return (await response.json()).data;
  }
  try {
    const enrolled = await reportAgent('enroll', { code }, '', 201);
    credential = enrolled.credential;
    assert.equal(enrolled.deviceId, device.id);
    const registered = await deviceDetails();
    assert.equal(registered.status, 'OFFLINE');
    assert.ok(!registered.availableActions.includes('assign'));
    const liveRead = page.waitForResponse(
      async (response) => response.ok() && response.request().method() === 'GET'
        && new URL(response.url()).pathname === '/api/device-management/devices/' + device.id
        && (await response.json()).data.availableActions.includes('assign'),
      { timeout: 15_000 },
    );
    await reportAgent(
      'heartbeat',
      {
        state: {
          version: 'frontend06-test-adapter',
          machineReady: true,
          hasUnfinishedDocuments: false,
        },
      },
      enrolled.credential,
    );
    await reportAgent(
      'events',
      { kind: 'boot', payload: { testAdapter: true } },
      enrolled.credential,
    );
    const automatic = await liveRead;
    assert.equal(automatic.request().headers()['x-platform-organization'], organization);
    await dialog.getByRole('button', { name: 'Назначить ученика' }).waitFor({ state: 'visible' });
  } finally {
    await agent.dispose();
  }

  await dialog.getByRole('button', { name: 'Обновить' }).click();
  await dialog.getByRole('button', { name: 'Назначить ученика' }).click();
  await page.locator('.edu-roster-item').filter({ hasText: 'Мира' }).click();
  await page.getByRole('button', { name: 'Начать подготовку' }).click();
  await card.getByText('зарезервирован', { exact: true }).waitFor();
  const reserved = await deviceDetails();
  assert.equal(reserved.sessions[0].studentId, student.id);
  if (!(await dialog.isVisible())) await card.getByRole('button', { name: 'Подробнее' }).click();
  if (next) {
    const { verifyClassroomLifecycle } = await import('./e2e-education-classroom.mjs');
    await verifyClassroomLifecycle({
      teacher, dialog, card, device, deviceDetails, credential, next, first: reserved.sessions[0],
      coreUrl: env.CORE_API_URL, otherOrganizationId: fixture.otherOrganizationId,
    });
    return;
  }
  await dialog.getByRole('button', { name: 'Отменить назначение' }).click();
  await page
    .getByRole('dialog', { name: 'Отменить назначение' })
    .getByRole('button', { name: 'Отменить назначение' })
    .click();
  await card.getByText('нет на связи', { exact: true }).waitFor();
  assert.equal((await deviceDetails()).sessions[0].status, 'CLOSED');
  if (await dialog.isVisible()) await dialog.getByRole('button', { name: 'Назад' }).click();

  await revealTableRow(card);
  await card.getByRole('button', { name: 'Журнал компьютера' }).click();
  const history = page.getByRole('dialog', { name: 'Журнал компьютера' });
  await history.getByText('Мира', { exact: false }).waitFor();
  await history.getByRole('button', { name: 'События и ошибки' }).click();
  await history.getByText('Агент запущен', { exact: true }).waitFor();
  await history.getByText('Назначение отменено', { exact: true }).waitFor();
  await history.getByRole('button', { name: 'История команд' }).click();
  await history.locator('.app-item-list').waitFor();
  mkdirSync('screenshots/education-real', { recursive: true });
  await page.screenshot({
    path: 'screenshots/education-real/device-history.png',
    animations: 'disabled',
  });
  console.log(
    'Device registration, readiness heartbeat, assignment, cancellation and journal verified with a synthetic Agent protocol adapter.',
  );
}

try {
  const teacher = await login(fixture.accounts.teacher, '/today');
  if (role === 'teacher') {
    await verifyWorkspaceLocale(teacher.page);
    await verifyQuestionBank(teacher.page);
    const { verifyEnrollmentToJournal, verifyGroupLifecycle } = await import('./e2e-education-teacher.mjs');
    const first = await verifyEnrollmentToJournal(teacher, { otherOrganizationId: fixture.otherOrganizationId });
    await verifyGroupLifecycle(teacher, first, {
      personId: fixture.accounts.student.personId,
      openTeacher: (path) => login(fixture.accounts.teacher, path),
      async verifyRoles({ sourcePath, targetPath, first, weekDate }) {
        const observer = fixture.accounts.observer;
        const administrator = fixture.accounts.administrator;
        await teacher.api(`${sourcePath}/teachers`, { method: 'PUT',
          body: { accountIds: [observer.id, administrator.id] } });
        const view = `${sourcePath}/attendance?date=${weekDate}`;
        const reader = await login(observer, view);
        try {
          await reader.page.getByRole('table').getByText('Присутствует', { exact: true }).waitFor();
          assert.equal(await reader.page.locator(`#attendance-${first.lesson.id}-${first.student.id}`).count(), 0);
          await reader.api(`/lessons/${first.lesson.id}/participants/${first.student.id}`, {
            method: 'PUT', body: { status: 'absent' }, status: 403,
          });
          assert.deepEqual((await reader.api(`${sourcePath}/links`)).items, []);
          await reader.api(targetPath, { status: 404 });
        } finally {
          await reader.page.context().close();
        }
        const admin = await login(administrator, view);
        try {
          await admin.page.locator(`#attendance-${first.lesson.id}-${first.student.id}`).waitFor();
          await admin.api(`/lessons/${first.lesson.id}/participants/${first.student.id}`, {
            method: 'PUT', body: { status: 'present' },
          });
        } finally {
          await admin.page.context().close();
        }
      },
      async openPortals(record) {
        const pupil = await activateStudent(teacher, record);
        const invite = await inviteParent(teacher.page, record, fixture.accounts.parent);
        const family = await login(fixture.accounts.parent, '/parent/activate');
        await activateParent(family.page, invite.code, true);
        return {
          async verify({ historical, futureA, futureB, comment, student }) {
            await navigateClientSide(pupil.page, `/student/diary/${historical.id}`);
            await pupil.page.getByText(comment, { exact: true }).waitFor();
            const lesson = await pupil.api(`/student/lessons/${historical.id}`);
            assert.equal(lesson.attendance, 'present');
            assert.equal(lesson.resultStatus, 'mastered');
            assert.equal(lesson.groupId, historical.groupId);
            assert.deepEqual(lesson.materials, []);
            await pupil.api(`/student/lessons/${futureA.id}`, { status: 404 });
            assert.equal((await pupil.api(`/student/lessons/${futureB.id}`)).attendance, 'pending');
            await navigateClientSide(family.page, '/parent/diary');
            await family.page.getByText(comment, { exact: false }).first().waitFor();
            const diary = await family.api(`/parent/children/${student.id}/diary`, { studentId: student.id });
            assert.equal(diary.items.find(({ id }) => id === historical.id)?.resultStatus, 'mastered');
            assert.ok(!diary.items.some(({ id }) => id === futureA.id));
            const calendarContext = await family.api('/parent/context');
            await verifyPortalCalendarDay(family.page, historical, calendarContext.timezone, { note: comment });
            await pupil.api(`/lessons/${historical.id}/participants/${student.id}`, {
              method: 'PUT', body: { status: 'absent' }, status: 403,
            });
            await family.api(`/lessons/${historical.id}/participants/${student.id}`, {
              method: 'PUT', body: { status: 'absent' }, status: 403,
            });
          },
        };
      },
    });
  } else {
    const first = await schedule(
      teacher,
      fixture.accounts.student.personId,
      'Занятие первого ребёнка',
    );
    assert.ok(first.id, 'Education fixture enrollment did not return a student ID.');
    if (role === 'student') await verifyStudent(teacher, first);
    else if (role === 'storage') {
      const { verifyStorageRecovery } = await import('./e2e-education-storage.mjs');
      await verifyStorageRecovery({
        student: await activateStudent(teacher, first),
        organizationId: organization,
        otherOrganizationId: fixture.otherOrganizationId,
        switchOrganizationId: fixture.switchOrganizationId,
        openStudent: () => login(fixture.accounts.student, '/student/documents'),
        setQuota: (bytes) => runFixture('set-storage-quota', organization, first.id, String(bytes)),
      });
    } else if (role === 'parent') await verifyParent(teacher, first);
    else if (role === 'classroom') {
      // Seed both students before the assignment dialog caches the roster.
      const next = await teacher.api('/students', {
        method: 'POST',
        body: { groupId: first.groupId, personId: fixture.candidates[0].id },
        status: 201,
      });
      assert.ok(next?.id, 'Classroom fixture enrollment did not return the second student ID.');
      await verifyDevice(teacher, first, next);
    } else await verifyDevice(teacher, first);
  }
  assert.deepEqual(errors, [], 'Uncaught browser errors');
} finally {
  await browser.close();
}

async function verifyWorkspaceLocale(page) {
  const viewport = page.viewportSize();
  const path = '/workspace?workspaceOrg=' + organization;
  await navigateClientSide(page, path);
  const actions = page.locator('.ws-dashboard__actions-grid');
  await actions.getByRole('button', { name: 'Новая группа', exact: true }).waitFor();
  const opened = await page.evaluate(() => performance.timeOrigin);
  for (const [locale, label, width] of [['en-US', 'New group', 320], ['ru-RU', 'Новая группа', 1280]]) {
    await page.setViewportSize({ width, height: 800 });
    const [response] = await Promise.all([
      page.waitForResponse((res) => new URL(res.url()).pathname === '/api/workspace/dashboard' &&
        res.request().headers()['x-client-locale'] === locale),
      shellAction(page, 'locale'),
    ]);
    assert.equal(response.status(), 200);
    const { data } = await response.json();
    assert.equal(data.organizationId, organization);
    assert.equal(data.quickActions.find(({ key }) => key === 'education.group.create')?.label, label);
    await actions.getByRole('button', { name: label, exact: true }).waitFor();
    assert.equal(await page.evaluate(() => performance.timeOrigin), opened);
    assert.equal(new URL(page.url()).searchParams.get('workspaceOrg'), organization);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  }
  await page.setViewportSize(viewport);
  await navigateClientSide(page, '/today');
  console.log('Workspace dashboard language and organization verified without a page reload.');
}

async function verifyQuestionBank(page) {
  const viewport = page.viewportSize();
  await navigateClientSide(page, '/assessments/new');
  await page.getByRole('button', { name: 'Из банка вопросов', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Банк вопросов' });
  await dialog.getByRole('button', { name: 'Импорт JSON' }).click();
  const [download] = await Promise.all([
    page.waitForEvent('download'),
    dialog.getByRole('button', { name: 'Скачать пример' }).click(),
  ]);
  const sample = JSON.parse(readFileSync(await download.path(), 'utf8')).items[0];
  await download.delete();
  const prompt = sample.content.prompt;
  async function submit(items, status) {
    await dialog.locator('input[type=file]').setInputFiles({
      name: 'bank.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify({ items })),
    });
    const [response] = await Promise.all([
      page.waitForResponse((r) => new URL(r.url()).pathname === '/api/activity/question-bank/import'),
      dialog.getByRole('button', { name: `Добавить (${items.length})` }).click(),
    ]);
    assert.equal(response.status(), status);
    return response.json();
  }
  await page.setViewportSize({ width: 320, height: 640 });
  const invalid = await submit([sample, { ...sample, answerKey: null }], 422);
  assert.equal(invalid.error.meta.itemNumber, 2);
  await dialog.getByRole('alert').filter({ hasText: '№ 2' }).waitFor();
  assert.ok(await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth + 1 && document.documentElement.scrollWidth <= innerWidth + 1));
  const first = (await submit([sample, sample], 200)).data;
  assert.equal(first.importedCount, 1);
  assert.equal(first.skippedCount, 1);
  await dialog.getByText(prompt, { exact: true }).waitFor();
  await page.setViewportSize({ width: 1280, height: 800 });
  const replay = (await submit([sample], 200)).data;
  assert.deepEqual([replay.importedCount, replay.skippedCount], [0, 1]);
  await dialog.getByText(prompt, { exact: true }).waitFor();
  assert.equal(await dialog.getByText(prompt, { exact: true }).count(), 1);
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await page.setViewportSize(viewport);
  await navigateClientSide(page, '/today');
  console.log('Question bank template, atomic rejection, import and replay verified.');
}
