// Read-only UI regression with HTTP fixtures; this does not test server authorization.
import assert from 'node:assert/strict';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import AxeBuilder from '@axe-core/playwright';
import { launchBrowser } from './e2e-support.mjs';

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

let holdRefresh = false;
let releaseRefresh;
const diagnosticApiCalls = [];
const healthRequests = [];
const role = {
  id: 'role-a', code: 'core.admin', name: 'Administrator', isSystem: true, isProtected: true,
  description: '', createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z',
  permissions: ['core.organizations.read'],
};
const persons = [
  { id: 'person-a', displayName: 'Fixture Person A', givenName: 'Fixture', familyName: 'Person' },
  { id: 'person-b', displayName: 'Fixture Person B', givenName: 'Second', familyName: 'Person' },
];
await context.route('**/health/**', async (route) => {
  const path = new URL(route.request().url()).pathname;
  healthRequests.push({ path, headers: await route.request().allHeaders() });
  if (path === '/health/live') return route.fulfill({ json: { status: 'ok' } });
  if (path === '/health/ready') return route.fulfill({ status: 503, json: { status: 'error' } });
  return route.fulfill({ contentType: 'text/html', body: '<html></html>' });
});
await context.route('**/api/**', async route => {
  const path = new URL(route.request().url()).pathname;
  // Vite module URLs also contain /api/; only intercept actual API requests.
  if (!path.startsWith('/api/')) return route.continue();
  let data = { items: [], pagination: { total: 0, limit: 25, offset: 0 } };
  if (path === '/api/auth/login') {
    data = {
      status: 'authenticated', accessToken: 'fixture-access', refreshToken: 'fixture-refresh',
      accessExpiresAt: '2099-01-01T00:00:00Z', sessionExpiresAt: '2099-01-01T00:00:00Z',
      sessionId: 'session-a',
    };
  } else if (path === '/api/auth/me') {
    data = {
      account: { id: 'account-a', personId: null }, roles: ['core.superadmin'], permissions: [],
      locale: 'en', timezone: 'UTC', sessionId: 'session-a',
    };
  } else if (path === '/api/auth/logout') {
    return route.fulfill({ status: 204 });
  } else if (path.startsWith('/api/core/security/')) {
    diagnosticApiCalls.push(path);
    return route.fulfill({ status: 404, json: { error: { code: 'not_found' } } });
  } else if (path === '/api/core/organizations') {
    data = [];
  } else if (['/api/core/modules','/api/core/settings/system','/api/core/feature-flags'].includes(path)) {
    data = [];
  } else if (path === '/api/core/roles') {
    if (holdRefresh) await new Promise(resolve => { releaseRefresh = resolve; });
    data = { items: [role], pagination: { total: 1, limit: 25, offset: 0 } };
  } else if (path === '/api/core/permissions') {
    data = { items: [{
      id: 'permission-a', code: 'core.organizations.read', name: 'Read organizations',
      description: 'Read the directory', module: 'core',
    }] };
  } else if (path === '/api/core/roles/role-a') {
    data = role;
  } else if (path === '/api/core/persons') {
    data = { items: persons, pagination: { total: persons.length, limit: 25, offset: 0 } };
  }
  await route.fulfill({
    status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'success', data }),
  });
});

async function navigate(path) {
  await page.locator('a[href="' + path + '"]').first().evaluate(element => element.click());
  await page.waitForURL(url => url.pathname === path);
  await page.waitForLoadState('networkidle');
}

function buttonGeometry() {
  return page.locator('.admin-resource .app-page-header__actions button').evaluateAll(elements =>
    elements.map(element => {
      const rect = element.getBoundingClientRect();
      return [rect.x, rect.y, rect.width, rect.height];
    }));
}

try {
  await page.goto(base + '/admin/login');
  await page.locator('#admin-identifier').fill('fixture@example.test');
  await page.locator('#admin-password').fill('Fixture-only-not-a-real-password');
  await page.locator('form button[type=submit]').click();
  await page.waitForURL(url => url.pathname === '/admin');

  const routes = ['', 'organizations', 'persons', 'accounts', 'superadmin', 'rbac', 'modules',
    'settings', 'privacy', 'audit', 'security', 'finance'];
  for (const width of [1440, 393, 320]) {
    await page.setViewportSize({ width, height: 900 });
    for (const route of routes) {
      const path = '/admin' + (route ? '/' + route : '');
      await navigate(path);
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1);
      states.push({ path, width, overflow });
    }
  }

  await page.setViewportSize({ width: 320, height: 900 });
  await page.getByRole('button', { name: 'Open menu', exact: true }).click();
  await page.getByRole('dialog', { name: 'Menu', exact: true }).locator('a[href="/admin/rbac"]').click();
  await page.waitForURL((url) => url.pathname === '/admin/rbac');
  await page.getByRole('tab', { name: 'Permission matrix', exact: true }).click();
  const permission = page.getByRole('checkbox', { name: 'Administrator: Read organizations' });
  await permission.waitFor();
  assert.equal(await permission.isVisible(), true);
  assert.equal(await permission.isDisabled(), true);
  const matrix = page.getByRole('heading', { name: 'Role & Permission Matrix', exact: true });
  assert.equal(await matrix.isVisible(), true);
  assert.equal(await page.locator('.rbac-matrix table').count(), 0);
  await page.locator('#rbac-permission-search').fill('does not exist');
  await permission.waitFor({ state: 'hidden' });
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
  await page.keyboard.press('Escape');
  await page.getByRole('dialog', { name: 'Details' }).waitFor({ state: 'hidden' });

  await navigate('/admin/superadmin');
  const superadmin = page.locator('.superadmin');
  await superadmin.getByText('Healthy', { exact: true }).waitFor();
  await superadmin.getByText('Unhealthy', { exact: true }).waitFor();
  await superadmin.getByText('Unknown', { exact: true }).waitFor();
  assert.ok(healthRequests.length >= 3);
  assert.ok(healthRequests.every(({ headers }) => !headers.authorization && !headers.cookie));
  const beforeRefresh = healthRequests.length;
  await superadmin.getByRole('button', { name: 'Refresh status' }).click();
  await superadmin.locator('section[aria-busy="false"]').waitFor();
  assert.equal(healthRequests.length, beforeRefresh + 3, 'Refresh only requests the published health probes');
  assert.deepEqual(diagnosticApiCalls, []);
  assert.equal(await superadmin.getByRole('tab').count(), 0, 'There is no action for unsupported security APIs');
  await superadmin.locator('a[href="/admin/organizations"]').click();
  await page.waitForURL((url) => url.pathname === '/admin/organizations');
  await page.locator('.admin-resource').waitFor();
  await navigate('/admin/superadmin');
  await superadmin.locator('a[href="/admin/accounts"]').click();
  await page.waitForURL((url) => url.pathname === '/admin/accounts');
  await page.locator('.admin-resource').waitFor();

  await page.setViewportSize({ width: 1440, height: 1000 });
  await navigate('/admin/rbac');
  await page.getByRole('tab', { name: 'RBAC', exact: true }).click();
  await page.getByRole('row').getByText('Administrator', { exact: true }).waitFor();
  const actionButtons = page.locator('.admin-resource .app-page-header__actions button');
  const actionLabels = () => actionButtons.evaluateAll((buttons) =>
    buttons.map((button) => button.getAttribute('aria-label') || button.textContent.trim()));
  const labels = await actionLabels();
  await page.getByTestId('shell-locale-toggle').click();
  const russianLabels = await actionLabels();
  await page.getByTestId('shell-locale-toggle').click();

  const before = await buttonGeometry();
  holdRefresh = true;
  const refresh = page.locator('.admin-resource .app-page-header__actions').getByRole('button', { name: 'Refresh', exact: true });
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

  await page.locator('.admin-resource').getByRole('button', { name: /^Actions for / }).first().click();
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
  await page.getByRole('dialog').waitFor();
  const accessibility = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();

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
  if (!['Account roles', 'Assign role', 'Revoke role', 'Create', 'Refresh']
    .every(label => labels.includes(label))) failures.push('Untranslated EN RBAC actions');
  if (!['Роли учётной записи', 'Назначить роль', 'Отозвать роль', 'Создать', 'Обновить']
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
