// Read-only UI regression with HTTP fixtures; this does not test server authorization.
import assert from 'node:assert/strict';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import AxeBuilder from '@axe-core/playwright';
import { featureFlagsFixture, shellAction, launchBrowser, navigateClientSide, waitForStableAppearance, workspaceFixture } from './e2e-support.mjs';

let workspace = workspaceFixture(['workspace', 'chat', 'notifications']);

const artifacts = process.env.PLATFORM_VERIFY_OUTPUT ?? 'screenshots';
const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
mkdirSync(artifacts, { recursive: true });
const browser = await launchBrowser();
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await context.addInitScript(() => {
  localStorage.setItem('platform.locale', 'en');
  localStorage.setItem('platform.theme', 'dark');
});
const page = await context.newPage();
const errors = [];
const states = [];
page.on('pageerror', error => errors.push(error.message));
page.on('console', message => {
  if (message.type() === 'warning' && message.text().includes('[intlify]') && message.text().includes('dataTable.moreControls')) {
    errors.push(message.text());
  }
});

let holdRefresh = false;
let releaseRefresh;
let mfaAttempts = 0;
const diagnosticApiCalls = [];
const healthRequests = [];
const diskRequests = [];
const commercialSessionRequests = [];
const organizationRequests = [];
let organizationCount = 100;
const organizationRows = Array.from({ length: 100 }, (_, index) => ({
  id: `organization-${index + 1}`,
  code: `fixture.${String(index + 1).padStart(3, '0')}`,
  name: `Organization ${String(100 - index).padStart(3, '0')}`,
  createdAt: new Date(Date.UTC(2026, 0, index + 1)).toISOString(),
}));
const role = {
  id: 'role-a', code: 'core.admin', name: 'Administrator', isSystem: true, isProtected: true,
  description: null, createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z',
};
const persons = [
  { id: 'person-a', displayName: 'Fixture Person A', givenName: 'Fixture', familyName: 'Person' },
  { id: '01900000-0000-7000-8000-000000001002', displayName: 'Fixture Person B', givenName: 'Second', familyName: 'Person' },
];
const noticePath = '/api/core/persons/' + persons[1].id + '/collection-notices';
const notice = {
  id: '01900000-0000-7000-8000-000000001003', version: 'v1', sha256: 'a'.repeat(64),
  purpose: 'fixture', source: 'administrator', basis: 'test',
  text: 'Synthetic notice for offline delivery.', collectedAt: '2026-12-01T12:00:00Z',
};
let noticeDeliveries = 0;
const accounts = Array.from({ length: 60 }, (_, index) => ({
  id: `01900000-0000-7000-8000-${String(index + 1).padStart(12, '0')}`,
  label: `Fixture Account ${String(index + 1).padStart(2, '0')}`,
  accountType: index === 59 ? 'service' : 'human',
  status: 'active',
}));
const machineCredential = {
  id: '01900000-0000-7000-8000-000000000091',
  credentialId: '01900000-0000-7000-8000-000000000092',
  accountId: accounts[59].id,
  scopes: ['usage.report'],
  status: 'active',
  createdAt: '2026-01-01T00:00:00Z',
  expiresAt: null,
  lastUsedAt: null,
  rotatedAt: null,
  revokedAt: null,
};
const fixtureSecret = 'fixture-only-service-secret';
const credentialPath = `/api/core/accounts/${accounts[59].id}/service-credentials`;
const credentialActions = [];
const bulkRequests = [];
let savedBulkPolicy = {};
await context.route('**/health/**', async (route) => {
  const path = new URL(route.request().url()).pathname;
  healthRequests.push({ path, headers: await route.request().allHeaders() });
  if (path === '/health/live') return route.fulfill({ json: { status: 'ok' } });
  if (path === '/health/ready') return route.fulfill({ status: 503, json: { status: 'error' } });
  return route.fulfill({ contentType: 'text/html', body: '<html></html>' });
});
const workspacePreferences = new Map();
await context.route('**/api/**', async route => {
  const path = new URL(route.request().url()).pathname;
  // Vite module URLs also contain /api/; only intercept actual API requests.
  if (!path.startsWith('/api/')) return route.continue();
  if (path === '/api/control/me') {
    commercialSessionRequests.push(path);
    return route.fulfill({ status: 401, json: { error: { code: 'authentication_required' } } });
  }
  const requestParams = new URL(route.request().url()).searchParams;
  const dashboardCounts = requestParams.get('limit') === '100';
  let data = { items: [], pagination: { total: 0, limit: 25, offset: 0 } };
  if (path === '/api/auth/login') {
    data = { status: 'mfa_required', challengeToken: 'fixture-challenge' };
  } else if (path === '/api/auth/mfa/verify') {
    const request = route.request().postDataJSON();
    assert.equal(request.challengeToken, 'fixture-challenge');
    assert.equal(request.recoveryCode, null);
    if (++mfaAttempts === 1) {
      assert.equal(request.totpCode, '000000');
      return route.fulfill({ status: 422, json: { error: { code: 'mfa_code_invalid' } } });
    }
    assert.equal(request.totpCode, '123456');
    data = {
      status: 'authenticated', accessToken: 'fixture-access', refreshToken: 'fixture-refresh',
      accessExpiresAt: '2099-01-01T00:00:00Z', sessionExpiresAt: '2099-01-01T00:00:00Z',
      sessionId: 'session-a',
    };
  } else if (path === '/api/auth/me') {
    data = {
      account: { id: 'account-a', personId: 'fixture-person' }, roles: ['core.superadmin'], permissions: [],
      locale: 'en', timezone: 'UTC', sessionId: 'session-a',
    };
  } else if (path === '/api/auth/logout') {
    return route.fulfill({ status: 204 });
  } else if (path.startsWith('/api/core/security/')) {
    diagnosticApiCalls.push(path);
    return route.fulfill({ status: 404, json: { error: { code: 'not_found' } } });
  } else if (path === '/api/core/diagnostics/disk') {
    assert.equal(route.request().method(), 'GET');
    const headers = await route.request().allHeaders();
    assert.equal(headers.authorization, 'Bearer fixture-access');
    diskRequests.push(path);
    return route.fulfill({
      headers: { 'Cache-Control': 'no-store' },
      json: { status: 'success', data: { freeBytes: 6442450944, totalBytes: 10737418240 } },
    });
  } else if (path === '/api/core/organizations') {
    organizationRequests.push({ legacy: true });
    data = organizationRows;
  } else if (path === '/api/auth/me/profile') {
    data = { person: { id: 'fixture-person', givenName: 'Fixture', familyName: 'Admin',
      middleName: null, displayName: null, birthDate: null, jobTitle: null }, avatarBase64: null };
  } else if (path === '/api/core/organizations/page') {
    const params = new URL(route.request().url()).searchParams;
    const limit = Number(params.get('limit') ?? 25);
    const offset = Number(params.get('offset') ?? 0);
    const sort = params.get('sort') ?? 'code';
    const direction = params.get('direction') ?? 'asc';
    const q = params.get('q') ?? '';
    organizationRequests.push({ limit, offset, sort, direction, q });
    const rows = organizationRows.slice(0, organizationCount)
      .filter(row => [row.name, row.code].some(value => value.toLowerCase().includes(q.toLowerCase())))
      .sort((a, b) => a[sort].localeCompare(b[sort]) * (direction === 'asc' ? 1 : -1));
    data = {
      items: rows.slice(offset, offset + limit),
      pagination: { limit, offset, total: rows.length },
      ...(params.get('restorePreferences') === '1'
        ? {
            workspacePreferences: {
              preferences: Object.fromEntries(
                Array.from(workspacePreferences.values(), (item) => [item.key, item.value]),
              ),
              items: Array.from(workspacePreferences.values()),
            },
          }
        : {}),
    };
  } else if (path === '/api/core/accounts' && requestParams.get('includeStatusCounts') === '1') {
    assert.equal(requestParams.get('limit'), '1');
    data = {
      items: [accounts[0]],
      pagination: { limit: 1, offset: 0, total: 950 },
      statusCounts: [{ status: 'active', count: 760 }, { status: 'disabled', count: 190 }],
    };
  } else if (path === '/api/core/accounts') {
    const params = new URL(route.request().url()).searchParams;
    const limit = Number(params.get('limit') ?? 25);
    const offset = Number(params.get('offset') ?? 0);
    data = { items: accounts.slice(offset, offset + limit), pagination: { offset, limit, total: accounts.length } };
  } else if (path === '/api/auth/me/capabilities') {
    data = workspace.capabilities;
    if (route.request().headers()['x-platform-organization'] === 'limited') {
      data = { ...data, modules: { media: false }, limits: { devices: 0 } };
    }
  } else if (path === '/api/auth/me/privacy/collection-notices') {
    data = { items: [] };
  } else if (path === '/api/workspace/context') {
    data = workspace.context;
  } else if (path === '/api/workspace/preferences') {
    const orgId = route.request().headers()['x-organization-id'] ?? null;
    if (route.request().method() === 'PUT') {
      const payload = route.request().postDataJSON() ?? {};
      if (typeof payload.key === 'string') {
        workspacePreferences.set(payload.key, {
          key: payload.key,
          value: payload.value ?? null,
          organizationId: orgId,
          updatedAt: '2026-01-01T00:00:00Z',
        });
      }
    }
    const items = Array.from(workspacePreferences.values());
    data = { preferences: Object.fromEntries(items.map((item) => [item.key, item.value])), items };
  } else if (path === '/api/public/config') {
    data = { settings: { 'admin.tables.bulk-actions': savedBulkPolicy } };
  } else if (path === '/api/core/settings/system/admin.tables.bulk-actions' && route.request().method() === 'PUT') {
    const payload = route.request().postDataJSON();
    assert.equal(payload.isPublic, true);
    savedBulkPolicy = payload.value;
    data = { id: 'bulk-settings', key: 'admin.tables.bulk-actions', ...payload,
      createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z' };
  } else if (path === `/api/core/accounts/${accounts[50].id}/roles`) {
    data = [role];
  } else if (path === credentialPath) {
    assert.equal(route.request().method(), 'GET');
    data = [machineCredential];
  } else if (path === `${credentialPath}/${machineCredential.credentialId}/rotate`) {
    assert.equal(route.request().method(), 'POST');
    credentialActions.push(path);
    data = { ...machineCredential, credentialId: '01900000-0000-7000-8000-000000000093', secret: fixtureSecret };
  } else if (path.endsWith('/disable') && path.startsWith('/api/core/accounts/')) {
    assert.equal(route.request().method(), 'POST');
    const id = path.split('/').at(-2);
    bulkRequests.push(id);
    if (id === accounts[51].id) return route.fulfill({ status: 403, json: {
      status: 'error', error: { code: 'auth.permission_denied', message: 'Permission denied' },
    } });
    const record = accounts.find((account) => account.id === id);
    record.status = 'disabled';
    data = record;
  } else if (path === '/api/core/audit-events' && dashboardCounts) {
    data = { items: [], total: 1000 };
  } else if (path === '/api/core/audit-events') {
    data = { items: Array.from({ length: 25 }, (_, index) => ({
      id: `audit-${index + 1}`, action: 'auth.login.succeeded', success: true, actorType: 'account',
      occurredAt: '2026-01-01T00:00:00Z', errorCode: null,
    })), total: 1000 };
  } else if (path === '/api/core/modules') {
    data = ['Alpha', 'Beta'].map(name => ({ id: `module-${name}`, code: `fixture-${name.toLowerCase()}`,
      name: `${name} Tools`, version: '1.0', installedAt: '2026-01-01T00:00:00Z',
      description: null, enabledAt: null, disabledAt: null, enabled: true, settingsSchemaVersion: 1 }));
  } else if (path === '/api/core/feature-flags') {
    data = featureFlagsFixture(route.request());
  } else if (path === '/api/core/settings/system') {
    data = [];
  } else if (path === '/api/core/roles') {
    if (holdRefresh) await new Promise(resolve => { releaseRefresh = resolve; });
    const limit = Number(new URL(route.request().url()).searchParams.get('limit') ?? 25);
    data = { items: [role], pagination: { total: 1, limit, offset: 0 } };
  } else if (path === '/api/core/permissions') {
    const limit = Number(new URL(route.request().url()).searchParams.get('limit') ?? 25);
    data = { items: [{
      id: 'permission-a', code: 'core.organizations.read', name: 'Read organizations',
      description: 'Read the directory', moduleId: null, isSystem: true,
      createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z',
    }], pagination: { total: 1, limit, offset: 0 } };
  } else if (path === `/api/core/roles/${role.id}/permissions`) {
    assert.equal(route.request().method(), 'GET');
    data = { permissions: ['core.organizations.read'] };
  } else if (path === '/api/core/roles/role-a') {
    data = role;
  } else if (path === noticePath) {
    assert.equal(route.request().method(), 'GET');
    data = { items: noticeDeliveries ? [] : [notice] };
  } else if (path === noticePath + '/' + notice.id + '/issue') {
    assert.equal(route.request().method(), 'POST');
    assert.deepEqual(route.request().postDataJSON(), {
      version: notice.version, sha256: notice.sha256, evidenceReference: 'paper://synthetic',
    });
    noticeDeliveries++;
    data = { issued: true };
  } else if (path === '/api/core/persons') {
    data = { items: persons, pagination: { total: persons.length, limit: 25, offset: 0 } };
  }
  await route.fulfill({
    status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'success', data }),
  });
});

const theme = (next, custom) => page.evaluate(({ next, custom }) => {
  localStorage.setItem('platform.theme', next);
  window.dispatchEvent(new StorageEvent('storage', { key: 'platform.theme' }));
  const key = 'platform.appearance.v1';
  if (custom) localStorage.setItem(key, JSON.stringify({
    colorMode: 'custom', accentColor: '#007C6B', backgroundColor: '#EBE1EF', fontScale: 1.4,
  }));
  else localStorage.removeItem(key);
  window.dispatchEvent(new StorageEvent('storage', { key }));
  document.documentElement.style.setProperty('--ui-font-scale', '1.4');
}, { next, custom });

async function verifyScopedCapabilities() {
  workspace = workspaceFixture(['media'], [
    { id: 'full', name: 'First fixture' }, { id: 'limited', name: 'Second fixture' },
  ]);
  workspace.capabilities.limits = { storage_bytes: 2 ** 30, users: 25 };
  await navigateClientSide(page, '/modules');
  const main = page.locator('main');
  const refresh = main.getByRole('button', { name: 'Refresh', exact: true });
  await refresh.focus();
  await page.keyboard.press('Enter');
  const limits = page.getByTestId('workspace-limits');
  const drive = page.getByTestId('workspace-modules').locator('a[href="/drive"]');
  await limits.getByText('1 GB', { exact: true }).waitFor();
  await drive.waitFor();
  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const width of [320, 1440]) {
    await page.setViewportSize({width, height: 900});
    for (const [mode, custom] of [['light', false], ['dark', false], ['light', true]]) {
      await theme(mode, custom);
      await page.waitForFunction(({ mode, custom }) => {
        const root = document.documentElement;
        return root.dataset.theme === mode && !root.hasAttribute('data-theme-changing') &&
          (root.dataset.colorMode === 'custom') === custom;
      }, { mode, custom });
      const overflow = await limits.evaluate(element =>
        document.documentElement.scrollWidth > innerWidth + 1 || element.scrollWidth > element.clientWidth + 1);
      states.push({path: '/modules', width, mode, custom, overflow});
      const result = await new AxeBuilder({ page }).include('[data-testid="workspace-limits"]').analyze();
      assert.deepEqual(result.violations.map(({id}) => id), []);
    }
  }
  await navigateClientSide(page, '/modules?workspaceOrg=limited');
  await limits.getByText('0', { exact: true }).waitFor();
  assert.equal(await drive.count(), 0);
  assert.equal(await limits.getByText('1 GB').count(), 0);
  await navigateClientSide(page, '/modules?workspaceOrg=full');
  await drive.waitFor();
  await limits.getByText('1 GB', { exact: true }).waitFor();
  assert.equal(await limits.getByText('0', { exact: true }).count(), 0);
}

async function navigate(path) {
  if (path === '/admin/profile' || path === '/admin/security') {
    await shellAction(page, path === '/admin/profile' ? 'profile' : 'security');
  } else {
    const sidebar = page.locator('.app-workspace-sidebar__nav');
    if (path !== '/admin' && /^\/admin\/(profile|security)(\/|$)/.test(new URL(page.url()).pathname)) {
      await sidebar.locator('a[href="/admin"]').evaluate(element => element.click());
      await page.waitForURL(url => url.pathname === '/admin');
    }
    await sidebar.locator('a[href="' + path + '"]').evaluate(element => element.click());
  }
  await page.waitForURL(url => url.pathname === path);
  await page.waitForLoadState('networkidle');
}

function buttonGeometry() {
  return page.locator('.admin-resource__controls .app-toolbar__actions button').evaluateAll(elements =>
    elements.map(element => {
      const rect = element.getBoundingClientRect();
      return [rect.x, rect.y, rect.width, rect.height];
    }));
}

async function waitForDialogMotion(dialog) {
  // Vue mounts the panel one frame before its CSS transitions appear in getAnimations().
  await dialog.and(page.locator('.app-dialog:not(.dialog-enter-active) [role="dialog"]')).waitFor();
  await dialog.evaluate(el => Promise.all(el.getAnimations().map(animation => animation.finished)));
}

async function waitForToolbarMotion(toolbar) {
  await toolbar.evaluate(async (host) => {
    for (let round = 0; round < 4; round++) {
      await new Promise(resolve => requestAnimationFrame(resolve));
      const active = host.getAnimations({ subtree: true }).filter(animation =>
        Number.isFinite(animation.effect?.getComputedTiming().endTime));
      if (!active.length) return;
      await Promise.allSettled(active.map(animation => animation.finished));
    }
  });
}

async function assertOrganizationToolbarFits(width) {
  await page.locator('.app-layout__page:not([data-app-page-transition])').waitFor();
  const resource = page.locator('.admin-resource');
  const toolbar = resource.locator('.admin-resource__controls');
  const headerSearch = page.getByTestId('header-search-trigger');
  const search = page.getByRole('searchbox', { name: 'Search by organization name or code' });
  const pagination = toolbar.getByRole('navigation', { name: 'Pagination' });
  const sort = toolbar.getByRole('button', { name: 'Sort', exact: true });
  const more = toolbar.getByRole('button', { name: 'More table controls' });
  const refreshButton = toolbar.getByRole('button', { name: 'Refresh', exact: true });
  const createButton = toolbar.getByRole('button', { name: 'Create', exact: true });
  const centerY = ({ y, height }) => y + height / 2;
  const orderedRow = (boxes) => boxes.every((box, index) => Math.abs(centerY(box) - centerY(boxes[0])) < 1 &&
    (!index || box.x >= boxes[index - 1].x + boxes[index - 1].width));
  assert.equal(await resource.getByRole('searchbox').count(), width <= 767 ? 0 : 1);
  await headerSearch.click();
  await search.waitFor();
  assert.ok((await search.boundingBox()).width >= 80);
  assert.ok(await search.evaluate(el => el === document.activeElement));
  if (width <= 767) {
    assert.equal(await toolbar.getByRole('searchbox').count(), 0);
    assert.equal(await page.getByRole('banner').getByRole('searchbox').count(), 1);
    await search.press('Escape');
    assert.ok(await headerSearch.evaluate(el => el === document.activeElement));
    await Promise.all([sort, more].map(control => control.waitFor()));
    await waitForToolbarMotion(toolbar);
    const [body, sortBox, moreBox] = await Promise.all([toolbar, sort, more].map(control => control.boundingBox()));
    assert.ok(orderedRow([sortBox, moreBox]));
    assert.ok([sortBox, moreBox].every(box => Math.abs(box.width - box.height) < 1 && box.width >= 44));
    assert.ok(Math.abs(moreBox.x + moreBox.width - body.x - body.width) < 1);
    assert.equal(await more.getAttribute('aria-expanded'), 'false');
    assert.equal(await pagination.count() + await refreshButton.count() + await createButton.count(), 0);
    await more.click();
    await Promise.all([pagination, refreshButton, createButton].map(control => control.waitFor()));
    const actionBounds = await toolbar.locator('.app-table-toolbar__actions button').evaluateAll(buttons => {
      const last = buttons.at(-1).getBoundingClientRect();
      return [last.right, buttons.at(-1).parentElement.getBoundingClientRect().right];
    });
    assert.ok(Math.abs(actionBounds[0] - actionBounds[1]) < 1, 'Mobile actions fill the expanded row');
    assert.equal(await more.getAttribute('aria-expanded'), 'true');
    await pagination.getByRole('button', { name: 'Next', exact: true }).press('Escape');
    await pagination.waitFor({ state: 'detached' });
    assert.ok(await more.evaluate(el => el === document.activeElement));
    return;
  }
  const range = pagination.getByText('1 / 4', { exact: true });
  const controls = [search, pagination.getByRole('button', { name: 'Previous', exact: true }), range,
    pagination.getByRole('button', { name: 'Next', exact: true }),
    pagination.getByRole('button', { name: /records per page/i }),
    refreshButton, createButton];
  await Promise.all(controls.map(control => control.waitFor()));
  await waitForToolbarMotion(toolbar);
  const [body, ...bounds] = await Promise.all([toolbar, ...controls].map(control => control.boundingBox()));
  const [input, , , , size, , create] = bounds;
  assert.ok(size.width < 110);
  assert.ok(orderedRow(bounds), 'Search, range, page size, refresh and create share one desktop row');
  assert.ok(input.x >= body.x && Math.abs(create.x + create.width - body.x - body.width) < 1);
}

async function assertCompactPageSizeMenu(value) {
  const trigger = page.locator('.admin-resource__controls').getByRole('button', { name: new RegExp(`records per page.*${value}$`, 'i') });
  await trigger.click();
  const checked = page.getByRole('menuitemradio', { name: value, exact: true });
  await checked.waitFor();
  assert.equal(await checked.getAttribute('aria-checked'), 'true');
  const chevron = trigger.locator('.app-dropdown__chevron');
  await chevron.evaluate(el => Promise.allSettled(el.getAnimations().map(animation => animation.finished)));
  assert.equal(await chevron.evaluate(el => getComputedStyle(el).rotate), '180deg');
  const lines = await checked.locator('.app-menu__label').evaluate(el => {
    const text = document.createRange();
    text.selectNodeContents(el);
    return text.getClientRects().length;
  });
  assert.equal(lines, 1, 'The selected number fits on one line alongside its checkmark');
  assert.ok((await checked.boundingBox()).width > (await trigger.boundingBox()).width,
    'The menu is wider than its compact trigger');
}

async function assertPageSizeTooltip(label) {
  const trigger = page.locator('.admin-resource__controls').getByRole('button', { name: `${label} 25`, exact: true });
  const tooltip = page.getByRole('tooltip').filter({ hasText: label });
  await trigger.hover();
  await tooltip.waitFor();
  const target = await tooltip.evaluate(node => {
    const bounds = node.getBoundingClientRect();
    const x = bounds.x + bounds.width / 2;
    const y = bounds.y + bounds.height / 2;
    return {
      x, y,
      pointerEvents: getComputedStyle(node).pointerEvents,
      hit: node.contains(document.elementFromPoint(x, y)),
    };
  });
  assert.equal(target.pointerEvents, 'none');
  assert.equal(target.hit, false);
  await page.mouse.move(target.x, target.y);
  await tooltip.waitFor({ state: 'detached' });
  await trigger.press('Tab');
  await page.keyboard.press('Shift+Tab');
  await tooltip.waitFor();
  assert.ok(await trigger.evaluate(node => node === document.activeElement));
  await page.keyboard.press('Escape');
  await tooltip.waitFor({ state: 'hidden' });
}

async function assertTableHeaderSticks(width, { restore = true, label = 'Organizations' } = {}) {
  const narrow = width < 672;
  const resource = page.locator('.admin-resource');
  const viewport = resource.locator('[data-app-scroll-panel]');
  const rail = resource.getByRole('scrollbar', { name: label }).and(page.locator('[aria-orientation="vertical"]'));
  const toolbar = resource.locator('.app-data-table__toolbar');
  const header = narrow ? toolbar.getByRole('button', { name: 'Sort', exact: true })
    : resource.locator('thead th:not([aria-hidden="true"])').first();
  const row = resource.locator('[data-row-key]').first();
  await row.waitFor();
  await rail.waitFor();
  await waitForToolbarMotion(toolbar);
  const insets = await rail.evaluate(el => {
    const scroll = document.getElementById(el.getAttribute('aria-controls'));
    const main = el.closest('main');
    const bar = el.closest('[data-app-contained-body]').querySelector('.app-data-table__toolbar');
    const rail = el.getBoundingClientRect();
    const table = scroll.getBoundingClientRect();
    const shell = main.getBoundingClientRect();
    const toolbar = bar.getBoundingClientRect();
    return {
      left: table.left - shell.left,
      right: shell.right - table.right,
      top: el.closest('[data-app-contained-body]').getBoundingClientRect().top - shell.top,
      bottom: shell.bottom - table.bottom,
      toolbarAligned: Math.abs(table.left - toolbar.left) < 1 && Math.abs(table.right - toolbar.right) < 1,
      sharedRail: el.previousElementSibling === scroll && Math.abs(rail.left - table.right) < 1 &&
        rail.right <= shell.right + 1 && rail.top > table.top + 4 &&
        getComputedStyle(scroll).scrollbarWidth === 'none',
      shellGutter: getComputedStyle(main).scrollbarGutter,
    };
  });
  assert.ok(insets.toolbarAligned && insets.sharedRail,
    `The toolbar and rounded table align, and the inset rail uses the existing gutter: ${JSON.stringify(insets)}`);
  assert.equal(insets.shellGutter, 'auto', 'The shell does not reserve a second scrollbar lane');
  const sides = [insets.left, insets.right, insets.top, ...(width >= 768 ? [insets.bottom] : [])];
  assert.ok(sides.every(side => side > 0 && Math.abs(side - insets.left) < 1),
    `Outer padding must match without counting the mobile bottom nav: ${JSON.stringify(insets)}`);
  const before = await Promise.all([viewport, toolbar, header, row].map(locator => locator.boundingBox()));
  const distance = await viewport.evaluate(el => {
    el.scrollTop = 320;
    return el.scrollTop;
  });
  assert.ok(distance > 100, `${label} rows really scroll`);
  const after = await Promise.all(
    [viewport, toolbar, header, row].map(locator => locator.boundingBox()),
  );
  for (let index = 0; index < 3; index++) {
    assert.ok(Object.keys(before[index]).every(key => Math.abs(before[index][key] - after[index][key]) < 1),
      `The frame, toolbar and header remain in place at ${width}px (${JSON.stringify(before[index])} → ${JSON.stringify(after[index])})`);
  }
  assert.ok(before[3].y - after[3].y > 100, 'The rows scroll behind the fixed controls');
  assert.equal(await page.locator('[data-app-scroll]').evaluate(el => el.scrollTop), 0);
  assert.ok(await viewport.evaluate(el => {
    const rect = el.getBoundingClientRect();
    const style = getComputedStyle(el);
    const inside = document.elementFromPoint(rect.x + 1, rect.y + 1);
    return parseFloat(style.borderTopLeftRadius) > 0 && !el.contains(inside);
  }), 'The stationary frame clips the moving rows at its rounded corners');
  assert.ok(await header.evaluate(el => {
    const rect = el.getBoundingClientRect();
    return el.contains(document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2));
  }), 'The sticky header stays above the scrolling rows and receives pointer input');
  const name = label === 'Organizations' ? 'organizations' : 'audit';
  if (restore) await page.screenshot({ path: join(artifacts, `${name}-sticky-${width}.png`), animations: 'disabled' });
  if (restore) await viewport.evaluate(el => { el.scrollTop = 0; });
}

async function assertOrganizationActionIcons() {
  for (const [label, icon] of [
    ['View record', 'info'],
    ['Members', 'people'],
    ['Add member', 'user-plus'],
    ['Remove member', 'user-minus'],
  ]) {
    const item = page.getByRole('menuitem', { name: label, exact: true });
    await item.waitFor();
    const graphic = item.locator('svg[aria-hidden="true"] use');
    assert.equal((await graphic.getAttribute('href')).split('#').at(-1), icon);
  }
}

try {
  await page.goto(base + '/admin/login');
  await page.locator('#admin-identifier').fill('fixture@example.test');
  await page.locator('#admin-password').fill('Fixture-only-not-a-real-password');
  await page.locator('form button[type=submit]').click();
  await page.locator('#admin-totp:focus').waitFor();
  await page.keyboard.type('000000');
  await page.locator('#admin-totp[aria-invalid="true"]:focus').waitFor();
  assert.equal(await page.locator('#admin-totp').inputValue(), '');
  await page.locator('#admin-mfa-toggle-recovery').click();
  await page.locator('#admin-recovery:focus').waitFor();
  await page.keyboard.press('Tab');
  await page.keyboard.press('Enter');
  await page.locator('#admin-totp:focus').waitFor();
  await page.keyboard.type('123456');
  await page.waitForURL(url => url.pathname === '/admin');
  assert.equal(mfaAttempts, 2);

  async function assertHealthLayout(sideBySide) {
    const section = page.getByTestId('platform-health');
    await section.getByRole('meter').waitFor();
    const { rows, checks, disk, contentFits } = await section.evaluate(el => {
      const bounds = node => node.getBoundingClientRect().toJSON();
      const list = el.querySelector('.health-grid__checks');
      const diskCard = el.querySelector('[data-testid="platform-disk"]');
      return {
        rows: [...list.children].map(bounds),
        checks: bounds(list),
        disk: bounds(diskCard),
        contentFits: [list, diskCard].every(node => node.scrollWidth <= node.clientWidth),
      };
    });
    const heights = rows.map(row => row.height);
    assert.equal(heights.length, 3);
    assert.ok(Math.max(...heights) - Math.min(...heights) < 0.5, `Uneven health rows: ${heights.join(', ')}`);
    assert.ok(contentFits, 'Health content fits both panels');
    if (sideBySide) {
      assert.ok(disk.left > checks.right);
      assert.ok(Math.abs(disk.top - checks.top) < 0.5);
      assert.ok(Math.abs(disk.bottom - checks.bottom) < 0.5);
    } else {
      assert.ok(disk.top > checks.bottom);
      assert.ok(Math.abs(disk.left - checks.left) < 0.5);
      assert.ok(Math.abs(disk.right - checks.right) < 0.5);
    }
  }
  await assertHealthLayout(true);

  const statistics = page.getByRole('region', { name: 'Statistics', exact: true });
  const records = statistics.getByRole('tabpanel', { name: 'Platform records' });
  const statusChart = statistics.getByRole('tabpanel', { name: 'Account statuses' });
  const metrics = page.getByRole('region', { name: 'Platform metrics' });
  const auditCard = metrics.getByRole('link', { name: 'Audit log 1,000' });
  await auditCard.waitFor();
  assert.equal(await auditCard.getAttribute('href'), '/admin/audit');
  assert.equal(await auditCard.getAttribute('aria-description'), 'Core audit');
  await auditCard.hover();
  const auditTooltip = page.getByRole('tooltip', { name: 'Core audit' });
  await auditTooltip.waitFor();
  assert.equal(await auditTooltip.evaluate(el => getComputedStyle(el).pointerEvents), 'none');
  await page.keyboard.press('Escape');
  await page.locator('.app-layout__top').hover();

  async function assertMetricRows(expected) {
    const layout = await metrics.evaluate(el => {
      const { left, right } = el.getBoundingClientRect();
      const rows = new Map();
      for (const card of el.querySelectorAll('a')) {
        const bounds = card.getBoundingClientRect();
        const row = rows.get(card.offsetTop) ?? [];
        row.push({ left: bounds.left, right: bounds.right, height: bounds.height });
        rows.set(card.offsetTop, row);
      }
      return [...rows.values()].map(row => ({
        cards: row.length,
        fillsWidth: Math.abs(row[0].left - left) < 0.5 && Math.abs(row.at(-1).right - right) < 0.5,
        sameHeight: row.every(card => Math.abs(card.height - row[0].height) < 0.5),
      }));
    });
    assert.deepEqual(layout.map(row => row.cards), expected, 'Metric rows adapt to the available content width');
    assert.ok(layout.every(row => row.fillsWidth && row.sameHeight), 'Every metric row fills the available width');
  }
  await assertMetricRows([5, 4]);
  const tracks = records.locator('.app-bar-chart__track');
  const chartBounds = () => tracks.evaluateAll(elements => elements.map(element => {
    const { left, right, height } = element.getBoundingClientRect();
    return [left, right, height];
  }));
  function assertAligned(bounds) {
    assert.ok(bounds.length > 3, 'The fixture covers a shared scale across many rows');
    assert.ok(bounds.every(row => row.every((value, i) => Math.abs(value - bounds[0][i]) < 0.5)),
      'Every chart track must share both edges and use the same height');
  }
  await records.getByText('1,000', { exact: true }).waitFor();
  assertAligned(await chartBounds());
  const organizationBar = records.locator('.app-bar-chart__row').filter({ hasText: 'Organizations' });
  const personsBar = records.locator('.app-bar-chart__row').filter({ hasText: 'Persons' });
  const beforeHover = await organizationBar.evaluate(row => getComputedStyle(row).backgroundColor);
  const organizationBounds = await organizationBar.locator('.app-bar-chart__label').boundingBox();
  const labelX = organizationBounds.x + 8;
  await page.mouse.move(labelX, organizationBounds.y + organizationBounds.height / 2);
  const percentTooltip = page.getByRole('tooltip', { name: '10%', exact: true });
  await percentTooltip.waitFor();
  assert.equal(await percentTooltip.evaluate(el => getComputedStyle(el).pointerEvents), 'none');
  const percentBounds = await percentTooltip.boundingBox();
  assert.ok(Math.abs(percentBounds.x - labelX) < 25, 'The percentage stays near the pointer over the label');
  assert.equal(await percentTooltip.evaluate(el => {
    const rect = el.getBoundingClientRect();
    return el.contains(document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2));
  }), false, 'The bubble does not intercept pointer hit testing');
  await page.waitForFunction(color => {
    const row = document.querySelector('.app-bar-chart__row:hover');
    return row && getComputedStyle(row).backgroundColor !== color;
  }, beforeHover);

  const personsBounds = await personsBar.boundingBox();
  const personY = personsBounds.y + personsBounds.height / 2;
  await page.mouse.move(labelX, personY, { steps: 4 });
  const personsTooltip = page.getByRole('tooltip', { name: '0.2%', exact: true });
  await personsTooltip.waitFor();
  assert.equal(await page.getByRole('tooltip').count(), 1);
  assert.equal(await personsBar.evaluate(el => el.matches(':hover')), true);
  const trackBounds = await personsBar.locator('.app-bar-chart__track').boundingBox();
  await page.mouse.move(trackBounds.x + trackBounds.width / 2, personY);
  await page.waitForFunction(x => {
    const tooltip = document.querySelector('[role="tooltip"]');
    return tooltip && tooltip.getBoundingClientRect().x > x;
  }, trackBounds.x);
  await page.keyboard.press('Escape');
  await page.getByRole('tooltip').waitFor({ state: 'hidden' });
  const recordsTab = statistics.getByRole('tab', { name: 'Platform records' });
  await recordsTab.focus();
  await page.keyboard.press('ArrowRight');
  await statusChart.getByText('760', { exact: true }).waitFor();
  await statusChart.getByText('190', { exact: true }).waitFor();
  await statusChart.getByText('80%', { exact: true }).waitFor();
  await page.waitForFunction(() => {
    const segment = document.querySelector('.app-bar-chart__segment[data-key="active"]');
    return segment && Math.abs(segment.offsetWidth / segment.parentElement.offsetWidth - 0.8) < 0.01;
  });
  const statisticsFormat = statistics.getByRole('button', { name: /Display format/ });
  const chartChoice = page.getByRole('menuitemradio', { name: 'Chart', exact: true });
  const formatMenu = page.getByRole('menu', { name: 'Display format' });
  const assertCompactMarkerFits = async () => {
    const marker = await formatMenu.locator('.app-nav-rail__marker--thin').boundingBox();
    const label = await chartChoice.locator('.app-menu__label').boundingBox();
    assert.ok(marker && label && marker.x + marker.width < label.x);
    assert.equal(marker.width, 2);
  };
  await statisticsFormat.click();
  await assertCompactMarkerFits();
  await page.getByRole('menuitemradio', { name: 'Table', exact: true }).click();
  const statusTable = statusChart.getByRole('table', { name: 'Account statuses' });
  await statusTable.getByRole('cell', { name: '80%' }).waitFor();
  await statusTable.getByRole('cell', { name: '190' }).waitFor();
  await recordsTab.click();
  await records.getByRole('table', { name: 'Platform records' }).getByRole('cell', { name: '1,000' }).waitFor();
  await statisticsFormat.click();
  await page.getByRole('menuitemradio', { name: 'Chart', exact: true }).click();
  await records.locator('.app-bar-chart__track').first().waitFor();
  await statisticsFormat.press('Enter');
  await chartChoice.waitFor();
  await page.keyboard.press('Tab');
  await formatMenu.waitFor({ state: 'hidden' });

  await page.setViewportSize({ width: 920, height: 900 });
  await assertMetricRows([3, 3, 3]);
  await page.setViewportSize({ width: 320, height: 900 });
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await assertMetricRows([2, 2, 2, 2, 1]);
  assertAligned(await chartBounds());
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
  for (const palette of ['light', 'custom', 'dark']) {
    await page.evaluate((palette) => {
      const theme = 'platform.theme';
      const appearance = 'platform.appearance.v1';
      localStorage.setItem(theme, palette === 'dark' ? 'dark' : 'light');
      if (palette === 'custom') {
        localStorage.setItem(appearance, JSON.stringify({
          colorMode: 'custom', accentColor: '#007C6B', backgroundColor: '#EBE1EF', fontScale: 1.4,
        }));
      } else {
        localStorage.removeItem(appearance);
      }
      for (const key of [theme, appearance]) window.dispatchEvent(new StorageEvent('storage', { key }));
      document.documentElement.style.setProperty('--ui-font-scale', '1.4');
    }, palette);
    await assertHealthLayout(false);
    await statisticsFormat.press('Enter');
    await chartChoice.waitFor();
    await assertCompactMarkerFits();
    const contrast = await new AxeBuilder({ page }).include('.app-menu__list').withRules(['color-contrast']).analyze();
    assert.deepEqual(contrast.violations.map(({ id }) => id), [], `Statistics menu contrast in ${palette}`);
    await page.keyboard.press('Escape');
    await formatMenu.waitFor({ state: 'hidden' });
    assert.equal(await statisticsFormat.evaluate(el => el.matches(':focus-visible')), true);
  }
  await page.getByRole('button', { name: 'Open menu', exact: true }).click();
  const overviewMenu = page.getByRole('dialog', { name: 'Menu', exact: true });
  assert.equal(await overviewMenu.getByRole('link', { name: 'Interface settings', exact: true }).count(), 1);
  await page.keyboard.press('Escape');
  await overviewMenu.waitFor({ state: 'hidden' });
  await page.evaluate(() => document.documentElement.style.removeProperty('--ui-font-scale'));

  await page.setViewportSize({ width: 1440, height: 480 });
  const sidebar = page.locator('.app-workspace-sidebar__scroll');
  await sidebar.waitFor();
  for (const [label, path] of [
    ['Search', '/search'],
    ['Chats', '/chat'],
    ['Notifications', '/notifications-center'],
    ['Settings', '/settings'],
  ]) {
    const link = sidebar.getByRole('link', { name: label, exact: true });
    assert.equal(await link.getAttribute('href'), path);
    await link.click();
    await page.waitForURL(url => url.pathname === path);
    assert.equal(await link.getAttribute('aria-current'), 'page');
  }
  await sidebar.getByRole('link', { name: 'Admin console', exact: true }).click();
  await page.waitForURL(url => url.pathname === '/admin');
  await sidebar.evaluate(el => { el.scrollTop = 0; });
  await page.mouse.move(400, 20);
  await page.evaluate(() => document.activeElement?.blur());
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.waitForFunction(() => document.documentElement.dataset.motion === 'full');
  const scrollbarShape = () => sidebar.evaluate(el => {
    const rail = el.parentElement.querySelector('[role="scrollbar"]');
    const thumb = rail.querySelector('.app-scroll-rail__thumb');
    return {
      scrollable: el.scrollHeight > el.clientHeight,
      clientWidth: el.clientWidth,
      width: getComputedStyle(el).scrollbarWidth,
      thumb: Number(getComputedStyle(thumb).opacity),
      beside: rail.getBoundingClientRect().left >= el.getBoundingClientRect().right,
      bound: rail.getAttribute('aria-controls') === el.id,
    };
  });
  const waitForReveal = (selector, value) => page.waitForFunction(([selector, value]) => {
    const el = document.querySelector(selector);
    return el && parseFloat(getComputedStyle(el).getPropertyValue('--app-scroll-reveal')) === value;
  }, [selector, value]);
  const waitForFadeFrame = () => page.waitForFunction(() => {
    const thumb = document.querySelector('.app-workspace-sidebar .app-scroll-rail__thumb');
    const opacity = thumb && Number(getComputedStyle(thumb).opacity);
    return opacity > 0 && opacity < 1;
  });
  const sidebarSelector = '.app-workspace-sidebar .app-scroll-rail__thumb';
  await page.locator('.app-workspace-sidebar [role="scrollbar"]').waitFor();
  await waitForReveal(sidebarSelector, 0);
  const hidden = await scrollbarShape();
  const sidebarBounds = await sidebar.boundingBox();
  await page.mouse.move(sidebarBounds.x + 30, sidebarBounds.y + 32);
  await waitForFadeFrame();
  await waitForReveal(sidebarSelector, 100);
  const scrollbar = await scrollbarShape();
  assert.ok(scrollbar.scrollable);
  assert.equal(hidden.thumb, 0);
  assert.equal(scrollbar.thumb, 1);
  assert.equal(hidden.clientWidth, scrollbar.clientWidth, 'Fading does not change content width');
  assert.equal(scrollbar.width, 'none', 'The shared rail replaces the native vertical bar');
  assert.ok(scrollbar.bound && scrollbar.beside);
  const sidebarRail = page.locator('.app-workspace-sidebar [role="scrollbar"]');
  const sidebarThumb = page.locator(sidebarSelector);
  await sidebarThumb.evaluate(el => {
    el.addEventListener('transitionrun', function observeWheel(event) {
      if (!['top', 'inset-block-start'].includes(event.propertyName)) return;
      el.dataset.wheelTransition = '';
      el.removeEventListener('transitionrun', observeWheel);
    });
  });
  await page.mouse.wheel(0, 180);
  await page.locator(`${sidebarSelector}[data-wheel-transition]`).waitFor();
  await page.waitForFunction(() => {
    const rail = document.querySelector('.app-workspace-sidebar [role="scrollbar"]');
    const thumb = rail.querySelector('.app-scroll-rail__thumb');
    const viewport = document.getElementById(rail.getAttribute('aria-controls'));
    const trackBounds = rail.getBoundingClientRect();
    const thumbBounds = thumb.getBoundingClientRect();
    const expected = (trackBounds.height - thumbBounds.height) * viewport.scrollTop /
      (viewport.scrollHeight - viewport.clientHeight);
    return viewport.scrollTop > 0 && Math.abs(thumbBounds.top - trackBounds.top - expected) < 1;
  });
  const thumb = await sidebarThumb.boundingBox();
  await page.mouse.move(thumb.x + thumb.width / 2, thumb.y + thumb.height / 2);
  await page.mouse.down();
  assert.ok(await sidebarRail.evaluate(el => el.classList.contains('app-scroll-rail--dragging')));
  assert.ok(await sidebarThumb.evaluate(el => !getComputedStyle(el).transitionProperty.includes('inset-block-start')));
  const scrollBeforeDrag = await sidebar.evaluate(el => el.scrollTop);
  await page.mouse.move(thumb.x + thumb.width / 2, thumb.y + thumb.height / 2 + 24);
  await page.mouse.up();
  assert.ok(await sidebar.evaluate(el => el.scrollTop) > scrollBeforeDrag);
  await sidebarRail.press('Home');
  assert.equal(await sidebar.evaluate(el => el.scrollTop), 0);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.waitForFunction(() => document.documentElement.dataset.motion === 'reduced');
  assert.ok(await sidebarThumb.evaluate(el => getComputedStyle(el).transitionDuration
    .split(',').every(duration => parseFloat(duration) === 0)));
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.waitForFunction(() => document.documentElement.dataset.motion === 'full');
  await sidebarRail.evaluate(el => el.blur());
  await page.mouse.move(500, sidebarBounds.y + 32);
  await waitForFadeFrame();
  await waitForReveal(sidebarSelector, 0);
  await waitForReveal('[data-app-scroll]', 100);
  assert.deepEqual(await scrollbarShape(), hidden);
  await page.mouse.move(400, 20);
  await sidebar.locator('a').first().focus();
  await sidebar.evaluate(el => {
    el.addEventListener('scrollend', () => { el.dataset.testScrollFinished = ''; }, { once: true });
  });
  await page.keyboard.press('PageDown');
  await page.waitForFunction(() => {
    const scroll = document.querySelector('.app-workspace-sidebar__scroll');
    return scroll?.hasAttribute('data-test-scroll-finished') && scroll.scrollTop > 0;
  });
  await waitForReveal(sidebarSelector, 100);
  await sidebar.evaluate(el => el.scrollTo({ top: 0, behavior: 'instant' }));

  const geometry = () => page.locator('.app-workspace-sidebar').evaluate(element => {
    const sidebarRect = element.getBoundingClientRect();
    const heading = element.querySelector('.app-workspace-sidebar__heading');
    const headerElement = document.querySelector('.app-layout__top .app-header');
    const header = headerElement.getBoundingClientRect();
    const headingRect = heading.getBoundingClientRect();
    const divider = getComputedStyle(heading, '::after');
    const center = target => {
      const { x, width } = target.getBoundingClientRect();
      return x + width / 2;
    };
    return {
      sidebarWidth: sidebarRect.width, headerHeight: header.height,
      headerLineGap: Math.abs(headingRect.bottom - header.bottom),
      headingBorder: parseFloat(divider.borderBlockEndWidth),
      headingWidth: headingRect.width,
      headingHeight: headingRect.height,
      sharedDivider: divider.borderBlockEndWidth === getComputedStyle(headerElement, '::after').borderBlockEndWidth,
      iconAlignment: Math.abs(center(heading.querySelector('button')) - center(element.querySelector('nav svg'))),
      toggle: heading.querySelector('button').getBoundingClientRect().toJSON(),
      brand: heading.querySelector('a').getBoundingClientRect().toJSON(),
      tile: element.querySelector('.app-workspace-sidebar__icon').getBoundingClientRect().toJSON(),
      scrollTop: element.querySelector('.app-workspace-sidebar__scroll').scrollTop,
    };
  });
  const expanded = await geometry();
  assert.ok(expanded.headerLineGap < 0.5 && expanded.headingBorder > 0);
  assert.ok(expanded.toggle.right < expanded.brand.left, 'The brand is to the right of the toggle');
  assert.equal(expanded.toggle.width, expanded.tile.width);
  assert.equal(expanded.toggle.height, expanded.tile.height);

  const button = page.locator('.app-workspace-sidebar__toggle');
  const arrow = await button.locator('svg').elementHandle();
  const brand = page.locator('.app-workspace-sidebar__brand');
  const label = sidebar.locator('.app-workspace-sidebar__label').first();
  const point = [expanded.toggle.x + expanded.toggle.width / 2, expanded.toggle.y + expanded.toggle.height / 2];
  const closeTo = (actual, expected, message) => {
    for (const property of ['x', 'y', 'width', 'height'])
      assert.ok(Math.abs(actual[property] - expected[property]) < 0.5,
        message + ' (' + property + ': ' + actual[property] + ' vs ' + expected[property] + ')');
  };
  const settled = collapsed => page.waitForFunction(shouldCollapse => {
    const root = document.querySelector('.app-workspace-sidebar');
    const top = document.querySelector('.app-layout__top .app-header');
    const style = target => getComputedStyle(root.querySelector(target));
    return style('.app-workspace-sidebar__brand').opacity === (shouldCollapse ? '0' : '1')
      && style('.app-workspace-sidebar__label').opacity === (shouldCollapse ? '0' : '1')
      && style('.app-workspace-sidebar__toggle svg').rotate === (shouldCollapse ? '-180deg' : '0deg')
      && (shouldCollapse
        ? Math.abs(root.getBoundingClientRect().width - top.getBoundingClientRect().height) < 0.5
        : root.getBoundingClientRect().width > top.getBoundingClientRect().height + 40);
  }, collapsed);

  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.waitForFunction(() => document.documentElement.dataset.motion === 'full');
  assert.ok(await label.evaluate(el => getComputedStyle(el).transitionProperty.includes('opacity')));
  assert.ok(await label.evaluate(el => getComputedStyle(el).transitionDuration.split(',').some(t => parseFloat(t) > 0)));
  await page.mouse.click(...point);
  await settled(true);
  const animatedCompact = await geometry();
  assert.equal(animatedCompact.scrollTop, expanded.scrollTop);
  closeTo(animatedCompact.toggle, expanded.toggle, 'The toggle stays at the same pointer position');
  closeTo(animatedCompact.tile, expanded.tile, 'Navigation tiles retain their size and position');
  assert.equal(await brand.getAttribute('tabindex'), '-1');
  await page.mouse.click(...point);
  await settled(false);
  assert.equal(await arrow.evaluate(el => el === document.querySelector('.app-workspace-sidebar__toggle svg')), true);
  closeTo((await geometry()).toggle, expanded.toggle, 'The same pointer position reopens the menu');

  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.waitForFunction(() => document.documentElement.dataset.motion === 'reduced');
  assert.ok(await label.evaluate(el => getComputedStyle(el).transitionDuration.split(',').every(t => parseFloat(t) === 0)));
  await page.getByRole('button', { name: 'Collapse sidebar', exact: true }).click();
  await settled(true);
  const compact = await geometry();
  assert.equal(compact.headerHeight, 52, 'The default header includes its divider in the 52px band');
  assert.ok([compact.sidebarWidth, compact.headingWidth, compact.headingHeight].every(size =>
    Math.abs(size - compact.headerHeight) < 0.5), 'The collapsed sidebar and toggle cell match the header height');
  assert.ok(compact.sharedDivider);
  assert.ok(compact.headerLineGap < 0.5 && compact.iconAlignment < 0.5);
  assert.equal(await sidebar.evaluate(el => getComputedStyle(el).scrollbarWidth), 'none');
  assert.equal(await page.locator('.app-workspace-sidebar [role="scrollbar"]').count(), 0);
  const icons = await sidebar.locator('a svg use').evaluateAll(elements =>
    elements.map(el => el.getAttribute('href').split('#').pop()));
  assert.equal(new Set(icons).size, icons.length, 'Icon-only admin navigation uses a distinct symbol for every route');
  const compactLink = sidebar.locator('nav a').first();
  await compactLink.hover();
  await page.getByRole('tooltip', { name: 'Home', exact: true }).waitFor();
  assert.equal(await compactLink.locator('.app-workspace-sidebar__icon').evaluate(icon =>
    getComputedStyle(icon, '::before').opacity), '1', 'The icon tile is visible with reduced motion');
  await sidebar.locator('a').first().focus();
  await sidebar.hover();
  await page.mouse.wheel(0, 400);
  await page.waitForFunction(() => document.querySelector('.app-workspace-sidebar__scroll')?.scrollTop > 0);
  await sidebar.locator('a').last().focus();
  const lastLink = await sidebar.locator('a').last().boundingBox();
  const scrollBox = await sidebar.boundingBox();
  assert.ok(lastLink.y + lastLink.height <= scrollBox.y + scrollBox.height + 0.5);
  await page.getByRole('button', { name: 'Expand sidebar', exact: true }).click();
  await page.locator('.app-workspace-sidebar [role="scrollbar"]').waitFor();
  await page.emulateMedia({ reducedMotion: null });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.mouse.move(500, 100);
  await settled(false);
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
  assert.equal(await sidebar.locator('a[href="/admin/finance"], a[href="/operator"]').count(), 0);
  const privacyLink = sidebar.locator('a[href="/admin/privacy"]');
  const privacyLinkLabel = privacyLink.locator('.app-workspace-sidebar__label');
  assert.ok(await privacyLinkLabel.evaluate(el => el.scrollWidth <= el.clientWidth), 'The short label fits at 140%');
  const workspaceShell = page.locator('.app-workspace-shell--has-sidebar');
  await workspaceShell.evaluate(async el => {
    el.style.setProperty('--workspace-sidebar-width', '7rem');
    await Promise.all(el.getAnimations().map(animation => animation.finished));
  });
  assert.ok(await privacyLinkLabel.evaluate(el => el.scrollWidth > el.clientWidth));
  const privacyLinkTooltip = page.getByRole('tooltip', { name: 'Privacy', exact: true });
  await privacyLink.hover();
  await privacyLinkTooltip.waitFor();
  assert.equal(await privacyLinkTooltip.evaluate(el => getComputedStyle(el).pointerEvents), 'none');
  await page.mouse.move(500, 100);
  await privacyLinkTooltip.waitFor({ state: 'detached' });
  await privacyLink.press('Tab');
  await page.keyboard.press('Shift+Tab');
  await privacyLinkTooltip.waitFor();
  await page.keyboard.press('Escape');
  await privacyLinkTooltip.waitFor({ state: 'hidden' });
  assert.ok(await privacyLink.evaluate(el => el === document.activeElement));
  await workspaceShell.evaluate(async el => {
    el.style.removeProperty('--workspace-sidebar-width');
    await Promise.all(el.getAnimations().map(animation => animation.finished));
  });
  await page.evaluate(() => document.documentElement.style.removeProperty('--ui-font-scale'));
  await compactLink.hover();
  assert.equal(await page.getByRole('tooltip', { name: 'Home', exact: true }).count(), 0);
  await page.mouse.move(500, 100);
  const activeMarker = sidebar.locator('.app-nav-rail__marker');
  const markerY = () => activeMarker.evaluate(el => parseFloat(el.style.getPropertyValue('--nav-marker-y')));
  const overviewMarker = await markerY();
  await navigate('/admin/organizations');
  const currentLink = sidebar.locator('a[aria-current="page"]');
  await currentLink.and(sidebar.locator('a[href="/admin/organizations"]')).waitFor();
  await sidebar.evaluate(el => { el.scrollTop = 0; });
  await page.waitForFunction(previous => {
    const marker = document.querySelector('.app-workspace-sidebar .app-nav-rail__marker');
    return parseFloat(marker.style.getPropertyValue('--nav-marker-y')) > previous;
  }, overviewMarker);
  const currentMarker = await markerY();
  const rail = sidebar.locator('nav');
  const previousGroupEnd = await currentLink.evaluate((link) => {
    const group = link.closest('.app-workspace-sidebar__group');
    return group.previousElementSibling.querySelector('a:last-of-type').getBoundingClientRect().bottom;
  });
  const currentBox = await currentLink.boundingBox();
  const linkMetrics = await currentLink.evaluate(link => {
    const icon = link.querySelector('.app-workspace-sidebar__icon');
    const label = link.querySelector('.app-workspace-sidebar__label');
    const marker = link.closest('nav').querySelector('.app-nav-rail__marker');
    const tile = getComputedStyle(icon, '::before');
    return {
      gap: label.getBoundingClientRect().left - icon.getBoundingClientRect().right,
      railGap: icon.getBoundingClientRect().left - marker.getBoundingClientRect().right,
      thickness: marker.getBoundingClientRect().width,
      length: parseFloat(marker.style.getPropertyValue('--nav-marker-length')),
      curve: getComputedStyle(marker).transitionTimingFunction,
      tileCurve: tile.transitionTimingFunction,
      tileTransition: tile.transitionProperty,
    };
  });
  assert.ok(linkMetrics.gap >= 6 && linkMetrics.gap <= 12 && linkMetrics.railGap >= 2);
  assert.equal(linkMetrics.thickness, 2);
  assert.equal(linkMetrics.length, currentBox.height / 2);
  assert.match(linkMetrics.curve, /cubic-bezier\(0\.22, 0\.68, 0\.28, 1\)/);
  assert.match(linkMetrics.tileCurve, /cubic-bezier\(0\.22, 0\.68, 0\.28, 1\)/);
  assert.match(linkMetrics.tileTransition, /opacity/);
  const pointerX = currentBox.x + 12;
  const pointInLink = currentBox.y + 10;
  assert.ok(currentBox.y > previousGroupEnd, 'Organization links start after the previous group');
  const pointInGap = (previousGroupEnd + currentBox.y) / 2;
  assert.equal(await page.evaluate(([x, y]) => document.elementFromPoint(x, y)?.closest('a') === null,
    [pointerX, pointInGap]), true, 'The sampled gap must be outside every link');
  const currentCenter = currentBox.y + currentBox.height / 2;
  const expectMarkerAt = (center) => page.waitForFunction(y => {
    const marker = document.querySelector('.app-workspace-sidebar .app-nav-rail__marker');
    const rail = marker.parentElement.getBoundingClientRect();
    const top = parseFloat(marker.style.getPropertyValue('--nav-marker-y'));
    const size = parseFloat(marker.style.getPropertyValue('--nav-marker-length'));
    return Math.abs(rail.top + top + size / 2 - y) < 1;
  }, center);
  await page.mouse.move(pointerX, pointInLink);
  await expectMarkerAt(currentCenter);
  await page.waitForFunction(() => {
    const icon = document.querySelector('.app-workspace-sidebar a[aria-current="page"] .app-workspace-sidebar__icon');
    const tile = getComputedStyle(icon, '::before');
    const svg = getComputedStyle(icon.querySelector('svg'));
    return tile.opacity === '1' && tile.scale === 'none' && svg.transform === 'none' && svg.scale === 'none';
  });
  await page.mouse.move(pointerX, pointInLink + 20);
  assert.equal(await markerY(), currentMarker, 'Moving inside a link keeps the capsule centered');
  await page.mouse.move(pointerX, pointInGap);
  assert.equal(await markerY(), currentMarker, 'The capsule holds its place between groups');

  const roleBox = await rail.locator('a[href="/admin/rbac"]').boundingBox();
  const roleCenter = roleBox.y + roleBox.height / 2;
  await page.mouse.move(pointerX, roleCenter);
  await page.waitForFunction(() => {
    const marker = document.querySelector('.app-workspace-sidebar .app-nav-rail__marker');
    const size = parseFloat(marker.style.getPropertyValue('--nav-marker-length'));
    const scale = parseFloat(getComputedStyle(marker).getPropertyValue('--nav-marker-scale'));
    return marker.getBoundingClientRect().height > size * scale + 2;
  });
  await expectMarkerAt(roleCenter);
  assert.equal(await currentLink.locator('.app-workspace-sidebar__icon').evaluate(
    icon => getComputedStyle(icon, '::before').opacity,
  ), '1', 'The current page keeps its icon tile when hovering another link');
  const expectCapsuleSize = (y, state) => page.waitForFunction(({ y, state }) => {
    const marker = document.querySelector('.app-workspace-sidebar .app-nav-rail__marker');
    const bounds = marker.getBoundingClientRect();
    const size = parseFloat(marker.style.getPropertyValue('--nav-marker-length'));
    const scale = parseFloat(getComputedStyle(marker).getPropertyValue('--nav-marker-scale'));
    const matchesState = state === 'hover' ? scale > 1 : scale < 1;
    return matchesState && Math.abs(bounds.height - size * scale) < 1 && Math.abs(bounds.y + bounds.height / 2 - y) < 1;
  }, { y, state });
  await expectCapsuleSize(roleCenter, 'hover');
  await page.mouse.down();
  await expectCapsuleSize(roleCenter, 'pressed');
  await page.mouse.move(currentBox.x + currentBox.width + 36, roleCenter);
  await page.mouse.up();
  await page.waitForFunction(y => {
    const marker = document.querySelector('.app-workspace-sidebar .app-nav-rail__marker');
    return parseFloat(marker.style.getPropertyValue('--nav-marker-y')) === y;
  }, currentMarker);
  await currentLink.focus();
  await page.keyboard.press('Tab');
  await sidebar.locator('a[href="/admin/persons"]:focus-visible').waitFor();
  assert.equal(await markerY(), currentMarker, 'A keyboard focus outline does not move the route marker');
  const organizationTable = page.getByRole('table', { name: 'Organizations' });
  const listedOrganizations = organizationTable.locator('tbody tr');
  await listedOrganizations.nth(24).waitFor();
  assert.equal(await listedOrganizations.count(), 25);
  assert.deepEqual(organizationRequests.at(-1), { limit: 25, offset: 0, sort: 'code', direction: 'asc', q: '' });
  assert.ok(organizationRequests.every(request => !request.legacy), 'No full organization list is requested by the overview or directory');
  const toolbar = page.locator('.admin-resource__controls');
  assert.equal((await toolbar.getByRole('button', { name: /records per page.*25/i }).locator('.app-dropdown__value').textContent()).trim(), '25');
  await assertOrganizationToolbarFits(1440);
  await assertTableHeaderSticks(1440);
  await listedOrganizations.first().click({ button: 'right' });
  await assertOrganizationActionIcons();
  await page.keyboard.press('Escape');
  assert.equal(await toolbar.locator('.app-pagination__controls button.app-button--secondary').count(), 3);
  const refreshOrganizationList = toolbar.getByRole('button', { name: 'Refresh', exact: true });
  await refreshOrganizationList.hover();
  const refreshTooltip = page.getByRole('tooltip', { name: 'Refresh', exact: true });
  await refreshTooltip.waitFor();
  const tooltipPoint = await refreshTooltip.evaluate(el => {
    const bounds = el.getBoundingClientRect();
    const x = bounds.x + bounds.width / 2;
    const y = bounds.y + bounds.height / 2;
    return { x, y, passThrough: !el.contains(document.elementFromPoint(x, y)) };
  });
  assert.ok(tooltipPoint.passThrough, 'The refresh tooltip leaves the table below available to the pointer');
  const bubble = page.locator(`[id="${await refreshTooltip.getAttribute('id')}"]`);
  await page.mouse.move(tooltipPoint.x, tooltipPoint.y, { steps: 8 });
  await bubble.waitFor({ state: 'detached' });
  await page.getByTestId('header-search-trigger').focus();
  await page.keyboard.press('Tab');
  await refreshOrganizationList.focus();
  await refreshTooltip.waitFor();
  const keyboardBubble = page.locator(`[id="${await refreshTooltip.getAttribute('id')}"]`);
  await waitForStableAppearance(page);
  assert.equal(await keyboardBubble.evaluate(el => getComputedStyle(el).opacity), '1', 'Measure the focused tooltip at full opacity');
  const tooltipContrast = await new AxeBuilder({ page }).include('.app-tooltip__bubble').withRules(['color-contrast']).analyze();
  assert.deepEqual(tooltipContrast.violations, [], 'The focused tooltip must have readable contrast');
  await keyboardBubble.evaluate(el => Promise.all(el.getAnimations().map(animation => animation.finished)));
  await keyboardBubble.evaluate(el => {
    const observer = new MutationObserver(() => {
      if (el.getAttribute('aria-hidden') !== 'true') return;
      el.getAnimations().forEach(animation => animation.pause());
      observer.disconnect();
    });
    observer.observe(el, { attributeFilter: ['aria-hidden'] });
  });
  await page.keyboard.press('Escape');
  await refreshTooltip.waitFor({ state: 'detached' });
  assert.equal(await keyboardBubble.getAttribute('aria-hidden'), 'true');
  assert.deepEqual(await keyboardBubble.evaluate(el => {
    const fade = el.getAnimations().find(animation => animation.transitionProperty === 'opacity');
    return { animated: (fade?.effect.getTiming().duration ?? 0) > 0, pointerEvents: getComputedStyle(el).pointerEvents };
  }), { animated: true, pointerEvents: 'none' });
  await keyboardBubble.evaluate(el => el.getAnimations().forEach(animation => animation.play()));
  await waitForStableAppearance(page);
  assert.equal(await keyboardBubble.count(), 0, 'Wait for the fading tooltip to leave the page before measuring contrast');
  await keyboardBubble.waitFor({ state: 'detached' });
  await page.getByTestId('header-search-trigger').focus();
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await refreshOrganizationList.hover();
  await refreshTooltip.waitFor();
  const reducedBubble = page.locator(`[id="${await refreshTooltip.getAttribute('id')}"]`);
  await page.mouse.move(0, 0);
  assert.equal(await reducedBubble.count(), 0, 'Reduced motion removes the bubble without a leave animation');
  await page.emulateMedia({ reducedMotion: null });
  await page.screenshot({ path: join(artifacts, 'organizations-desktop.png'), animations: 'disabled' });
  const pager = toolbar.getByRole('navigation', { name: 'Pagination' });
  const directoryTotal = page.getByTestId('resource-total');
  const totalWith = total => directoryTotal.and(page.getByText(`Total records: ${total}`, { exact: true }));
  await totalWith(100).waitFor();
  const jumpButton = pager.getByRole('button', { name: 'Go to page', exact: true });
  const pagerGeometry = () => toolbar.locator('.app-pagination__controls > *, .app-pagination__meta button, .app-toolbar__actions button')
    .evaluateAll(items => items.map(el => { const { x, width } = el.getBoundingClientRect(); return [x, width]; }));
  const initialPager = await pagerGeometry();
  organizationCount = 99;
  await refreshOrganizationList.click();
  await totalWith(99).waitFor();
  await pager.getByText('1 / 4', { exact: true }).waitFor();
  assert.deepEqual(await pagerGeometry(), initialPager, 'The buttons stay put when the total loses a digit');
  organizationCount = 100;
  await refreshOrganizationList.click();
  await totalWith(100).waitFor();
  await jumpButton.click();
  const jumpDialog = page.getByRole('dialog', { name: 'Go to page', exact: true });
  const jumpInput = jumpDialog.getByRole('textbox', { name: 'Page number' });
  await jumpInput.waitFor();
  assert.equal(await jumpInput.inputValue(), '1');
  await page.waitForFunction(() => document.activeElement?.getAttribute('inputmode') === 'numeric');
  const beforeJump = organizationRequests.length;
  const jumpPrevious = jumpDialog.getByRole('button', { name: 'Previous', exact: true });
  const jumpNext = jumpDialog.getByRole('button', { name: 'Next', exact: true });
  await waitForDialogMotion(jumpDialog);
  const [anchorBox, panelBox, leftBox, inputBox, rightBox] = await Promise.all(
    [jumpButton, jumpDialog, jumpPrevious, jumpInput, jumpNext].map(item => item.boundingBox()));
  assert.ok(panelBox.y >= anchorBox.y + anchorBox.height && panelBox.y < anchorBox.y + anchorBox.height + 16);
  assert.ok(Math.abs((panelBox.x + panelBox.width / 2) - (anchorBox.x + anchorBox.width / 2)) < 1);
  assert.ok(leftBox.x < inputBox.x && inputBox.x < rightBox.x && Math.abs(leftBox.y - rightBox.y) < 1);
  assert.ok(await jumpPrevious.isDisabled());
  await jumpNext.click();
  assert.equal(await jumpInput.inputValue(), '2');
  await jumpPrevious.click();
  await jumpInput.press('ArrowUp');
  assert.equal(await jumpInput.inputValue(), '2');
  await jumpInput.press('ArrowDown');
  assert.equal(await jumpInput.inputValue(), '1');
  await page.screenshot({ path: join(artifacts, 'organizations-jump.png'), animations: 'disabled' });
  await page.keyboard.press('Escape');
  await jumpDialog.waitFor({ state: 'hidden' });
  assert.equal(await jumpButton.evaluate(el => el === document.activeElement), true);
  await jumpButton.click();
  await jumpInput.fill('5');
  await jumpInput.press('Enter');
  await jumpDialog.getByText('Enter a whole number from 1 to 4.').waitFor();
  assert.equal(organizationRequests.length, beforeJump);
  await jumpInput.fill('4');
  await jumpInput.press('Enter');
  await pager.getByText('4 / 4', { exact: true }).waitFor();
  await listedOrganizations.first().getByText('Organization 025').waitFor();
  assert.equal(await organizationTable.locator('tbody').getAttribute('data-page-motion'), 'forward');
  assert.match(await organizationTable.locator('tbody').evaluate(el => getComputedStyle(el).animationName), /^app-data-table-page-in/);
  assert.equal(await organizationTable.locator('thead').evaluate(el => getComputedStyle(el).animationName), 'none');
  assert.equal(organizationRequests.at(-1).offset, 75);
  assert.deepEqual(await pagerGeometry(), initialPager, 'The range does not move adjacent controls when it gains digits');
  assert.equal(await jumpButton.evaluate(el => el === document.activeElement), true);
  await jumpButton.click();
  await jumpInput.fill('1');
  await jumpInput.press('Enter');
  await listedOrganizations.first().getByText('Organization 100').waitFor();
  assert.equal(await organizationTable.locator('tbody').getAttribute('data-page-motion'), 'backward');
  const overflowMotion = await toolbar.evaluate(async (host) => {
    const pagination = host.querySelector('nav');
    const original = Element.prototype.animate;
    const changes = [];
    const frame = () => new Promise(resolve => requestAnimationFrame(resolve));
    Element.prototype.animate = function (frames, options) {
      if (host.contains(this) && Array.isArray(frames)) {
        if (this === host && frames[0]?.height) changes.push('row');
        if (this.closest('nav') === pagination && frames[0]?.translate) changes.push('inner');
      }
      return original.call(this, frames, options);
    };
    try {
      pagination.style.inlineSize = '164px';
      for (let i = 0; i < 6; i++) await frame();
      return [...new Set(changes)];
    } finally {
      Element.prototype.animate = original;
      pagination.style.removeProperty('inline-size');
      await frame();
    }
  });
  assert.ok(overflowMotion.includes('row') && overflowMotion.includes('inner'),
    'When pagination wraps, the full toolbar and its inner regions animate');
  await waitForToolbarMotion(toolbar);
  assert.equal(await organizationTable.getByRole('columnheader', { name: 'Code' }).getAttribute('aria-sort'), 'ascending');
  const nameHeader = organizationTable.getByRole('columnheader', { name: 'Name' });
  assert.ok((await nameHeader.boundingBox()).height >= 36, 'The taller table header keeps the sort target usable');
  const sortButton = nameHeader.getByRole('button');
  await sortButton.hover();
  const [sortBounds, columnBounds] = await Promise.all([sortButton.boundingBox(), nameHeader.boundingBox()]);
  assert.ok(sortBounds.x > columnBounds.x, 'The sort button has breathing room inside the rounded header');
  assert.equal(await sortButton.evaluate(el => getComputedStyle(el).backgroundColor), 'rgba(0, 0, 0, 0)');
  await nameHeader.getByRole('button').click();
  await listedOrganizations.first().getByText('Organization 001').waitFor();
  assert.equal(await nameHeader.getAttribute('aria-sort'), 'ascending');
  assert.deepEqual(organizationRequests.at(-1), { limit: 25, offset: 0, sort: 'name', direction: 'asc', q: '' });
  await nameHeader.getByRole('button').click();
  await listedOrganizations.first().getByText('Organization 100').waitFor();
  assert.equal(await nameHeader.getAttribute('aria-sort'), 'descending');
  await assertTableHeaderSticks(1440, { restore: false });
  await toolbar.getByRole('button', { name: 'Next', exact: true }).click();
  await listedOrganizations.first().getByText('Organization 075').waitFor();
  assert.equal(organizationRequests.at(-1).offset, 25);
  assert.equal(await page.locator('.admin-resource [data-app-scroll-panel]').evaluate(el => el.scrollTop), 0);
  await toolbar.getByText('2 / 4', { exact: true }).waitFor();
  await assertPageSizeTooltip('Records per page');
  await shellAction(page, 'locale');
  await assertPageSizeTooltip('Выводить записей на странице');
  await shellAction(page, 'locale');
  await assertCompactPageSizeMenu('25');
  await page.screenshot({ path: join(artifacts, 'organizations-page-size.png'), animations: 'disabled' });
  await page.getByRole('menuitemradio', { name: '10', exact: true }).click();
  await listedOrganizations.first().getByText('Organization 100').waitFor();
  assert.equal(await listedOrganizations.count(), 10);
  assert.deepEqual(organizationRequests.at(-1), { limit: 10, offset: 0, sort: 'name', direction: 'desc', q: '' });
  const resource = page.locator('.admin-resource');
  const headerSearch = page.getByTestId('header-search-trigger');
  const organizationSearch = page.getByRole('searchbox', { name: 'Search by organization name or code' });
  const searchAll = resource.getByRole('button', { name: 'Search all', exact: true });
  const clearOrganizationSearch = () => organizationSearch.fill('');
  assert.equal(await searchAll.count(), 0);
  assert.equal(await toolbar.getByRole('searchbox').count(), 1);
  const beforeTyping = organizationRequests.length;
  await headerSearch.click();
  await organizationSearch.fill('  FIXTURE.00  ');
  await listedOrganizations.nth(8).waitFor();
  assert.equal(await listedOrganizations.count(), 9);
  assert.equal(await resource.getByText('This page only', { exact: true }).isVisible(), true);
  assert.equal(await toolbar.getByRole('button', { name: 'Next', exact: true }).count(), 0);
  assert.equal(await toolbar.getByRole('button', { name: /records per page/i }).count(), 1);
  await clearOrganizationSearch();
  await listedOrganizations.nth(9).waitFor();
  await headerSearch.click();
  assert.equal(await organizationSearch.inputValue(), '');
  await organizationSearch.fill('fixture.100');
  await resource.getByText('No matches on this page.', { exact: true }).waitFor();
  await resource.getByTestId('search-empty-global').waitFor();
  assert.equal(await searchAll.count(), 0);
  await organizationSearch.press('Enter');
  assert.equal(organizationRequests.length, beforeTyping, 'Typing and clearing a local search do not request the server');
  await organizationSearch.fill('fixture.0');
  await searchAll.click();
  await resource.getByText('Results across all organizations', { exact: true }).waitFor();
  await listedOrganizations.first().getByText('Organization 100').waitFor();
  assert.equal(await listedOrganizations.count(), 10);
  assert.equal(await directoryTotal.textContent(), 'Total records: 100');
  assert.equal(organizationRequests.length, beforeTyping + 1);
  assert.deepEqual(organizationRequests.at(-1), { limit: 10, offset: 0, sort: 'name', direction: 'desc', q: 'fixture.0' });
  assert.equal(await searchAll.count(), 0);
  assert.equal(await organizationSearch.evaluate(el => el === document.activeElement), true);
  await organizationSearch.fill('fixture.001');
  assert.equal(organizationRequests.length, beforeTyping + 1, 'Editing a server query only filters loaded results until the next submission');
  await searchAll.click();
  await resource.getByText('Results across all organizations', { exact: true }).waitFor();
  await listedOrganizations.first().getByText('Organization 100').waitFor();
  assert.equal(organizationRequests.length, beforeTyping + 2);
  assert.equal(organizationRequests.at(-1).q, 'fixture.001');
  await clearOrganizationSearch();
  await listedOrganizations.nth(9).waitFor();
  assert.equal(organizationRequests.length, beforeTyping + 3);
  assert.equal(organizationRequests.at(-1).q, '');
  await toolbar.getByRole('button', { name: /records per page.*10$/i }).click();
  await page.getByRole('menuitemradio', { name: '25', exact: true }).click();
  await listedOrganizations.nth(24).waitFor();

  const tableGeometry = (table) => table.evaluate(node => {
    const frame = node.closest('.app-table-frame');
    return {
      header: node.tHead.getBoundingClientRect().height,
      row: node.tBodies[0].rows[0].getBoundingClientRect().height,
      radius: getComputedStyle(frame).borderTopLeftRadius,
      headerPosition: getComputedStyle(node.tHead.rows[0].cells[0]).position,
    };
  });
  const organizationGeometry = await tableGeometry(organizationTable);
  for (const [resource, label, total] of [['persons', 'Persons', 2], ['accounts', 'Accounts', 60]]) {
    await navigate(`/admin/${resource}`);
    const table = page.getByRole('table', { name: label, exact: true });
    await table.locator('tbody tr').first().waitFor();
    assert.deepEqual(await tableGeometry(table), organizationGeometry);
    await directoryTotal.getByText(String(total), { exact: true }).waitFor();
    const resourceControls = page.locator('.admin-resource__controls');
    await headerSearch.waitFor();
    assert.equal(await resourceControls.getByRole('searchbox').count(), 1);
    if (total > 25) {
      await resourceControls.getByRole('button', { name: /records per page.*25/i }).waitFor();
    } else {
      assert.equal(await resourceControls.locator('.app-pagination, .app-toolbar__navigation').count(), 0);
    }
    const sortButton = table.locator('thead th button').first();
    await sortButton.click();
    assert.equal(await sortButton.locator('..').getAttribute('aria-sort'), 'ascending');
  }

  const routes = ['', 'organizations', 'persons', 'accounts', 'superadmin', 'rbac', 'modules',
    'settings', 'privacy', 'audit', 'security', 'privacy/registry'];
  for (const width of [1440, 393, 320]) {
    await page.setViewportSize({ width, height: 900 });
    for (const route of routes) {
      const path = '/admin' + (route ? '/' + route : '');
      await navigate(path);
      if (route === 'organizations') await assertOrganizationToolbarFits(width);
      if (route === 'persons') await directoryTotal.and(page.getByText('Total records: 2', { exact: true })).waitFor();
      if (route === 'audit') {
        const auditTools = page.locator('.app-layout__page:not([data-app-page-transition]) .admin-resource__controls');
        const filterForm = page.getByRole('form', { name: 'Audit filters' });
        const auditMore = auditTools.getByRole('button', { name: 'More table controls' });
        await auditTools.getByRole('searchbox', { name: 'Action', exact: true }).waitFor();
        await assertTableHeaderSticks(width, { label: 'Core audit' });
        assert.equal(await filterForm.count(), 0);
        assert.equal(await auditTools.getByRole('form').count(), 0);
        await auditMore.click();
        await filterForm.getByRole('button', { name: 'Apply filters', exact: true }).waitFor();
        assert.equal(await filterForm.getByRole('radio').count(), 3);
        assert.ok(await filterForm.isVisible());
        assert.equal(await auditMore.getAttribute('aria-expanded'), 'true');
        await waitForToolbarMotion(auditTools);
        assert.ok(await auditTools.evaluate(el => el.scrollWidth <= el.clientWidth + 1), `Audit filters fit at ${width}px`);
        if (width === 320) {
          await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
          await page.setViewportSize({ width, height: 568 });
          await waitForToolbarMotion(auditTools);
          const panel = page.locator('.admin-resource [data-app-scroll-panel]');
          await panel.evaluate(el => {
            const main = el.closest('main');
            main.scrollTop = main.scrollHeight;
          });
          assert.ok(await panel.evaluate(el => {
            const navigation = document.querySelector('.app-bottom-nav').getBoundingClientRect();
            const box = el.getBoundingClientRect();
            return box.height >= el.querySelector('[data-row-key]').getBoundingClientRect().height * 2 &&
              box.bottom <= navigation.top + 1 && document.documentElement.scrollWidth <= innerWidth + 1;
          }), 'An expanded toolbar leaves usable rows above the mobile navigation');
          await page.evaluate(() => document.documentElement.style.removeProperty('--ui-font-scale'));
          await page.setViewportSize({ width, height: 900 });
          await waitForToolbarMotion(auditTools);
        }
        await auditMore.click();
        assert.equal(await auditMore.getAttribute('aria-expanded'), 'false');
        await filterForm.waitFor({ state: 'hidden' });
        if (width === 1440) {
          await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
          await page.setViewportSize({ width: 700, height: 900 });
          const horizontal = page.getByRole('scrollbar', { name: 'Core audit' }).and(page.locator('[aria-orientation="horizontal"]'));
          const vertical = page.getByRole('scrollbar', { name: 'Core audit' }).and(page.locator('[aria-orientation="vertical"]'));
          await horizontal.waitFor();
          assert.equal(await horizontal.getAttribute('aria-controls'), await vertical.getAttribute('aria-controls'));
          const viewport = page.locator('.admin-resource [data-app-scroll-panel]');
          await vertical.press('End');
          await horizontal.press('End');
          assert.ok(await viewport.evaluate(el => el.scrollLeft > 0 && el.scrollTop > 0 &&
            Math.abs(el.scrollLeft + el.clientWidth - el.scrollWidth) <= 1 &&
            Math.abs(el.scrollTop + el.clientHeight - el.scrollHeight) <= 1 &&
            document.documentElement.scrollWidth <= innerWidth + 1));
          await horizontal.press('Home');
          await vertical.press('Home');
          assert.ok(await viewport.evaluate(el => el.scrollLeft === 0 && el.scrollTop === 0));
          for (const rail of [horizontal, vertical]) {
            const track = await rail.boundingBox();
            const thumb = await rail.locator('.app-scroll-rail__thumb').boundingBox();
            await page.mouse.move(thumb.x + thumb.width / 2, thumb.y + thumb.height / 2);
            await page.mouse.down();
            await page.mouse.move(track.x + track.width * 0.95, track.y + track.height * 0.95, { steps: 6 });
            await page.mouse.up();
          }
          assert.ok(await viewport.evaluate(el => el.scrollLeft > 0 && el.scrollTop > 0),
            'Drag both adjacent rails on the same viewport');
          await horizontal.press('Home');
          await vertical.press('Home');
          await page.evaluate(() => document.documentElement.style.removeProperty('--ui-font-scale'));
          await page.setViewportSize({ width, height: 900 });
          await horizontal.waitFor({ state: 'hidden' });
        }
      }
      if (route === 'organizations' && width === 320) {
        await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
        await assertOrganizationToolbarFits(width);
        await assertTableHeaderSticks(width);
        await page.locator('.admin-resource').getByRole('button', { name: /^Actions for / }).first().click();
        await assertOrganizationActionIcons();
        await page.keyboard.press('Escape');
        const sort = toolbar.getByRole('button', { name: 'Sort', exact: true });
        await sort.press('Enter');
        const sortDialog = page.getByRole('dialog', { name: 'Sort', exact: true });
        assert.equal(await sortDialog.getByRole('menuitemradio', { name: 'Name · Descending' }).getAttribute('aria-checked'), 'true');
        await sortDialog.getByRole('menuitemradio', { name: 'Name · Ascending' }).click();
        await sortDialog.waitFor({ state: 'detached' });
        assert.ok(await sort.evaluate(el => el === document.activeElement));
        assert.equal(organizationRequests.at(-1).sort, 'name');
        await sort.click();
        await sortDialog.getByRole('menuitemradio', { name: 'Default order' }).click();
        await sortDialog.waitFor({ state: 'detached' });
        assert.equal(organizationRequests.at(-1).sort, 'code');
        await toolbar.getByRole('button', { name: 'More table controls' }).click();
        const mobilePager = toolbar.getByRole('navigation', { name: 'Pagination' });
        await mobilePager.waitFor();
        await waitForToolbarMotion(toolbar);
        assert.ok(await mobilePager.evaluate(nav => {
          const group = nav.querySelector('.app-pagination__controls');
          const buttons = [...group.children].map(el => el.getBoundingClientRect());
          const [previous, position, next] = buttons;
          const bounds = group.getBoundingClientRect();
          const pager = nav.getBoundingClientRect();
          const dropdown = nav.querySelector('[aria-haspopup="menu"]').getBoundingClientRect();
          const gap = parseFloat(getComputedStyle(group).columnGap);
          return Math.abs(previous.left - pager.left) < 1 &&
            Math.abs(next.right - bounds.right) < 1 &&
            Math.abs(position.left - previous.right - gap) < 1 &&
            Math.abs(next.left - position.right - gap) < 1 &&
            previous.width >= 44 && next.width >= 44 &&
            Math.abs(dropdown.right - pager.right) < 1 && dropdown.width < pager.width / 2;
        }), 'At 320 px and 140% text, pagination uses the available width and keeps a compact page-size dropdown');
        const mobileNext = mobilePager.getByRole('button', { name: 'Next', exact: true });
        const mobilePrevious = mobilePager.getByRole('button', { name: 'Previous', exact: true });
        assert.ok(await mobilePrevious.isDisabled());
        const beforeMobilePaging = organizationRequests.length;
        await mobilePager.getByRole('button', { name: 'Go to page', exact: true }).click();
        await jumpInput.waitFor();
        assert.ok(await jumpDialog.evaluate(el => !el.closest('.app-dialog--anchored') &&
          el.scrollWidth <= el.clientWidth && el.getBoundingClientRect().right <= window.innerWidth),
        'The mobile jump dialog fits at 320px with enlarged text');
        await page.keyboard.press('Escape');
        await jumpDialog.waitFor({ state: 'hidden' });
        await mobileNext.click();
        await mobilePager.getByText('2 / 4', { exact: true }).waitFor();
        await mobilePrevious.click();
        await mobilePager.getByText('1 / 4', { exact: true }).waitFor();
        assert.deepEqual(organizationRequests.slice(beforeMobilePaging).map(request => request.offset), [25, 0]);
        await assertCompactPageSizeMenu('25');
        await page.getByRole('menuitemradio', { name: '100', exact: true }).click();
        await mobilePager.locator('.app-pagination__controls').waitFor({ state: 'detached' });
        await assertCompactPageSizeMenu('100');
        await page.getByRole('menuitemradio', { name: '25', exact: true }).click();
        await toolbar.getByRole('button', { name: 'Select', exact: true }).click();
        const all = toolbar.getByRole('checkbox', { name: 'Select all', exact: true });
        const rowChecks = resource.getByRole('list', { name: 'Organizations' }).getByRole('checkbox');
        await all.check();
        assert.equal(await rowChecks.count(), 25);
        assert.ok(await rowChecks.evaluateAll(checks => checks.every(check => check.checked &&
          Math.abs(check.getBoundingClientRect().x - checks[0].getBoundingClientRect().x) < 1)));
        await rowChecks.first().uncheck();
        assert.ok(await all.evaluate(el => el.indeterminate));
        await toolbar.getByRole('button', { name: 'Exit selection mode' }).click();
        await toolbar.getByRole('button', { name: 'More table controls' }).click();
        await headerSearch.click();
        await organizationSearch.fill('fixture.100');
        await resource.getByTestId('search-empty-global').waitFor();
        assert.equal(await searchAll.count(), 0);
        assert.ok((await organizationSearch.boundingBox()).width >= 60,
          'Typed text keeps usable space in the narrow search field');
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
        await page.screenshot({ path: join(artifacts, 'organizations-mobile-search.png'), animations: 'disabled' });
        await organizationSearch.press('Escape');
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await theme('light', false);
        await assertOrganizationToolbarFits(width);
        const accent = () => page.locator('html').evaluate(el => getComputedStyle(el).getPropertyValue('--accent'));
        const lightAccent = await accent();
        await theme('light', true);
        assert.notEqual(await accent(), lightAccent);
        await assertOrganizationToolbarFits(width);
        await theme('dark', false);
        await page.evaluate(() => document.documentElement.style.removeProperty('--ui-font-scale'));
        await page.emulateMedia({ reducedMotion: null });
      }
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1);
      states.push({ path, width, overflow });
    }
  }
  assert.deepEqual(commercialSessionRequests, [], 'Core administration never probes the Commercial session');

  await page.setViewportSize({ width: 320, height: 900 });
  await page.getByRole('button', { name: 'Open menu', exact: true }).click();
  await page.getByRole('dialog', { name: 'Menu', exact: true }).locator('a[href="/admin/rbac"]').click();
  await page.waitForURL((url) => url.pathname === '/admin/rbac');
  const rbacControls = page.locator('.admin-resource__controls');
  const mobileRbacMore = rbacControls.getByRole('button', { name: 'More table controls', exact: true });
  await mobileRbacMore.waitFor();
  assert.equal(await rbacControls.getByRole('button', { name: 'Assign role', exact: true }).count(), 0);
  await mobileRbacMore.click();
  assert.equal(await mobileRbacMore.count(), 1);
  await rbacControls.getByRole('button', { name: 'Revoke role', exact: true }).waitFor();
  assert.equal(await rbacControls.locator('.app-pagination, .app-toolbar__navigation').count(), 0);
  await rbacControls.getByRole('button', { name: 'Revoke role', exact: true }).click();
  const mobileRevoke = page.getByRole('dialog', { name: 'Revoke role', exact: true });
  await mobileRevoke.locator('#wb-ack').waitFor();
  await page.keyboard.press('Escape');
  await mobileRevoke.waitFor({ state: 'hidden' });
  await page.getByRole('tab', { name: 'Permission matrix', exact: true }).click();
  const permission = page.getByRole('checkbox', {
    name: 'Administrator (core.admin): Read organizations',
    exact: true,
  });
  await permission.waitFor();
  assert.equal(await permission.isVisible(), true);
  assert.equal(await permission.isDisabled(), true);
  assert.equal(await permission.isChecked(), true);
  const matrix = page.getByRole('heading', { name: 'Permission matrix', exact: true });
  assert.equal(await matrix.isVisible(), true);
  assert.equal(await page.locator('.rbac-matrix table').count(), 0);
  await headerSearch.click();
  await page.getByRole('searchbox', { name: 'Search this page' }).fill('does not exist');
  await permission.waitFor({ state: 'hidden' });
  await page.locator('.rbac-matrix').getByTestId('search-empty-global').waitFor();
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
  await page.setViewportSize({ width: 393, height: 900 });
  await navigate('/admin/persons');
  const mobileRecords = page.locator('.admin-resource').getByRole('list', { name: 'Persons' });
  const firstRecord = mobileRecords.getByRole('button', { name: 'Fixture Person A', exact: true });
  const secondRecord = mobileRecords.getByRole('button', { name: 'Fixture Person B', exact: true });
  assert.equal(await firstRecord.getAttribute('aria-expanded'), 'false');
  await firstRecord.click();
  await mobileRecords.getByRole('region', { name: 'Fixture Person A' })
    .getByText('Given name', { exact: true }).waitFor();
  await secondRecord.click();
  assert.equal(await firstRecord.getAttribute('aria-expanded'), 'false');
  assert.equal(await secondRecord.getAttribute('aria-expanded'), 'true');
  await mobileRecords.getByRole('button', { name: 'Actions for Fixture Person B' }).click();
  await page.getByRole('menuitem', { name: 'View record' }).click();
  await page.getByRole('dialog', { name: 'Details' }).waitFor();
  const offlineDialog = page.getByRole('dialog', { name: 'Details' });
  await offlineDialog.getByRole('heading', { name: `Version ${notice.version}`, exact: true }).waitFor();
  await offlineDialog.getByText(notice.text, { exact: true }).waitFor();
  const proof = offlineDialog.getByRole('textbox', { name: 'Delivery evidence reference' });
  const issue = offlineDialog.getByRole('button', { name: 'Record delivery' });
  assert.equal(await issue.isDisabled(), true);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const [width, mode, custom] of [[1440, 'light', false], [393, 'dark', false], [320, 'light', true]]) {
    await page.setViewportSize({ width, height: 900 });
    await theme(mode, custom);
    await page.waitForFunction(({ mode, custom }) => {
      const root = document.documentElement;
      return root.dataset.theme === mode && !root.hasAttribute('data-theme-changing') &&
        (root.dataset.colorMode === 'custom') === custom;
    }, { mode, custom });
    assert.equal(await offlineDialog.evaluate(node => node.scrollWidth > node.clientWidth + 1 ||
      document.documentElement.scrollWidth > innerWidth + 1), false);
    const access = await new AxeBuilder({page}).include('[role="dialog"]').analyze();
    assert.deepEqual(access.violations.map(({id}) => id), []);
    states.push({ path: '/admin/persons', width, mode, custom, offlineNotice: true });
  }
  assert.equal(noticeDeliveries, 0);
  await proof.fill('paper://synthetic');
  await page.keyboard.press('Tab');
  assert.equal(await issue.evaluate(node => node.matches(':focus-visible')), true);
  await page.keyboard.press('Enter');
  await offlineDialog.getByText('Delivery recorded', { exact: true }).waitFor();
  assert.equal(noticeDeliveries, 1);
  assert.equal(await proof.count(), 0);
  await theme('dark', false);
  await page.keyboard.press('Escape');
  await page.getByRole('dialog', { name: 'Details' }).waitFor({ state: 'hidden' });
  await page.setViewportSize({ width: 320, height: 900 });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
  const mobileDirectory = page.locator('.admin-resource');
  await mobileDirectory.getByRole('button', { name: 'More table controls' }).click();
  await mobileDirectory.getByRole('button', { name: 'Select', exact: true }).click();
  await mobileRecords.getByRole('checkbox', { name: 'Select “Fixture Person B”', exact: true }).check();
  const mobileBulk = mobileDirectory.getByRole('button', { name: /^Bulk actions/ });
  await mobileBulk.click();
  await page.getByRole('menuitemradio', { name: 'Copy IDs', exact: true }).waitFor();
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
  await page.keyboard.press('Escape');
  await mobileDirectory.getByRole('button', { name: 'Exit selection mode', exact: true }).click();
  await page.evaluate(() => document.documentElement.style.removeProperty('--ui-font-scale'));
  await page.emulateMedia({ reducedMotion: null });
  await page.setViewportSize({ width: 393, height: 900 });

  await navigate('/admin/superadmin');
  const superadmin = page.locator('.superadmin');
  await superadmin.getByRole('img', { name: 'Healthy', exact: true }).waitFor();
  await superadmin.getByText('Unhealthy', { exact: true }).waitFor();
  await superadmin.getByText('Unknown', { exact: true }).waitFor();
  const disk = superadmin.getByTestId('platform-disk');
  await disk.getByRole('heading', { name: 'Core disk', exact: true }).waitFor();
  await disk.getByText('6 GB free of 10 GB', { exact: true }).waitFor();
  assert.equal(await disk.getByRole('meter', { name: 'Used' }).getAttribute('aria-valuenow'), '40');
  assert.equal(await superadmin.locator('time').count(), 1);
  await assertHealthLayout(false);
  assert.ok(healthRequests.length >= 3);
  assert.ok(healthRequests.every(({ headers }) => !headers.authorization && !headers.cookie));
  const beforeRefresh = healthRequests.length;
  const beforeDiskRefresh = diskRequests.length;
  await superadmin.getByRole('button', { name: 'Refresh diagnostics' }).click();
  await superadmin.locator('section[aria-busy="false"]').waitFor();
  assert.equal(healthRequests.length, beforeRefresh + 3, 'Refresh requests all three public checks');
  assert.equal(diskRequests.length, beforeDiskRefresh + 1, 'Refresh reads private disk capacity once');
  assert.deepEqual(diagnosticApiCalls, []);
  assert.equal(await superadmin.getByRole('tab').count(), 0, 'There is no action for unsupported security APIs');
  await superadmin.locator('a[href="/admin/organizations"]').click();
  await page.waitForURL((url) => url.pathname === '/admin/organizations');
  await page.locator('.admin-resource').waitFor();
  await navigate('/admin/superadmin');
  await superadmin.locator('a[href="/admin/accounts"]').click();
  await page.waitForURL((url) => url.pathname === '/admin/accounts');
  const accountDirectory = page.locator('.admin-resource');
  await accountDirectory.getByRole('button', { name: 'More table controls' }).click();
  const accountPagination = accountDirectory.getByRole('navigation', { name: 'Pagination' });
  await accountPagination.getByRole('button', { name: 'Go to page', exact: true }).click();
  await jumpInput.fill('3');
  await jumpInput.press('Enter');
  await accountDirectory.getByText('Fixture Account 51', { exact: true }).waitFor();
  await accountDirectory.locator('[data-page-motion="forward"]').waitFor();
  await accountPagination.getByText('3 / 3', { exact: true }).waitFor();

  await page.setViewportSize({ width: 1440, height: 1000 });
  const accountRow = (index) => accountDirectory.locator(`[data-row-key="${accounts[index].id}"]`);
  const accountTable = accountDirectory.getByRole('table', { name: 'Accounts', exact: true });
  await accountTable.waitFor();
  assert.equal(await accountDirectory.getByRole('button', { name: 'Assign role', exact: true }).count(), 0);
  await accountRow(50).getByRole('button', { name: 'Actions for Fixture Account 51' }).click();
  const accountMenu = page.getByRole('menu', { name: 'Actions', exact: true });
  await accountMenu.getByRole('menuitem', { name: 'Account roles', exact: true }).click();
  const rolesDialog = page.getByRole('dialog', { name: 'Account roles', exact: true });
  await rolesDialog.getByText('Fixture Account 51', { exact: true }).waitFor();
  assert.equal(await rolesDialog.getByText('Account id', { exact: true }).count(), 0);
  await Promise.all([
    page.waitForRequest((request) => new URL(request.url()).pathname === `/api/core/accounts/${accounts[50].id}/roles`),
    rolesDialog.getByRole('button', { name: 'Open', exact: true }).click(),
  ]);
  await page.getByRole('dialog', { name: 'Response', exact: true }).waitFor();
  await page.keyboard.press('Escape');
  await page.getByRole('dialog', { name: 'Response', exact: true }).waitFor({ state: 'hidden' });

  await accountRow(59).getByRole('button', { name: 'Actions for Fixture Account 60' }).click();
  await accountMenu.getByRole('menuitem', { name: 'Rotate credential', exact: true }).click();
  const rotateDialog = page.getByRole('dialog', { name: 'Rotate credential', exact: true });
  const credentialPicker = rotateDialog.locator('[data-field="credentialId"] [data-dropdown-trigger]');
  await credentialPicker.click();
  await page.getByRole('menu').locator(`[data-menu-id="${machineCredential.credentialId}"]`).click();
  await rotateDialog.locator('#wb-ack').check();
  await rotateDialog.getByRole('button', { name: 'Save', exact: true }).click();
  const credentialResponse = page.getByRole('dialog', { name: 'Response', exact: true });
  await credentialResponse.getByText(fixtureSecret, { exact: true }).waitFor();
  assert.deepEqual(credentialActions, [`${credentialPath}/${machineCredential.credentialId}/rotate`]);
  await page.evaluate(() => {
    navigator.clipboard.writeText = async () => { throw new Error('Clipboard denied by fixture'); };
  });
  await credentialResponse.getByRole('button', { name: 'Copy secret key', exact: true }).click();
  await page.getByText('Could not access the clipboard.', { exact: true }).waitFor();
  await page.keyboard.press('Escape');
  await page.getByRole('dialog', { name: 'Close the window with sensitive information?' })
    .getByRole('button', { name: 'Close', exact: true }).last().click();
  await credentialResponse.waitFor({ state: 'hidden' });
  const revealedSecret = page.getByText(fixtureSecret, { exact: true });
  assert.equal(await revealedSecret.count(), 0);
  states.push('Core Accounts rotates using the public credential ID and protects the one-time secret');

  const selectionToggle = accountDirectory.getByRole('button', { name: 'Select', exact: true });
  assert.equal(await accountTable.getByRole('checkbox').count(), 0);
  const checkboxColumn = accountTable.locator('thead .app-data-table__select');
  assert.ok((await checkboxColumn.boundingBox()).width < 2);
  await selectionToggle.click();
  await page.waitForFunction(() => document.querySelector('.admin-resource thead .app-data-table__select')?.getBoundingClientRect().width > 20);
  const checkbox = (index) => accountRow(index).getByRole('checkbox');
  await checkbox(50).check();
  await checkbox(52).click({ modifiers: ['Shift'] });
  assert.equal(await checkbox(51).isChecked(), true);
  await accountRow(51).getByText('Fixture Account 52', { exact: true }).click({ modifiers: ['Control'] });
  assert.equal(await checkbox(51).isChecked(), false);
  await checkbox(50).focus();
  await page.keyboard.press('Control+a');
  assert.equal(await accountTable.locator('tbody input:checked').count(), 10);
  await checkboxColumn.evaluate(cell => {
    const host = cell.closest('.app-data-table');
    host.addEventListener('transitionstart', function capture(event) {
      if (event.target !== host || event.propertyName !== '--app-table-selection-reveal') return;
      host.removeEventListener('transitionstart', capture);
      const checkbox = cell.querySelector('input');
      cell.dataset.exitState = checkbox?.isConnected && cell.inert ? 'leaving' : 'missing';
    });
  });
  await page.keyboard.press('Escape');
  assert.equal(await accountTable.getByRole('checkbox').count(), 0);
  await checkboxColumn.locator('input').waitFor({ state: 'detached' });
  assert.equal(await checkboxColumn.getAttribute('data-exit-state'), 'leaving',
    'Exit keeps checkboxes painted but inert while the column collapses');
  assert.ok((await checkboxColumn.boundingBox()).width < 2);
  assert.equal(await selectionToggle.evaluate((button) => document.activeElement === button), true);

  await selectionToggle.click();
  await checkbox(50).check();
  await checkbox(51).check();
  const bulkActions = accountDirectory.getByRole('button', { name: /^Bulk actions/ });
  await bulkActions.waitFor();
  assert.ok(await bulkActions.evaluate(button => {
    const toolbar = button.closest('.admin-resource__controls').getBoundingClientRect();
    const bounds = button.getBoundingClientRect();
    return bounds.left >= toolbar.left && bounds.right <= toolbar.right + 1;
  }));
  await bulkActions.click();
  await page.getByRole('menuitemradio', { name: 'Disable', exact: true }).click();
  const bulkConfirm = page.getByRole('dialog', { name: 'Disable', exact: true });
  assert.deepEqual(bulkRequests, [], 'Bulk writes require confirmation');
  await bulkConfirm.getByRole('button', { name: 'Confirm', exact: true }).click();
  const bulkOutcome = page.getByRole('dialog', { name: 'Action result' });
  await bulkOutcome.getByText('Applied 1, rejected 1, unknown 0, skipped 0.', { exact: true }).waitFor();
  assert.deepEqual(bulkRequests, [accounts[50].id, accounts[51].id]);
  await page.keyboard.press('Escape');
  await bulkOutcome.waitFor({ state: 'hidden' });

  await navigate('/admin/settings');
  await page.getByRole('tab', { name: 'Feature flags', exact: true }).click();
  await page.getByRole('button', { name: 'Add feature flag', exact: true }).click();
  const codeField = page.locator('#config-flag-code');
  await codeField.fill('third.party');
  const flagHint = page.locator('#config-flag-code-hint');
  await flagHint.waitFor();
  assert.match(await flagHint.innerText(), /Core does not use this code/);
  await codeField.fill('chat.calls');
  await flagHint.waitFor({ state: 'detached' });
  await codeField.fill('');
  await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click();
  await page.getByRole('tab', { name: 'Bulk actions', exact: true }).click();
  const bulkSettings = page.getByRole('heading', { name: 'Bulk actions', exact: true });
  await bulkSettings.waitFor();
  await page.getByRole('checkbox', { name: 'Disable', exact: true }).uncheck();
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await page.getByText('The server confirmed the action.', { exact: true }).waitFor();
  assert.equal(savedBulkPolicy.accounts.includes('account.disable'), false);
  await navigate('/admin/accounts');
  await accountDirectory.getByRole('table', { name: 'Accounts', exact: true }).waitFor();
  await selectionToggle.click();
  await checkbox(50).check();
  await accountDirectory.getByRole('button', { name: /^Bulk actions/ }).click();
  assert.equal(await page.getByRole('menuitemradio', { name: 'Disable', exact: true }).count(), 0);
  await page.keyboard.press('Escape');

  await page.setViewportSize({ width: 1440, height: 1000 });
  const position = page.locator('.app-pagination-position--numeric:visible').first();
  await position.locator('button').waitFor();
  assert.ok(await position.locator('button').evaluate(el => {
    const previous = el.closest('nav').querySelector('button');
    return parseFloat(getComputedStyle(el).borderWidth) > 0 && previous.offsetHeight === el.offsetHeight;
  }));
  await navigate('/admin/rbac');
  await page.getByRole('tab', { name: 'Roles', exact: true }).click();
  await page.getByRole('row').getByText('Administrator (core.admin)', { exact: true }).waitFor();
  assert.equal(await rbacControls.locator('.app-pagination, .app-toolbar__navigation').count(), 0,
    'A short roles list has no page controls or unused navigation slot');
  assert.equal(await page.locator('.admin-tabs .app-page-header__actions button').count(), 0);
  const rbacTabs = page.getByRole('tablist', { name: 'Roles' });
  assert.ok(await rbacTabs.evaluate(tabs => {
    const page = tabs.closest('.app-page');
    const style = getComputedStyle(page);
    const contentWidth = page.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
    return Math.abs(tabs.getBoundingClientRect().width - contentWidth) < 2;
  }), 'RBAC tabs span the page width');
  const rbacMore = rbacControls.getByRole('button', { name: 'More table controls', exact: true });
  assert.equal(await rbacMore.count(), 1);
  const rbacMenu = page.getByRole('menu', { name: 'Actions', exact: true });
  const assertRbacControls = async (refreshLabel, createLabel, more) => {
    const icons = [rbacControls.getByRole('button', { name: refreshLabel, exact: true }),
      rbacControls.getByRole('button', { name: createLabel, exact: true }), more];
    const boxes = await Promise.all(icons.map(button => button.boundingBox()));
    assert.ok(boxes.every(box => box && Math.abs(box.y - boxes[0].y) < 2), 'Toolbar actions share one row');
  };
  await assertRbacControls('Refresh', 'Create', rbacMore);
  const actionLabels = async (trigger, menu) => {
    await trigger.click();
    await menu.waitFor();
    const labels = await menu.getByRole('menuitem').allTextContents();
    await page.keyboard.press('Escape');
    await menu.waitFor({ state: 'hidden' });
    return labels.map(label => label.trim());
  };
  const labels = await actionLabels(rbacMore, rbacMenu);
  await rbacMore.focus();
  await page.getByRole('tooltip').filter({ hasText: 'More table controls' }).waitFor();
  await rbacMore.press('Enter');
  for (const [label, icon] of [['Account roles', 'shield-check'], ['Assign role', 'shield-star'], ['Revoke role', 'close']]) {
    const action = rbacMenu.getByRole('menuitem', { name: label, exact: true });
    assert.equal(await action.locator(`use[href$="#${icon}"]`).count(), 1);
  }
  await rbacMenu.getByRole('menuitem', { name: 'Assign role', exact: true }).click();
  const assignDialog = page.getByRole('dialog', { name: 'Assign role', exact: true });
  await assignDialog.locator('#wb-ack').waitFor();
  await page.keyboard.press('Escape');
  await assignDialog.waitFor({ state: 'hidden' });
  await shellAction(page, 'locale');
  const russianMore = rbacControls.getByRole('button', { name: 'Ещё действия таблицы', exact: true });
  await assertRbacControls('Обновить', 'Создать', russianMore);
  const russianLabels = await actionLabels(
    russianMore,
    page.getByRole('menu', { name: 'Действия', exact: true }),
  );
  await shellAction(page, 'locale');

  const before = await buttonGeometry();
  holdRefresh = true;
  const refresh = page.locator('.admin-resource__controls').getByRole('button', { name: 'Refresh', exact: true });
  await Promise.all([
    page.waitForRequest(request => new URL(request.url()).pathname === '/api/core/roles'),
    refresh.click(),
  ]);
  await refresh.and(page.locator('[aria-busy="true"]')).waitFor();
  const pending = await buttonGeometry();
  holdRefresh = false;
  releaseRefresh?.();
  await refresh.and(page.locator('[aria-busy="true"]')).waitFor({ state: 'hidden' });
  await page.screenshot({ path: join(artifacts, 'audit-rbac-desktop.png'), animations: 'disabled' });

  const roleRow = page.getByRole('row').filter({ hasText: 'Administrator (core.admin)' });
  await roleRow.click({ button: 'right' });
  await page.getByRole('menuitem', { name: 'View record', exact: true }).waitFor();
  await page.keyboard.press('Escape');
  await page.getByRole('menuitem', { name: 'View record', exact: true }).waitFor({ state: 'hidden' });
  await roleRow.getByRole('button', { name: /^Actions for / }).click();
  await page.getByRole('menuitem', { name: 'View record', exact: true }).click();
  await page.getByRole('dialog').waitFor();
  await page.waitForFunction(() => {
    const rect = document.querySelector('[role="dialog"]')?.getBoundingClientRect();
    return rect && Math.abs(rect.y) < 1 && Math.abs(rect.height - innerHeight) < 1;
  });
  const modal = await page.getByRole('dialog').boundingBox();
  await page.screenshot({ path: join(artifacts, 'audit-json-response.png'), animations: 'disabled' });
  await page.keyboard.press('Escape');
  await page.getByRole('dialog').waitFor({ state: 'hidden' });
  await page.getByRole('button', { name: 'Create', exact: true }).click();
  const createDialog = page.getByRole('dialog');
  await waitForDialogMotion(createDialog);
  const accessibility = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();

  await page.keyboard.press('Escape');
  await navigate('/admin/modules');
  const modules = page.getByTestId('admin-modules');
  const moduleRow = name => modules.locator('[data-row-key]').filter({ hasText: name });
  await moduleRow('Alpha Tools').waitFor();
  assert.equal(await modules.locator('.app-pagination, .app-toolbar__navigation').count(), 0);
  await waitForToolbarMotion(modules.locator('.app-toolbar'));
  assert.ok(await modules.locator('.app-toolbar').evaluate(el => {
    const field = el.querySelector('.app-input__control').getBoundingClientRect();
    const actions = el.querySelector('.app-toolbar__actions').getBoundingClientRect();
    return field.width > el.clientWidth * 0.8 && Math.abs(field.top - actions.top) < 1 &&
      actions.left >= field.right && actions.left - field.right <= parseFloat(getComputedStyle(el).columnGap) + 1;
  }), 'Module search fills the space up to the refresh action');
  await page.setViewportSize({ width: 320, height: 900 });
  await moduleRow('Alpha Tools').waitFor();
  await headerSearch.click();
  const moduleSearch = page.getByRole('searchbox', { name: 'Search modules' });
  await moduleSearch.fill('  TOOLS   fixture-beta  ');
  await moduleRow('Alpha Tools').waitFor({ state: 'detached' });
  assert.ok(await moduleRow('Beta Tools').isVisible());
  await moduleSearch.fill('unmatched module');
  const moduleGlobalSearch = page.getByTestId('search-empty-global');
  await moduleGlobalSearch.waitFor();
  assert.equal(new URL(await moduleGlobalSearch.getAttribute('href'), base).searchParams.get('q'), 'unmatched module');
  await moduleSearch.press('Escape');
  await moduleRow('Alpha Tools').waitFor();

  await navigate('/admin/profile');
  const profileTabs = page.locator('.core-profile-layout .app-tabs');
  await profileTabs.waitFor();
  await page.getByRole('textbox', { name: 'Given name', exact: true }).waitFor();
  assert.match(await page.title(), /^Profile/);
  assert.ok(await profileTabs.evaluate(el => getComputedStyle(el.querySelector('.app-tabs__scroll')).scrollbarWidth === 'none'));
  const previousScale = await page.evaluate(() => {
    const style = document.documentElement.style;
    const previous = style.getPropertyValue('--ui-font-scale');
    style.setProperty('--ui-font-scale', '1.4');
    return previous;
  });
  const profileScroll = profileTabs.locator('.app-tabs__scroll');
  await profileTabs.and(page.locator('[data-overflow-right]:not([data-overflow-left])')).waitFor();
  assert.ok(await profileScroll.evaluate(el => el.scrollWidth > el.clientWidth));
  assert.equal(await profileTabs.getAttribute('data-overflow-right'), 'true');
  assert.equal(await profileTabs.getAttribute('data-overflow-left'), null);
  await profileScroll.evaluate(el => { el.scrollLeft = el.scrollWidth; });
  await profileTabs.and(page.locator('[data-overflow-left]:not([data-overflow-right])')).waitFor();
  await page.evaluate(scale => document.documentElement.style.setProperty('--ui-font-scale', scale), previousScale);

  await navigate('/admin/organizations');
  await resource.locator('[data-row-key]').first().waitFor();
  await page.locator('.app-layout__page:not([data-app-page-transition])').waitFor();
  await headerSearch.click();
  await organizationSearch.fill('fixture.100');
  const searchContext = page.getByRole('dialog', { name: 'Page actions', exact: true });
  await organizationSearch.click({ button: 'right' });
  await searchContext.getByRole('menuitem', { name: 'Select all', exact: true }).click();
  await searchContext.waitFor({ state: 'hidden' });
  assert.ok(await organizationSearch.evaluate(el => el.selectionStart === 0 && el.selectionEnd === el.value.length));
  const towardsGlobal = resource.getByTestId('search-empty-global');
  await towardsGlobal.waitFor();
  const globe = page.getByRole('banner').getByRole('link', { name: 'Global Search', exact: true });
  assert.equal(await globe.count(), 0);
  assert.equal(new URL(await towardsGlobal.getAttribute('href'), base).searchParams.get('q'), 'fixture.100');
  await towardsGlobal.click();
  await page.waitForURL(url => url.pathname === '/search' && url.searchParams.get('q') === 'fixture.100');
  await page.getByTestId('global-search-page').waitFor();
  assert.equal(await page.getByRole('combobox').and(page.getByTestId('global-search-input')).count(), 1);
  assert.equal(await page.getByRole('searchbox').count(), 0);
  assert.equal(await page.getByTestId('global-search-input').inputValue(), 'fixture.100');

  await verifyScopedCapabilities();

  const result = {
    fixtureOnly: true, states, errors, labels, russianLabels,
    buttonGeometryStable: JSON.stringify(before) === JSON.stringify(pending),
    before, pending, modal,
    createDialogViolations: accessibility.violations.map(item => ({
      id: item.id, impact: item.impact,
      targets: item.nodes.map(node => ({ selector: node.target, html: node.html })),
    })),
  };
  writeFileSync(join(artifacts, 'admin-interface.json'), JSON.stringify(result, null, 2));
  const failures = [];
  if (states.some(state => state.overflow)) failures.push('Horizontal overflow in admin pages');
  if (errors.length) failures.push(...errors);
  if (!['Account roles', 'Assign role', 'Revoke role']
    .every(label => labels.includes(label))) failures.push('Untranslated EN RBAC actions');
  if (!['Роли учётной записи', 'Назначить роль', 'Отозвать роль']
    .every(label => russianLabels.includes(label))) failures.push('Untranslated RU RBAC actions');
  if (!result.buttonGeometryStable) failures.push('Refresh changes action button geometry');
  if (modal === null || Math.abs(modal.x) > 1 || Math.abs(modal.y) > 1
    || Math.abs(modal.width - 1440) > 1 || Math.abs(modal.height - 1000) > 1) {
    failures.push('JSON response does not fill the viewport');
  }
  if (result.createDialogViolations.length) failures.push('Create dialog has accessibility violations');
  if (failures.length) throw new Error(failures.join('; '));
  console.log(`ADMIN INTERFACE PASSED: ${states.length} fixture states, canonical Superadmin links, health and errors, EN/RU actions, stable refresh buttons, mobile row accordion and menu, fullscreen result, accessible create dialog.`);
} finally {
  releaseRefresh?.();
  await browser.close();
}
