// Real HTTP, PostgreSQL and private files on a proven disposable Core runtime. No API routes are mocked.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { request as playwrightRequest } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { evaluateCoreMutationGate } from './core-e2e-guard.mjs';
import {
  clickTableRowLink,
  launchBrowser,
  localDateTime as wall,
  openTableControls,
  selectDropdown,
  stableScreenshot,
  waitForStableAppearance,
} from './e2e-support.mjs';
import {
  captureAuthenticated,
  observeAuthenticated,
} from './frontend09-authenticated-evidence.mjs';

const env = process.env;
if (process.argv.includes('--check-guard')) {
  const gate = await evaluateCoreMutationGate(env);
  assert.equal(gate.allowed, false);
  console.log('Education mutations refuse without a proven disposable Core runtime.');
  process.exit(0);
}
const proof = await playwrightRequest.newContext({ ignoreHTTPSErrors: true });
try {
  const gate = await evaluateCoreMutationGate(env, async (url) => {
    const r = await proof.get(url, { timeout: 5000 });
    return { status: r.status(), json: () => r.json() };
  });
  assert.equal(gate.allowed, true, gate.reasons.join('; '));
} finally {
  await proof.dispose();
}
function fixture(command) {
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
          env.E2E_ISOLATION_PROOF,
        ],
        { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] },
      ),
    );
  } catch {
    throw new Error('Disposable Education fixture failed; private output suppressed.');
  }
}
const seeded = fixture('seed');
const browser = await launchBrowser();
const contexts = [];
const errors = [];
const states = [];
const requests = [];
function report(message) {
  states.push(message);
  console.log(message);
}
const artifact = 'screenshots/education-real';
mkdirSync(artifact, { recursive: true });
let main;
let moduleDisabled = false;
let scenarioFailed = false;
async function session(actor, width = 393) {
  const context = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width, height: 852 },
  });
  contexts.push(context);
  context.setDefaultTimeout(30000);
  context.setDefaultNavigationTimeout(45000);
  await context.addInitScript(() => {
    if (!sessionStorage.getItem('education.localeInitialized')) {
      localStorage.setItem('platform.locale', 'ru');
      sessionStorage.setItem('education.localeInitialized', 'true');
    }
    localStorage.setItem('platform.theme', 'light');
  });
  const page = await context.newPage();
  let access;
  let refresh;
  let clientHeaders = {};
  page.on('pageerror', (error) => errors.push(error.message));
  page.on('requestfailed', (request) => {
    const path = new URL(request.url()).pathname;
    if (request.resourceType() === 'stylesheet') {
      console.log(
        `Education stylesheet ${path}: ${request.failure()?.errorText ?? 'request failed'}`,
      );
    }
  });
  page.on('request', (request) => {
    requests.push(request.url());
    if (new URL(request.url()).pathname === '/api/auth/login')
      clientHeaders = Object.fromEntries(
        Object.entries(request.headers()).filter(([key]) => key.startsWith('x-client-')),
      );
  });
  page.on('response', async (response) => {
    const path = new URL(response.url()).pathname;
    if (
      response.status() >= 400 &&
      (path.startsWith('/api/education') || path === '/api/auth/login')
    )
      console.log(
        `Education API ${response.status()}: ${path.replace(/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}/g, ':id')}`,
      );
    if (/\/api\/auth\/(login|refresh|mfa\/verify)$/.test(path) && response.ok()) {
      const value = await response.json().catch(() => null);
      if (value?.data?.accessToken) {
        access = value.data.accessToken;
        refresh = value.data.refreshToken;
      }
    }
  });
  await page.goto(`${env.APP_URL}/education/login?redirect=/today`, {
    waitUntil: 'domcontentloaded',
  });
  const emailInput = page.locator('#education-email');
  await emailInput.waitFor({ state: 'visible', timeout: 30000 });
  const passkey = page.getByRole('button', { name: 'Войти с ключом', exact: true });
  assert.ok(
    (await passkey.isVisible()) && (await passkey.isEnabled()),
    'Education offers Core passkeys directly',
  );
  await emailInput.fill(actor.email);
  await page.locator('#education-password').fill(actor.password);
  await page.locator('form button[type=submit]').click();
  await page.waitForURL((url) => url.pathname === '/today', { timeout: 30000 });
  async function api(
    path,
    {
      method = 'GET',
      body,
      organization = actor.organizationId,
      status = 200,
      scopeHeaders,
      conflict = false,
    } = {},
  ) {
    assert.ok(access, 'A real Core access token was not observed.');
    const result = await page.evaluate(
      async ({ path, method, body, organization, access, headers, scopeHeaders }) => {
        const response = await fetch(
          (path.startsWith('/chat/') ? '/api' : '/api/education') + path,
          {
            method,
            credentials: 'omit',
            headers: {
              ...headers,
              Authorization: `Bearer ${access}`,
              ...(scopeHeaders ?? { 'X-Platform-Organization': organization }),
              ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
            },
            body: body === undefined ? undefined : JSON.stringify(body),
            signal: AbortSignal.timeout(15000),
          },
        );
        return {
          status: response.status,
          cache: response.headers.get('Cache-Control'),
          json: await response.json(),
        };
      },
      { path, method, body, organization, access, headers: clientHeaders, scopeHeaders },
    );
    assert.equal(result.status, status, `${path}: unexpected HTTP status`);
    assert.equal(result.cache, 'no-store', `${path}: personal response was cacheable`);
    if (conflict)
      assert.equal(result.json.error?.meta?.educationCode, 'conflicting_organization_context');
    return result.json.data;
  }
  async function storage() {
    const value = await page.evaluate(() =>
      JSON.stringify({ local: { ...localStorage }, session: { ...sessionStorage } }),
    );
    for (const secret of [access, refresh, actor.password].filter(Boolean))
      assert.ok(!value.includes(secret), 'An authentication secret reached browser storage.');
  }
  return { page, api, storage };
}
function localNoon(date, zone) {
  const utcNoon = Date.parse(`${date}T12:00:00Z`);
  const wallAtUtcNoon = Date.parse(`${wall(new Date(utcNoon), zone)}:00Z`);
  return new Date(utcNoon + (utcNoon - wallAtUtcNoon));
}
async function eventually(action, message) {
  for (let attempt = 0; attempt < 30; attempt++) {
    if (await action()) return;
    await new Promise((resolve) => setTimeout(resolve, 200));
  }
  throw new Error(message);
}
const teacherSidebar = '.app-workspace-shell .app-workspace-sidebar__nav';
const teacherBottomNav = '.app-bottom-nav';
function workspaceLink(page, path) {
  return page.locator(
    `${teacherSidebar}:visible a[href="${path}"], ${teacherBottomNav}:visible a[href="${path}"]`,
  );
}
async function today(page) {
  await workspaceLink(page, '/today').click();
  await page.locator('.edu-quick').waitFor();
}
async function openTeacherProfile(page) {
  await page.locator('[data-shell-profile]').click();
  const account = page.getByRole('menuitem', { name: /^(Профиль|Profile)$/ });
  await account.first().waitFor();
  assert.equal(await account.count(), 1);
  await account.click();
  await page.waitForURL((url) => url.pathname === '/admin/profile');
  await page.locator('main a[href="/education/profile"]').click();
  await page.waitForURL((url) => url.pathname === '/education/profile');
}
async function openPeriodPicker(page) {
  await page.getByRole('button', { name: /^(Выбрать период|Choose a period)\./ }).click();
  const picker = page.getByRole('dialog', { name: /^(Выбрать период|Choose a period)$/ });
  await picker.waitFor();
  return picker;
}
async function selectCalendarTab(page, name) {
  // View transitions keep the previous agenda visible until the selection commits.
  const tab = { name, exact: typeof name === 'string' };
  await page.getByRole('tab', tab).click();
  await page.getByRole('tab', { ...tab, selected: true }).waitFor();
}

async function selectCalendarFilter(page, value, name) {
  const filter = page.locator('#education-calendar-filter');
  await selectDropdown(page, 'education-calendar-filter', value);
  await filter.filter({ hasText: name }).waitFor();
  assert.match((await filter.innerText()).trim(), name);
}

async function applyCalendarPeriod(page, from, to = null) {
  const picker = await openPeriodPicker(page);
  await picker.locator(`[data-day="${from}"]`).click();
  if (to) await picker.locator(`[data-day="${to}"]`).click();
  await picker.getByRole('button', { name: /^(Применить|Apply)$/ }).click();
  await picker.waitFor({ state: 'hidden' });
  await page.waitForURL(
    (url) => url.searchParams.get('date') === from && url.searchParams.get('end') === to,
  );
}
async function openCalendarLesson(page, date, id) {
  await workspaceLink(page, '/calendar').click();
  await applyCalendarPeriod(page, date);
  // A lesson spanning midnight has a continuation link but only one start anchor.
  await page.locator(`a[id="event-${id}"][href="/lessons/${id}"]`).click();
  await page.waitForURL((url) => url.pathname === `/lessons/${id}`);
}
async function inspect(page, label, expectedSection = '/today') {
  await page.waitForFunction(() => {
    const root = document.documentElement;
    return (
      document.readyState === 'complete' &&
      !root.hasAttribute('data-theme-changing') &&
      getComputedStyle(root).getPropertyValue('--space-12').trim() !== ''
    );
  });
  const desktop = page.viewportSize().width >= 768;
  const navigation = page.locator(desktop ? teacherSidebar : teacherBottomNav);
  const duplicate = page.locator(desktop ? teacherBottomNav : teacherSidebar);
  const active = navigation.locator('[aria-current="page"]');
  await navigation.locator(`[aria-current="page"][href="${expectedSection}"]`).waitFor();
  await page.evaluate(() => document.fonts.ready);
  assert.equal(
    await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1),
    false,
    label + ': horizontal overflow',
  );
  assert.equal(await navigation.isVisible(), true, label + ': expected navigation');
  assert.equal(await duplicate.isVisible(), false, label + ': duplicate navigation');
  assert.equal(await active.count(), 1, label + ': active navigation');
  assert.equal(await active.getAttribute('href'), expectedSection);
  if (!desktop) {
    assert.equal(await navigation.locator('a').count(), 5);
    const { y, height } = await navigation.boundingBox();
    assert.ok(y + height <= page.viewportSize().height, label + ': navigation outside viewport');
    const targets = await navigation.locator('a').evaluateAll((links) =>
      links.map((link) => {
        const { width, height } = link.getBoundingClientRect();
        return { width, height };
      }),
    );
    assert.ok(
      targets.every(({ width, height }) => width >= 44 && height >= 44),
      label + ': undersized navigation target',
    );
  }
  await waitForStableAppearance(page);
  const axe = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'])
    .analyze();
  assert.deepEqual(
    axe.violations.map((v) => ({
      id: v.id,
      targets: v.nodes.map((n) => ({ target: n.target, reason: n.failureSummary })),
    })),
    [],
    label + ': axe',
  );
  await stableScreenshot(page, `${artifact}/${label}.png`);
  const screen = label.startsWith('lesson-edit')
    ? 'lesson-edit'
    : { '/today': 'today', '/people': 'group', '/calendar': 'lesson' }[expectedSection];
  if (screen) await captureAuthenticated(page, { suite: 'education-teacher', screen });
}
try {
  main = await session(seeded.accounts.teacher);
  const { page, api } = main;
  await observeAuthenticated(page);
  await page.getByText('Нет событий', { exact: true }).waitFor();
  assert.deepEqual(
    await page
      .locator('.edu-quick__action')
      .evaluateAll((links) => links.map((link) => link.getAttribute('href'))),
    [
      '/lessons/current',
      '/lessons/new',
      '/groups/new',
      '/students/new',
      '/materials/upload',
      '/messages/new',
    ],
  );
  assert.equal(await page.locator('.edu-attention').count(), 0);
  await api('/today/header', { organization: seeded.otherOrganizationId, status: 403 });
  const previousHeader = { 'X-Education-Organization': seeded.organizationId };
  assert.ok(seeded.organizationId);
  await api('/today/header', { scopeHeaders: previousHeader });
  await api('/today/header', {
    status: 400,
    conflict: true,
    scopeHeaders: { ...previousHeader, 'X-Platform-Organization': seeded.otherOrganizationId },
  });
  await api('/file-transfers', {
    method: 'POST',
    status: 400,
    conflict: true,
    body: { organizationId: seeded.otherOrganizationId },
  });
  report('real empty day, no fabricated next lesson/attention; organization scope denied');

  const moreLink = (path) => page.getByRole('main').locator(`a[href="${path}"]:visible`);
  await workspaceLink(page, '/more').click();
  await moreLink('/activities').waitFor();
  await moreLink('/homework').click();
  await openTableControls(page);
  await page.getByRole('link', { name: 'Создать задание', exact: true }).click();
  await page.waitForURL((url) => url.pathname === '/homework/new');
  await page.getByRole('main').getByRole('heading', { level: 1 }).waitFor();
  await workspaceLink(page, '/more').click();
  await moreLink('/assessments').click();
  await page.waitForURL((url) => url.pathname === '/assessments');
  await page.getByRole('main').getByRole('heading', { level: 1 }).waitFor();
  report('Homework creation and Assessments remain reachable via More without crowding Today');
  await today(page);

  await workspaceLink(page, '/people').click();
  const headerLink = (path) =>
    page.getByRole('link', { name: 'Назад', exact: true })
      .and(page.locator(`header a[data-page-back][href="${path}"]`));
  for (const [source, destination] of [
    ['/people', '/students/new'],
    ['/people?tab=groups', '/groups/new'],
  ]) {
    if (source.includes('?')) await page.locator('main nav a[href="/people?tab=groups"]').click();
    await page.waitForURL((url) => url.pathname + url.search === source);
    await openTableControls(page);
    await page.getByRole('main').locator(`.app-data-table a[href="${destination}"]`).click();
    await page.waitForURL((url) => url.pathname === destination);
    await page.getByRole('heading', { level: 1 }).waitFor();
    await headerLink(source).click();
    await page.waitForURL((url) => url.pathname + url.search === source);
    await workspaceLink(page, '/people').and(page.locator('[aria-current="page"]')).waitFor();
  }
  report(
    'Navigation: People list branches reach group and student forms; form header returns to the matching list and query',
  );
  await today(page);

  await page.locator('[data-action="createGroup"]').click();
  await page.waitForURL((url) => url.pathname === '/groups/new' && !url.search);
  await page.locator('#education-create-title').fill('Группа ВС 11:00');
  await page.locator('form button[type=submit]').click();
  await page.waitForURL(
    (url) =>
      url.pathname !== '/groups/new' &&
      (url.pathname === '/people' || /^\/groups\/[0-9a-f-]+$/.test(url.pathname)),
  );
  let group;
  await eventually(async () => {
    group = (await api('/groups')).items.find((item) => item.name === 'Группа ВС 11:00');
    return Boolean(group);
  }, 'Group was not found in /groups list');
  assert.ok(group);
  // Prepare the larger roster before the actual enrollment through the browser.
  for (const candidate of seeded.candidates.slice(1))
    await api('/students', {
      method: 'POST',
      body: { groupId: group.id, personId: candidate.id },
      status: 201,
    });
  await page.getByRole('link', { name: 'Добавить ученика', exact: true }).click();
  await page.waitForURL((url) => url.pathname.includes('/students/new'));
  const newMode = /^(Новый ученик|New student)$/;
  const existingMode = /^(Выбрать существующего|Choose existing)$/;
  const familyName = { name: /^(Фамилия|Family name)$/ };
  await page.getByRole('tab', { name: newMode, selected: true }).waitFor();
  await page.getByRole('tabpanel', { name: newMode }).getByRole('textbox', familyName).waitFor();
  const existingTab = page.getByRole('tab', { name: existingMode });
  await existingTab.click();
  await page.getByRole('tab', { name: existingMode, selected: true }).waitFor();
  await page
    .getByRole('tabpanel', { name: existingMode })
    .getByRole('button', {
      name: /^(Выберите участника организации|Choose an organization member)/,
    })
    .waitFor();
  assert.equal(await page.getByRole('textbox', familyName).count(), 0);
  await selectDropdown(page, 'education-create-person', seeded.candidates[0].id);
  await page.locator('form button[type=submit]').click();
  await page.waitForURL((url) => url.pathname === '/people' || url.pathname.startsWith('/groups/'));
  assert.equal((await api('/groups')).items.find((item) => item.id === group.id).studentCount, 12);
  assert.ok(
    (await api(`/groups/${group.id}/students`)).items.some(
      (item) => item.personId === seeded.candidates[0].id,
    ),
  );
  const roster = (await api('/students')).items;
  await workspaceLink(page, '/people').click();
  await page.getByRole('link', { name: 'Группы', exact: true }).click();
  await clickTableRowLink(page.locator(`main a[href="/groups/${group.id}"]`));
  await page.waitForURL((url) => url.pathname === `/groups/${group.id}`);
  await page.locator('[data-student-id]').first().waitFor();
  assert.equal(await page.locator('[data-student-id]').count(), 12);
  assert.equal((await api(`/groups/${group.id}/students`)).items.length, 12);
  await page.getByRole('button', { name: 'Действия с группой', exact: true }).click();
  await page.locator('[data-menu-id="rename"]').click();
  await page.locator('#education-group-name').fill('Группа ВС 12:00');
  await page.locator('#education-group-name').press('Enter');
  await eventually(
    async () =>
      (await api('/groups')).items.find((item) => item.id === group.id)?.name === 'Группа ВС 12:00',
    'group rename was not persisted',
  );
  await page.locator('#education-group-name').waitFor({ state: 'detached' });
  await page.getByRole('heading', { level: 1, name: 'Группа ВС 12:00', exact: true }).waitFor();
  await inspect(page, 'group-roster-ru-light', '/people');
  report(
    'group roster view and rename persist real scoped records; 12 Core roster members remain unique',
  );

  await page.getByText('Назначения', { exact: true }).click();
  const teacherChoice = page.locator(`#teacher-${seeded.accounts.colleague.id}`);
  const teacherForm = page.locator('form').filter({ has: teacherChoice });
  const saveTeachers = () =>
    teacherForm.getByRole('button', { name: 'Сохранить', exact: true }).click();
  const hasColleague = async () =>
    (await api(`/groups/${group.id}/teachers`)).items.some(
      (item) => item.accountId === seeded.accounts.colleague.id && item.assigned,
    );
  await teacherChoice.check();
  await saveTeachers();
  await eventually(hasColleague, 'Teacher delegation did not persist');
  const delegated = await session(seeded.accounts.colleague);
  assert.equal((await delegated.api(`/groups/${group.id}`)).id, group.id);
  await teacherChoice.uncheck();
  await saveTeachers();
  await eventually(async () => !(await hasColleague()), 'Teacher delegation was not revoked');
  await delegated.api(`/groups/${group.id}`, { status: 404 });
  report(
    'group owner delegates and revokes access through the teacher panel; colleague scope follows the saved assignment',
  );

  await page
    .getByRole('main')
    .getByRole('link', { name: 'Программы', exact: true })
    .click();
  await page.waitForURL((url) => url.pathname === '/programs');
  await page.getByRole('heading', { name: 'Программы', exact: true }).waitFor();
  await openTableControls(page);
  await page.getByRole('button', { name: 'Создать программу', exact: true }).click();
  await page.locator('#program-name').fill('Программа занятия');
  await page
    .getByRole('dialog', { name: 'Создать программу', exact: true })
    .getByRole('button', { name: 'Сохранить', exact: true })
    .click();
  await page.waitForURL((url) => /^\/programs\/[a-f0-9-]+$/.test(url.pathname));
  const programId = new URL(page.url()).pathname.split('/').at(-1);
  await page.locator('#new-module-name').fill('Практические занятия');
  await page.getByRole('button', { name: 'Добавить модуль', exact: true }).click();
  const newTopic = page.locator('input[id^="new-lesson-"]');
  await newTopic.fill('Первый урок программы');
  await page.getByRole('button', { name: 'Добавить урок', exact: true }).click();
  await page.getByText('1. Первый урок программы', { exact: true }).waitFor();
  await newTopic.fill('Второй урок программы');
  await page.getByRole('button', { name: 'Добавить урок', exact: true }).click();
  await page.getByText('2. Второй урок программы', { exact: true }).waitFor();
  const program = await api(`/programs/${programId}`);
  const [firstTopic, secondTopic] = program.modules[0].lessons;
  assert.equal(firstTopic.title, 'Первый урок программы');
  assert.equal(secondTopic.title, 'Второй урок программы');
  await page.goBack();
  await page.waitForURL((url) => url.pathname === '/programs');
  await page.goBack();
  await page.waitForURL((url) => url.pathname === `/groups/${group.id}`);
  const assignments = page.getByText('Назначения', { exact: true });
  if (!(await page.locator('#group-program').isVisible())) await assignments.click();
  await selectDropdown(page, 'group-program', programId);
  await page.getByRole('button', { name: 'Назначить программу', exact: true }).click();
  await eventually(
    async () =>
      (await api(`/groups/${group.id}/programs`)).items.some(
        (item) => item.programId === programId,
      ),
    'Group program assignment did not persist',
  );
  report('Group program creation, lesson ordering and assignment persist through the catalog');

  await today(page);
  await page.locator('[data-action="createLesson"]').click();
  const header = await api('/today/header');
  const start = new Date(Date.parse(header.now) + 80 * 60000);
  const end = new Date(start.getTime() + 150 * 60000);
  await page.locator('#education-create-title').fill('Python + Ai помощник');
  await selectDropdown(page, 'education-create-group', group.id);
  await selectDropdown(page, 'education-curriculum-lesson', firstTopic.id);
  await page.locator('#education-starts-at').fill(wall(start, header.timezone));
  await page.locator('#education-starts-at').press('Tab');
  await page.locator('#education-ends-at').fill(wall(end, header.timezone));
  await page.locator('#education-ends-at').press('Tab');
  await page.locator('#education-location').fill('Каб. 1');
  await page.locator('form button[type=submit]').click();
  await page.waitForURL((url) => /^\/lessons\/[a-f0-9-]+$/.test(url.pathname));
  const lessonId = page.url().split('/').at(-1);
  const created = await api(`/lessons/${lessonId}`);
  assert.equal(created.studentCount, 12);
  assert.equal(created.curriculumLessonId, firstTopic.id);
  await page.getByRole('button', { name: /^Действия для / }).click();
  const lessonHomework = page.getByRole('menuitem', { name: 'Создать ДЗ', exact: true });
  const homeworkLink = new URL(await lessonHomework.getAttribute('href'), page.url());
  assert.equal(homeworkLink.searchParams.get('lessonId'), lessonId);
  assert.equal(homeworkLink.searchParams.get('groupId'), created.groupId);
  await lessonHomework.click();
  await page.waitForURL((url) => url.pathname === '/homework/new');
  const draftTitle = page.locator('#homework-title');
  await eventually(
    async () => (await draftTitle.inputValue()) === created.title,
    'Missing lesson title',
  );
  assert.ok(
    await draftTitle.evaluate((input) => document.activeElement === input),
    'Focus must stay in the title',
  );
  await page.locator('#homework-lesson-date').waitFor();
  await draftTitle.fill('Практика по теме урока');
  await page.locator('#homework-instructions').fill('Отправьте решение задачи.');
  const [savedDraft] = await Promise.all([
    page.waitForResponse(
      (response) =>
        response.request().method() === 'POST' &&
        new URL(response.url()).pathname === '/api/education/homework',
    ),
    page.locator('form button[type=submit]').click(),
  ]);
  assert.ok(savedDraft.ok(), 'Could not save homework for the selected lesson');
  const draftId = (await savedDraft.json()).data.assignment.id;
  await page.waitForURL((url) => url.pathname === `/homework/${draftId}`);
  const { assignment } = await api(`/homework/${draftId}`);
  assert.equal(assignment.status, 'DRAFT');
  assert.equal(assignment.title, 'Практика по теме урока');
  assert.equal(assignment.groupId, created.groupId);
  assert.equal(assignment.lessonId, lessonId);
  await page.goBack();
  await page.waitForURL((url) => url.pathname === `/lessons/${lessonId}`);
  report(
    'Lesson menu opens a focused homework form and preserves the verified group and lesson on save',
  );
  await page.getByRole('main').getByRole('link', { name: 'Материалы', exact: true }).click();
  await page.getByRole('link', { name: 'Загрузить', exact: true }).click();
  const bytes = Buffer.from(
    'A real Education material uploaded through the browser.\n' +
      'Education material line.\n'.repeat(140000),
    'utf8',
  );
  await page
    .locator('form input[type="file"]')
    .setInputFiles({ name: 'lesson-material.txt', mimeType: 'text/plain', buffer: bytes });
  const [completedUpload] = await Promise.all([
    page.waitForResponse(
      (response) =>
        response.request().method() === 'POST' &&
        /^\/api\/education\/file-transfers\/[^/]+\/complete$/.test(
          new URL(response.url()).pathname,
        ),
    ),
    page.locator('form button[type=submit]').click(),
  ]);
  assert.equal(completedUpload.status(), 200, 'Core did not confirm the lesson material upload');
  assert.equal((await completedUpload.json()).data.status, 'confirmed');
  await page.waitForURL((url) => url.pathname === `/lessons/${lessonId}/materials`);
  await page.getByRole('button', { name: 'Действия для lesson-material.txt', exact: true }).click();
  const downloadMaterial = page.getByRole('menuitem', { name: 'Скачать', exact: true });
  await downloadMaterial.waitFor();
  const [download] = await Promise.all([page.waitForEvent('download'), downloadMaterial.click()]);
  await download.saveAs(`${artifact}/lesson-material.txt`);
  assert.deepEqual(readFileSync(`${artifact}/lesson-material.txt`), bytes);
  report(
    'lesson form, real participant snapshot, signed upload and completed browser download with matching bytes',
  );

  await page.getByRole('navigation', { name: 'Открыть занятие', exact: true })
    .getByRole('link', { name: 'Занятие', exact: true }).click();
  await page.waitForURL((url) => url.pathname === `/lessons/${lessonId}`);
  await page.getByRole('button', { name: /^Действия для / }).click();
  const editLesson = page.getByRole('menuitem', { name: 'Изменить урок', exact: true });
  assert.equal(await editLesson.getAttribute('href'), `/lessons/${lessonId}/edit`);
  await editLesson.click();
  await inspect(page, 'lesson-edit-ru-light', '/calendar');
  const rescheduledStart = new Date(Date.parse(header.now));
  await page.locator('#education-edit-starts-at').fill(wall(rescheduledStart, header.timezone));
  await page.locator('#education-edit-starts-at').press('Tab');
  await page
    .locator('#education-edit-ends-at')
    .fill(wall(new Date(rescheduledStart.getTime() + 30 * 60000), header.timezone));
  await page.locator('#education-edit-ends-at').press('Tab');
  await page.locator('#education-edit-location').fill('Каб. 2');
  await selectDropdown(page, 'education-edit-curriculum-lesson', secondTopic.id);
  await page.locator('form button[type=submit]').click();
  await page.waitForURL((url) => new RegExp(`^/lessons/${lessonId}$`).test(url.pathname));
  const moved = await api(`/lessons/${lessonId}`);
  assert.equal(moved.location, 'Каб. 2');
  assert.equal(moved.curriculumLessonId, secondTopic.id);
  assert.ok(Date.parse(moved.startsAt) <= Date.parse(header.now));
  await openCalendarLesson(page, header.date, lessonId);
  await page.getByRole('link', { name: 'Список', exact: true }).click();
  await selectDropdown(page, `education-attendance-${roster[0].id}`, 'present');
  await eventually(
    async () =>
      (await api(`/lessons/${lessonId}/participants`)).items.find(
        (item) => item.id === roster[0].id,
      )?.status === 'present',
    'attendance was not persisted',
  );
  await page.getByRole('navigation', { name: 'Открыть занятие', exact: true })
    .getByRole('link', { name: 'Занятие', exact: true }).click();
  await page.waitForURL((url) => url.pathname === `/lessons/${lessonId}`);
  await page.getByRole('button', { name: 'Завершить занятие', exact: true }).click();
  await page
    .getByRole('dialog')
    .getByRole('button', { name: 'Завершить занятие', exact: true })
    .click();
  await page.getByText('Завершено', { exact: true }).waitFor();
  const completed = await api(`/lessons/${lessonId}`);
  assert.equal(completed.status, 'completed');
  assert.ok(completed.completedAt);
  assert.equal(completed.curriculumLessonId, secondTopic.id);
  report(
    'Program, module, two topics, group assignment and scheduled lesson re-link persisted through completion.',
  );
  const history = await api(`/lessons/${lessonId}/participants`);
  assert.equal(history.items.find((item) => item.id === roster[0].id)?.status, 'present');
  assert.equal((await api(`/lessons/${lessonId}/materials`)).items[0].name, 'lesson-material.txt');
  await openCalendarLesson(page, header.date, lessonId);
  await page.getByText('Завершено', { exact: true }).waitFor();
  await page.getByRole('main').getByRole('link', { name: 'Материалы', exact: true }).click();
  await page.getByText('lesson-material.txt', { exact: true }).waitFor();
  await inspect(page, 'lesson-history-ru-light', '/calendar');
  assert.equal((await api(`/lessons/${lessonId}`)).title, 'Python + Ai помощник');
  report(
    'lesson rescheduled through the edit form, updated calendar opened, attendance persisted, completion kept materials and survived reload',
  );

  await today(page);
  await page.locator('[data-action="currentLesson"]').click();
  await page.getByText('Нет занятия', { exact: true }).waitFor();
  await today(page);
  await page.locator('[data-action="uploadMaterials"]').click();
  await page.locator('form input[type="file"]').waitFor({ state: 'attached' });
  await workspaceLink(page, '/calendar').click();
  await page.getByRole('link', { name: 'Событие', exact: true }).click();
  await page.locator('#education-create-title').fill('Созвон с родителями');
  // Keep timeline fixtures on the selected civil date, including runs near midnight.
  const meetingStart = localNoon(header.date, header.timezone);
  const meetingEnd = new Date(meetingStart.getTime() + 30 * 60000);
  await page.locator('#education-starts-at').fill(wall(meetingStart, header.timezone));
  await page.locator('#education-starts-at').press('Tab');
  await page.locator('#education-ends-at').fill(wall(meetingEnd, header.timezone));
  await page.locator('#education-ends-at').press('Tab');
  await page.locator('form button[type=submit]').click();
  await page.waitForURL((url) => url.pathname === '/calendar');
  await api('/events', {
    method: 'POST',
    status: 201,
    body: {
      title: 'Илья Гилёв',
      kind: 'birthday',
      startsAt: new Date(meetingStart.getTime() + 10 * 60000).toISOString(),
      endsAt: new Date(meetingEnd.getTime() + 10 * 60000).toISOString(),
      location: 'День рождения',
    },
  });
  const secondStart = new Date(meetingStart.getTime() - 20 * 60000);
  const secondLesson = await api('/lessons', {
    method: 'POST',
    status: 201,
    body: {
      title: 'Python + Ai помощник',
      groupId: group.id,
      startsAt: secondStart.toISOString(),
      endsAt: new Date(secondStart.getTime() + 10 * 60000).toISOString(),
      location: 'Каб. 1',
    },
  });
  const yesterdayLessons = [];
  const yesterday = wall(new Date(meetingStart.getTime() - 86400000), header.timezone).slice(0, 10);
  const yesterdayNoon = localNoon(yesterday, header.timezone).getTime();
  for (let index = 0; index < 2; index++) {
    const at = new Date(yesterdayNoon + index * 3600000);
    const lesson = await api('/lessons', {
      method: 'POST',
      status: 201,
      body: {
        groupId: group.id,
        title: 'Вчерашнее занятие ' + (index + 1),
        startsAt: at.toISOString(),
        endsAt: new Date(at.getTime() + 30 * 60000).toISOString(),
        location: 'Каб. 1',
      },
    });
    yesterdayLessons.push(lesson.id);
    for (const student of roster.slice(0, 3))
      await api(`/lessons/${lesson.id}/participants/${student.id}`, {
        method: 'PUT',
        body: { status: 'absent' },
      });
  }
  const timeline = await api(`/timeline?date=${header.date}`);
  assert.equal(timeline.items.length, 4);
  assert.deepEqual(
    timeline.items.map((item) => item.startsAt),
    timeline.items.map((item) => item.startsAt).sort(),
  );
  assert.equal((await api('/attention')).items.length, 2);
  const calendarViewport = page.viewportSize();
  await selectCalendarTab(page, 'Месяц');
  await page.locator(`.app-calendar-month [data-day="${header.date}"]`).click();
  await page.locator('.app-calendar-agenda__title', { hasText: 'Созвон с родителями' }).waitFor();
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.locator('.app-calendar-month').waitFor();
  assert.ok(
    (await page.locator('.app-calendar-month__count').count()) > 0,
    'month view lost scheduled days',
  );
  await page.setViewportSize(calendarViewport);
  await selectCalendarTab(page, 'Список');
  await page.locator('.app-calendar-agenda__title', { hasText: 'Созвон с родителями' }).waitFor();
  await selectCalendarFilter(page, 'event', /^События/);
  await page.locator('.app-calendar-agenda__title', { hasText: 'Созвон с родителями' }).waitFor();
  assert.equal(
    await page.locator('.app-calendar-agenda__title', { hasText: 'Python + Ai помощник' }).count(),
    0,
  );
  await selectCalendarFilter(page, 'lesson', /^Занятия/);
  await page
    .locator('.app-calendar-agenda__title', { hasText: 'Python + Ai помощник' })
    .first()
    .waitFor();
  assert.equal(
    await page.locator('.app-calendar-agenda__title', { hasText: 'Созвон с родителями' }).count(),
    0,
  );
  await selectCalendarFilter(page, 'all', /^Все/);
  await page.locator('.app-calendar-agenda__title', { hasText: 'Созвон с родителями' }).waitFor();
  await page
    .locator('.app-calendar-agenda__title', { hasText: 'Python + Ai помощник' })
    .first()
    .waitFor();
  const rangeEnd = new Date(Date.parse(header.date) + 86400000).toISOString().slice(0, 10);
  await applyCalendarPeriod(page, header.date, rangeEnd);
  await page.locator('.app-calendar-agenda__title', { hasText: 'Созвон с родителями' }).waitFor();
  await page.reload({ waitUntil: 'domcontentloaded' });
  await page.waitForURL(
    (url) =>
      url.pathname === '/calendar' &&
      url.searchParams.get('date') === header.date &&
      url.searchParams.get('end') === rangeEnd,
  );
  await page.locator('.app-calendar-agenda__title', { hasText: 'Созвон с родителями' }).waitFor();
  await applyCalendarPeriod(page, header.date);
  await applyCalendarPeriod(page, header.date);
  report(
    'calendar month, agenda, real category filters, date range and repeated day selection survived reload',
  );
  await page.getByRole('button', { name: 'Добавить заметку', exact: true }).click();
  const note = page.getByRole('dialog', { name: 'Добавить заметку' });
  await note.getByRole('textbox').first().fill('План занятия');
  await note.locator('textarea').fill('Подготовить материалы');
  await note.locator('button[type="submit"]').click();
  await note.waitFor({ state: 'hidden' });
  await selectCalendarFilter(page, 'note', /^Заметки/);
  const title = page.locator('.app-calendar-agenda__title', { hasText: 'План занятия' });
  await title.click();
  const detail = page.getByRole('dialog', { name: 'План занятия' });
  await detail.getByText('Подготовить материалы').waitFor();
  await page.keyboard.press('Escape');
  await detail.waitFor({ state: 'hidden' });
  await page.reload({ waitUntil: 'domcontentloaded' });
  await title.waitFor();
  await today(page);
  await page.locator('.edu-attention__item').first().waitFor();
  report('calendar form and real timeline sort; attention derives from persisted absence records');

  await api(`/lessons/${secondLesson.id}/cancel`, { method: 'POST' });
  for (const id of yesterdayLessons) await api(`/lessons/${id}/complete`, { method: 'POST' });
  await workspaceLink(page, '/people').click();
  await page.getByRole('link', { name: 'Группы', exact: true }).click();
  await clickTableRowLink(page.locator(`main a[href="/groups/${group.id}"]`));
  await page.waitForURL((url) => url.pathname === `/groups/${group.id}`);
  await page.getByRole('link', { name: 'Журнал', exact: true }).click();
  await page.getByRole('heading', { name: 'Python + Ai помощник', exact: true }).first().waitFor();
  await page.getByRole('link', { name: 'Состав', exact: true }).click();
  await page.waitForURL((url) => url.pathname === `/groups/${group.id}`);
  report('completed lesson is visible through the group journal');
  await page.getByRole('button', { name: 'Действия с группой', exact: true }).click();
  await page.getByRole('menuitem', { name: 'Архивировать группу', exact: true }).click();
  const [archiveResponse] = await Promise.all([
    page.waitForResponse(
      (response) =>
        new URL(response.url()).pathname === `/api/education/groups/${group.id}/archive` &&
        response.request().method() === 'POST',
    ),
    page
      .getByRole('dialog')
      .getByRole('button', { name: 'Архивировать группу', exact: true })
      .click(),
  ]);
  assert.ok(archiveResponse.ok(), 'The group archive request failed.');
  await page
    .getByRole('main')
    .locator('.app-badge')
    .filter({ hasText: /^Архив$/ })
    .waitFor();
  const archivedGroup = (await api('/groups')).items.find((item) => item.id === group.id);
  assert.ok(archivedGroup.archivedAt);
  assert.equal((await api(`/groups/${group.id}/students`)).items.length, 12);
  assert.equal((await api(`/lessons/${lessonId}`)).status, 'completed');
  assert.equal(
    (await api(`/lessons/${lessonId}/participants`)).items.find((item) => item.id === roster[0].id)
      ?.status,
    'present',
  );
  const restarted = await session(seeded.accounts.teacher);
  await openCalendarLesson(restarted.page, header.date, lessonId);
  await restarted.page.getByText('Завершено', { exact: true }).waitFor();
  assert.equal((await restarted.api(`/lessons/${lessonId}`)).status, 'completed');
  assert.equal(
    (await restarted.api(`/lessons/${lessonId}/materials`)).items[0].name,
    'lesson-material.txt',
  );
  report(
    'archived group keeps roster, completed lesson, attendance and materials intact after a fresh login',
  );

  await today(page);
  await page.locator('[data-action="writeMessage"]').click();
  await page.locator(`#chat-contact-${seeded.accounts.colleague.personId}`).check();
  assert.equal(
    await page.locator('#uchat-new-title').count(),
    0,
    'Direct conversations use the peer name',
  );
  await page
    .getByRole('dialog')
    .getByText(/Выберите собеседника|Choose a person/i)
    .waitFor();
  await page.locator('#uchat-new-body').fill('Встречаемся после занятия.');
  await page
    .getByRole('dialog')
    .getByRole('button', {
      name: /\u0441\u043e\u0437\u0434\u0430\u0442\u044c \u0447\u0430\u0442|create chat/i,
    })
    .click();
  await page.waitForURL((url) => /^\/messages\/[a-f0-9-]+$/.test(url.pathname));
  const threadPath = new URL(page.url()).pathname;
  const threadId = threadPath.split('/').at(-1);
  const openingMessage = 'Встречаемся после занятия.';
  const reply = 'Да, спасибо.';
  const messages = (target) => target.locator('.uchat__messages');
  await messages(page).getByText(openingMessage, { exact: true }).waitFor();
  const colleague = await session(seeded.accounts.colleague);
  await colleague.page.locator('.edu-greeting').waitFor();
  assert.equal((await colleague.api('/today/header')).unreadCount, 1);
  await workspaceLink(colleague.page, '/messages').click();
  await colleague.page
    .locator('.uchat__rooms')
    .getByRole('button')
    .filter({ hasText: openingMessage })
    .click();
  await colleague.page.waitForURL((url) => url.pathname === threadPath);
  await messages(colleague.page).getByText(openingMessage, { exact: true }).waitFor();
  const composer = colleague.page.locator('.uchat__composer');
  await composer.getByRole('textbox').fill(reply);
  const [sent] = await Promise.all([
    colleague.page.waitForResponse(
      (response) =>
        new URL(response.url()).pathname === `/api/chat/rooms/${threadId}/messages` &&
        response.request().method() === 'POST',
    ),
    composer.getByRole('button', { name: 'Отправить', exact: true }).click({ timeout: 5000 }),
  ]);
  assert.ok(sent.ok(), 'The chat reply was not accepted.');
  const { data: savedReply } = await sent.json();
  assert.equal(savedReply.body, reply, 'The server returned the saved reply text.');
  assert.match(savedReply.id, /^[a-f0-9-]+$/);
  await messages(colleague.page)
    .locator(`[data-message-id="${savedReply.id}"]`)
    .getByText(reply, { exact: true })
    .waitFor();
  const outsider = await session(seeded.accounts.outsider);
  await outsider.page.locator('.edu-greeting').waitFor();
  await outsider.api(`/chat/rooms/${threadId}/messages`, {
    organization: seeded.organizationId,
    status: 403,
  });
  await colleague.api(`/lessons/${lessonId}`, { status: 404 });
  await colleague.api(`/groups/${group.id}`, { status: 404 });
  await colleague.api(`/groups/${group.id}/students`, { status: 404 });
  await colleague.api(`/groups/${group.id}/archive`, { method: 'POST', status: 404 });
  await colleague.api(`/groups/${group.id}`, {
    method: 'PUT',
    body: { name: 'Hijacked' },
    status: 404,
  });
  const memberOnly = await session(seeded.accounts.memberOnly);
  await memberOnly.page.getByText('Нет организаций', { exact: true }).waitFor();
  await memberOnly.api('/today/header', { status: 403 });
  report(
    'two real Core users exchange messages; own inbox badge, organization/member isolation and no implicit teacher role',
  );

  const returnTo = new URL(page.url()).pathname;
  await page.locator('[data-shell-profile]').click();
  await page.getByRole('menuitem', { name: 'Безопасность', exact: true }).click();
  const confirmation = page.getByRole('dialog', { name: 'Подтвердите личность', exact: true });
  await confirmation.locator('#core-security-confirm-password').waitFor();
  await page.keyboard.press('Escape');
  await page.waitForURL((url) => url.pathname === returnTo);
  await confirmation.waitFor({ state: 'hidden' });
  report('Teacher can reach Core security and dismiss the password gate back to Education');
  await openTeacherProfile(page);
  const avatarData = readFileSync(new URL('../design/мобайл.svg', import.meta.url), 'utf8').match(
    /data:image\/png;base64,([A-Za-z0-9+/=\s]+)/,
  )?.[1];
  assert.ok(avatarData, 'Canonical profile image is missing.');
  const profileForm = page.locator('form').filter({ has: page.locator('#education-display-name') });
  await profileForm.locator('input[type="file"]').setInputFiles({
    name: 'profile.png',
    mimeType: 'image/png',
    buffer: Buffer.from(avatarData, 'base64'),
  });
  await profileForm.locator('#education-display-name').fill('Юрий');
  await profileForm.locator('button[type=submit]').click();
  await profileForm.locator('.app-avatar img').waitFor();
  assert.ok((await api('/today/header')).avatarFileId, 'Profile avatar was not persisted.');
  report('profile alias and actual private avatar upload persist through the real API');
  await today(page);
  await page.evaluate(() => localStorage.removeItem('platform.locale'));
  await page.reload({ waitUntil: 'domcontentloaded' });
  await page.locator('.edu-quick').waitFor();
  for (const language of ['ru-RU', 'en-US']) {
    await openTeacherProfile(page);
    const preferences = page.locator('form').filter({ has: page.locator('#education-language') });
    const submitPreferences = preferences.locator('button[type=submit]');
    const savedPreferences = preferences.getByRole('status').filter({
      hasText: /^(Изменения сохранены\.|Changes saved\.)$/,
    });
    await selectDropdown(page, 'education-language', language);
    if (!(await submitPreferences.isEnabled())) {
      await selectDropdown(page, 'education-language', 'default');
      await submitPreferences.click();
      await savedPreferences.waitFor();
      await selectDropdown(page, 'education-language', language);
    }
    await submitPreferences.click();
    await savedPreferences.waitFor();
    await page.waitForFunction(
      (expected) => document.documentElement.lang === expected,
      language.slice(0, 2),
    );
    for (const theme of ['light', 'dark']) {
      const label =
        language === 'ru-RU'
          ? theme === 'light'
            ? 'Светлая'
            : 'Тёмная'
          : theme === 'light'
            ? 'Light'
            : 'Dark';
      await page.getByRole('radio', { name: label, exact: true }).check();
      await page.waitForFunction(
        (expected) => document.documentElement.dataset.theme === expected,
        theme,
      );
      await today(page);
      for (const width of [393, 1440]) {
        await page.setViewportSize({ width, height: width === 393 ? 852 : 1000 });
        await inspect(page, `${language}-${theme}-${width}`);
      }
      if (language === 'en-US' && theme === 'dark') {
        await page.setViewportSize({ width: 393, height: 852 });
        await page.locator('.app-layout--mobile').waitFor();
        await workspaceLink(page, '/people').click();
        await page.getByRole('link', { name: 'Groups', exact: true }).click();
        const groupLink = page.locator('main a[href="/groups/' + group.id + '"]');
        await clickTableRowLink(groupLink);
        await page
          .getByRole('heading', { level: 1, name: archivedGroup.name, exact: true })
          .waitFor();
        await page.locator('[data-student-id]').first().waitFor();
        await inspect(page, 'en-dark-group-393', '/people');
        await page.setViewportSize({ width: 1440, height: 1000 });
        await inspect(page, 'en-dark-group-1440', '/people');
        await openCalendarLesson(page, header.date, lessonId);
        await page.getByText('Completed', { exact: true }).waitFor();
        await page.setViewportSize({ width: 393, height: 852 });
        await inspect(page, 'en-dark-lesson-393', '/calendar');
        await page.setViewportSize({ width: 1440, height: 1000 });
        await inspect(page, 'en-dark-lesson-1440', '/calendar');
        await today(page);
      }
      await openTeacherProfile(page);
    }
  }
  await main.storage();
  await colleague.storage();
  assert.equal(
    requests.some((url) => /fonts\.(googleapis|gstatic)\.com/.test(url)),
    false,
  );
  fixture('disable');
  moduleDisabled = true;
  await api('/today/header', { status: 404 });
  fixture('enable');
  moduleDisabled = false;
  assert.deepEqual(errors, []);
  writeFileSync(
    `${artifact}/results.json`,
    JSON.stringify(
      {
        passed: true,
        realBackend: true,
        states,
        materialSha256: createHash('sha256').update(bytes).digest('hex'),
        baselineViewport: '393x852',
      },
      null,
      2,
    ),
  );
  console.log(JSON.stringify({ passed: true, realBackend: true, states }));
} catch (error) {
  scenarioFailed = true;
  for (const [index, context] of contexts.entries()) {
    const page = context.pages()[0];
    if (page && !page.isClosed())
      await stableScreenshot(page, `${artifact}/failure-${index}.png`).catch(() => undefined);
  }
  console.error('Education E2E failed; private fixture and auth output suppressed.');
  throw error;
} finally {
  let cleanupError;
  try {
    if (moduleDisabled) fixture('enable');
  } catch (error) {
    cleanupError = error;
  }
  try {
    await browser.close();
  } catch (error) {
    cleanupError ??= error;
  }
  if (cleanupError !== undefined) {
    if (!scenarioFailed) throw cleanupError;
    console.error('Education cleanup failed after the scenario error.');
  }
}
