// UI regression with explicit HTTP fixtures. No request reaches a real API.
import assert from 'node:assert/strict';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import ts from 'typescript';
import { join } from 'node:path';
import AxeBuilder from '@axe-core/playwright';
import { createWorkspaceSessionFixture, featureFlagsFixture, launchBrowser, navigateClientSide, shellAction, signOutCore, stableScreenshot } from './e2e-support.mjs';
const source = ts.transpileModule(readFileSync('src/modules/admin/workbench/catalog.ts', 'utf8'), {
  compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ES2022 },
}).outputText;
const { coreOperations, coreResources } = await import(
  'data:text/javascript;base64,' + Buffer.from(source).toString('base64')
);
const operatorSource = ts.transpileModule(
  readFileSync('src/modules/commercial/operator/operations.ts', 'utf8'),
  { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ES2022 } },
).outputText;
const { operatorOperations } = await import(
  'data:text/javascript;base64,' + Buffer.from(operatorSource).toString('base64')
);
const en = (
  await import(
    'data:text/javascript;base64,' +
      Buffer.from(
        ts.transpileModule(readFileSync('src/shared/i18n/workbench.ts', 'utf8'), {
          compilerOptions: { module: ts.ModuleKind.ES2022 },
        }).outputText,
      ).toString('base64')
  )
).workbenchEn;
const opEn = (
  await import(
    'data:text/javascript;base64,' +
      Buffer.from(
        ts.transpileModule(readFileSync('src/shared/i18n/operator.ts', 'utf8'), {
          compilerOptions: { module: ts.ModuleKind.ES2022 },
        }).outputText,
      ).toString('base64')
  )
).operatorEn;
const artifacts = process.env.PLATFORM_VERIFY_OUTPUT ?? 'screenshots';
const base = process.env.BASE_URL ?? 'http://localhost:5194';
const browser = await launchBrowser();
async function newFixturePage() {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.addInitScript(() => {
    localStorage.setItem('platform.locale', 'en');
    localStorage.setItem('platform.theme', 'dark');
  });
  const result = await context.newPage();
  result.on('pageerror', (e) => errors.push(e.message));
  return result;
}
let page = await newFixturePage();
const errors = [];
const calls = [];
const states = [];
const id = (n) => `01900000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const row = {
  id: id(1),
  name: 'Fixture record',
  code: 'custom.fixture',
  givenName: 'Fixture',
  familyName: 'Person',
  displayName: 'Fixture person',
  accountType: 'service',
  status: 'active',
  label: 'Fixture service',
  isSystem: false,
  isProtected: false,
  personId: id(1),
  createdAt: '2026-10-01T00:00:00Z',
  releasedAt: null,
};
const serviceCredential = {
  id: id(7),
  credentialId: id(74),
  accountId: row.id,
  scopes: ['core.persons.read'],
  expiresAt: null,
  revokedAt: null,
  createdAt: row.createdAt,
};
const authorities = [
  { id: id(81), name: 'Revoked record', status: 'revoked' },
  { id: id(82), name: 'Declared record', status: 'declared' },
  { id: id(83), name: 'Verified record', status: 'verified' },
  { id: id(84), name: 'Pending record', status: 'verification_pending' },
];
let restricted = false;
let requireStepUp = true;
let uncertainPerson = false;
function installRoutes(target) {
  let cabinetAuthenticated = false;
  const workspace = createWorkspaceSessionFixture(id(10));
  const workspacePreferences = new Map();
  return target.context().route('**/api/**', async (route) => {
  const req = route.request();
  const path = new URL(req.url()).pathname;
  if (!path.startsWith('/api/')) return route.continue();
  const method = req.method();
  const body = req.postDataJSON();
  calls.push({
    method,
    path,
    query: Object.fromEntries(new URL(req.url()).searchParams),
    body,
    authorization: req.headers().authorization ?? null,
    commercialSession: req.headers()['x-platform-commercial-session'] ?? null,
  });
  const send = (data, status = 200) => route.fulfill({ status, json: data });
  const core = (data) => send({ status: 'success', data });
  if (cabinetAuthenticated && await workspace(route)) return;
  if (path === '/api/auth/login')
    return core({
      status: 'authenticated',
      accessToken: 'core-fixture',
      refreshToken: 'core-refresh',
      accessExpiresAt: '2099-01-01T00:00:00Z',
      sessionExpiresAt: '2099-01-01T00:00:00Z',
      sessionId: id(50),
    });
  if (path === '/api/auth/me')
    return core({
      account: { id: id(1), personId: id(1) },
      roles: restricted ? [] : ['core.superadmin'],
      permissions: restricted ? ['core.rbac.read'] : [],
      locale: 'en',
      timezone: 'UTC',
      sessionId: id(50),
    });
  if (path === '/api/control/auth/browser/logout') {
    cabinetAuthenticated = false;
    return route.fulfill({ status: 204 });
  }
  if (path === '/api/auth/logout' || path === '/api/control/auth/logout')
    return route.fulfill({ status: 204 });
  if (path === '/api/control/auth/browser/login') {
    cabinetAuthenticated = true;
    return send({ status: 'authenticated' });
  }
  if (path === '/api/control/auth/login')
    return send({
      access_token: body.email.startsWith('operator') ? 'operator-fixture' : 'customer-fixture',
      refresh_token: 'fixture-refresh',
      access_expires_at: '2099-01-01T00:00:00Z',
      session_expires_at: '2099-01-01T00:00:00Z',
    });
  if (
    path === '/api/control/operator/me' &&
    req.headers().authorization !== 'Bearer operator-fixture'
  )
    return send(
      { error: { code: 'access_denied', message: 'Operator authorization required.' } },
      403,
    );
  if (path === '/api/control/operator/me')
    return send({
      user: { id: id(10), email: 'operator@example.test' },
      privacy: true,
      finance: true,
      catalog: true,
    });
  if (path === '/api/control/me' && !cabinetAuthenticated)
    return send({ error: { code: 'authentication_required', message: 'Not signed in' } }, 401);
  if (path === '/api/control/me')
    return send({
      id: id(10),
      email: 'customer@example.test',
      status: 'active',
      email_verified_at: '2026-10-01T00:00:00Z',
      last_login_at: null,
      created_at: '2026-10-01T00:00:00Z',
      updated_at: '2026-10-01T00:00:00Z',
    });
  const account = {
    id: id(1),
    code: 'fixture',
    display_name: 'Fixture account',
    legal_name: null,
    status: 'active',
    onboarding_state: 'completed',
    role: 'owner',
    created_at: '2026-10-01T00:00:00Z',
    updated_at: '2026-10-01T00:00:00Z',
    permissions: {
      read_account: true,
      view_members: true,
      manage_members: true,
      manage_ownership: true,
      manage_billing: true,
      manage_technical: true,
    },
  };
  const secondAccount = {
    ...account,
    id: id(98),
    code: 'second-fixture',
    display_name: 'Second fixture account with a longer name',
  };
  if (path === '/api/control/accounts')
    return send({ items: [account, secondAccount], total: 2, limit: 25, offset: 0 });
  if (path === '/api/control/accounts/' + id(1)) return send(account);
  if (path === '/api/control/accounts/' + id(98)) return send(secondAccount);
  if (path === '/api/control/accounts/' + id(1) + '/memberships')
    return method === 'POST'
      ? send({ id: id(2) }, 201)
      : send({ items: [], total: 0, limit: 25, offset: 0 });
  if (path === '/api/control/operator/privacy/requests')
    return send({
      items: [{ id: id(1), subject_kind: 'other', status: 'submitted', request_type: 'access' }],
      total: 1,
    });
  if (path === '/api/control/operator/privacy/incidents')
    return send({ items: [{ id: id(1), status: 'investigating' }], total: 1 });
  if (path === '/api/control/operator/compensations')
    return send({
      items: [
        {
          id: id(1),
          account_name: 'Fixture company',
          amount_minor: 125000,
          currency: 'USD',
          status: 'paid_unapplied',
          compensation_status: 'recovery_required',
          attestation_id: null,
        },
        {
          id: id(2),
          account_name: 'Review company',
          amount_minor: '42000',
          currency: 'EUR',
          status: 'paid_unapplied',
          compensation_status: 'recovery_required',
          attestation_id: id(3),
          attestation_status: 'proposed',
          proposed_by: id(20),
          external_transaction_reference: 'urn:transaction:1',
          document_reference: 'urn:document:1',
          document_sha256: 'a'.repeat(64),
        },
      ],
      total: 2,
    });
  if (
    path === '/api/control/finance/plan-change-compensations/' + id(1) &&
    method === 'POST' &&
    requireStepUp
  ) {
    requireStepUp = false;
    return send({ error: { code: 'recent_mfa_required', message: 'Step up required.' } }, 403);
  }
  if (path === '/api/control/auth/reauthenticate') return route.fulfill({ status: 204 });
  if (path.startsWith('/api/control/')) return send({ id: id(1), status: 'completed' });
  if (path === '/api/core/privacy/work-items/representation' && method === 'GET')
    return core({ items: authorities, total: authorities.length });
  if (path.includes('/privacy/work-items/'))
    return core({ items: [row, { ...row, id: id(2), name: 'Second record' }], total: 2 });
  if (method === 'GET' && path === '/api/core/privacy/erasure-cases/' + row.id + '/preflight')
    return core({ blockers: ['chat.room.sole_owner', 'device.student.session_closed'] });
  if (path === '/api/core/feature-flags') return core(featureFlagsFixture(req));
  if (path === '/api/core/modules' || path === '/api/core/settings/system')
    return core([]);
  if (path === '/api/core/persons' && method === 'POST' && uncertainPerson) {
    uncertainPerson = false;
    return send({ status: 'error', code: 'temporary_unavailable', message: 'Unavailable' }, 503);
  }
  if (path === '/api/core/persons' && restricted)
    return send({ status: 'error', message: 'denied', code: 'auth.permission_denied' }, 403);
  if (path === '/api/core/accounts' && method === 'GET' && new URL(page.url()).pathname === '/admin/audit') {
    const params = new URL(req.url()).searchParams;
    const offset = Number(params.get('offset') ?? 0);
    const limit = Number(params.get('limit') ?? 25);
    const query = params.get('q')?.toLowerCase() ?? '';
    const accounts = Array.from({ length: 101 }, (_, index) => ({
      id: id(index + 1),
      label: index === 100 ? 'Remote actor' : 'Account ' + (index + 1),
    })).filter(item => item.label.toLowerCase().includes(query));
    return core({ items: accounts.slice(offset, offset + limit), pagination: { offset, limit, total: accounts.length } });
  }
  if (path === '/api/core/accounts' && method === 'GET')
    return core({
      items: [
        row,
        { ...row, id: id(2), name: 'Second record' },
        { ...row, id: id(3), status: 'pending_approval' },
        { ...row, id: id(4), status: 'disabled' },
      ],
      total: 4,
    });
  if (path === '/api/workspace/preferences') {
    const orgId = req.headers()['x-organization-id'] ?? null;
    if (method === 'PUT' && body && typeof body.key === 'string') {
      workspacePreferences.set(body.key, {
        key: body.key,
        value: body.value ?? null,
        organizationId: orgId,
        updatedAt: '2026-01-01T00:00:00Z',
      });
    }
    const items = Array.from(workspacePreferences.values());
    return core({ preferences: Object.fromEntries(items.map((item) => [item.key, item.value])), items });
  }
  if (path === '/api/core/organizations/page' && method === 'GET') {
    const params = new URL(req.url()).searchParams;
    const limit = Number(params.get('limit') ?? 25);
    const offset = Number(params.get('offset') ?? 0);
    const rows = [row, { ...row, id: id(2), name: 'Second record' }];
    const items = Array.from(workspacePreferences.values());
    return core({
      items: rows.slice(offset, offset + limit),
      pagination: { offset, limit, total: rows.length },
      ...(params.get('restorePreferences') === '1'
        ? { workspacePreferences: { preferences: Object.fromEntries(items.map((item) => [item.key, item.value])), items } }
        : {}),
    });
  }
  if (path === '/api/core/audit-events' && method === 'GET') {
    const params = new URL(req.url()).searchParams;
    const offset = Number(params.get('offset') ?? 0);
    const limit = Number(params.get('limit') ?? 25);
    const actions = ['auth.session.refreshed', 'auth.session.device_changed'];
    const rows = [...actions, ...Array.from({ length: 24 }, (_, i) => 'fixture.' + i)].map((action, index) => ({
      id: id(index + 1), action, actorType: 'account', actorAccountId: id(1), success: true, occurredAt: row.createdAt,
    }));
    return core({ items: rows.slice(offset, offset + limit), pagination: { offset, limit, total: rows.length } });
  }
  if (
    [
      '/api/core/persons',
      '/api/core/accounts',
      '/api/core/roles',
      '/api/core/privacy/legal-holds',
    ].includes(path) &&
    method === 'GET'
  )
    return core({
      items: [row, { ...row, id: id(2), displayName: 'Second person', name: 'Second record' }],
      total: 2,
    });
  if (path === '/api/core/permissions')
    return core({
      items: [
        { code: 'core.persons.read', module: 'core', description: 'Read people' },
        { code: 'core.persons.manage', module: 'core', description: 'Manage people' },
      ],
      total: 2,
    });
  if (path.endsWith('/permissions') && method === 'GET')
    return core({ permissions: ['core.persons.read'] });
  if (path === `/api/core/accounts/${row.id}/service-credentials` && method === 'GET')
    return core([serviceCredential]);
  const memberQuery = new URL(req.url()).searchParams;
  if (path.endsWith('/members') && method === 'GET' && memberQuery.has('limit')) {
    const [limit, offset] = ['limit', 'offset'].map((key) => Number(memberQuery.get(key)));
    const rows = [row, { ...row, id: id(2), personId: id(2), name: 'Second record' }];
    return core({ items: rows.slice(offset, offset + limit), pagination: { limit, offset, total: rows.length } });
  }
  if (
    (path.endsWith('/members') ||
      path.endsWith('/contacts') ||
      path.endsWith('/roles')) &&
    method === 'GET'
  )
    return core([row, { ...row, id: id(2), personId: id(2), name: 'Second record' }]);
  return core({ ...row, ...(body && typeof body === 'object' ? body : {}), id: id(1) });
  });
}
await installRoutes(page);
const messagesSource = readFileSync('src/shared/i18n/messages/en.ts', 'utf8')
  .replace(/^import .*;$/gm, '')
  .replace(/workbench:\s*workbenchEn/, 'workbench: {}')
  .replace(/operator:\s*operatorEn/, 'operator: {}');
const messages = (
  await import(
    'data:text/javascript;base64,' +
      Buffer.from(
        ts.transpileModule(messagesSource, { compilerOptions: { module: ts.ModuleKind.ES2022 } })
          .outputText,
      ).toString('base64')
  )
).default;
function label(key) {
  return key.startsWith('operator.') ? opEn[key.split('.')[1]] : messages.admin[key.split('.')[1]];
}

async function select(field, index = 0, expectedRecords) {
  const trigger = field.locator('.app-dropdown__trigger');
  await trigger.waitFor();
  await trigger.waitFor({ state: 'visible' });
  await page.waitForFunction((el) => !el.disabled, await trigger.elementHandle());
  await trigger.click();
  const menu = page.getByRole('menu').last();
  await menu.waitFor();
  const choices = menu.locator('[role^="menuitem"]');
  if (expectedRecords) {
    await choices.first().waitFor();
    assert.equal(await choices.count(), expectedRecords.length);
    for (const record of expectedRecords)
      assert.equal(await choices.filter({ hasText: record.name }).count(), 1);
  }
  await choices.nth(index).click();
}
async function fill(op, boundRecord) {
  const dialog = page.getByRole('dialog', { name: label(op.label), exact: true });
  await dialog.waitFor();
  await page.waitForFunction(() => !document.querySelector('[role=dialog] [role=status]'));
  const selectable = op.key === 'representation.verify'
    ? [authorities[1], authorities[3]]
    : op.key === 'representation.revoke' ? [authorities[2]] : undefined;
  if (selectable) {
    assert.equal(await dialog.locator('[data-field="id"]').count(), boundRecord ? 0 : 1);
    if (boundRecord) await dialog.getByText(boundRecord.id, { exact: false }).waitFor();
  }
  for (const field of op.fields) {
    if (field.readOnly) continue;
    const box = dialog.locator(`[data-field="${field.name}"]`);
    if (!(await box.count())) continue;
    if (field.kind === 'entity' || field.source) {
      await select(box, field.name === 'representativePersonId' ? 1 : 0, field.name === 'id' ? selectable : undefined);
      if (field.kind === 'multi') await page.keyboard.press('Escape');
      continue;
    }
    if (field.kind === 'select' || field.kind === 'multi') {
      if (!field.initial) await select(box);
      continue;
    }
    if (field.kind === 'boolean') continue;
    if (field.kind === 'codes') {
      if (field.optional) continue;
      const input = box.locator('input');
      await input.fill(field.rule === 'uuid' ? id(1) : 'contact_data');
      await box.getByRole('button', { name: 'Add', exact: true }).click();
      continue;
    }
    if (
      field.optional &&
      !['subjectPersonId', 'billingProfileId', 'responseEvidenceReference'].includes(field.name)
    )
      continue;
    const input = box.locator('input').first();
    const value =
      field.rule === 'uuid'
        ? id(1)
        : field.rule === 'sha256'
          ? 'a'.repeat(64)
          : field.rule === 'urn'
            ? 'urn:fixture:document'
            : field.kind === 'email'
              ? 'person@example.test'
              : field.kind === 'datetime'
                ? field.name === 'expiresAt'
                  ? '2027-01-01T12:00'
                  : '2026-10-01T12:00'
                : field.kind === 'number'
                  ? '25'
                  : field.kind === 'date'
                    ? '2000-01-01'
                    : field.name === 'value'
                      ? 'person@example.test'
                      : field.rule === 'code'
                        ? 'fixture_code'
                        : 'Fixture value';
    await input.fill(value);
  }
  if (op.danger) await dialog.getByRole('checkbox', { name: en.confirmAction }).check();
  if (op.key === 'representation.create')
    await stableScreenshot(page, join(artifacts, 'workflows-core-form.png'));
  const count = calls.length;
  await dialog
    .getByRole('button', { name: op.method === 'GET' ? 'Open' : 'Save', exact: true })
    .click();
  if (op.key === 'commercial.propose') {
    await dialog.locator('.operator-security').waitFor();
    assert.equal(await dialog.locator('form form').count(), 0, 'Step-up must not nest forms');
    await dialog.locator('.operator-security .app-disclosure__trigger').click();
    await dialog.locator('input[type=password]').fill('Fixture-password');
    await dialog.getByRole('textbox', { name: 'Authentication code', exact: true }).fill('123456');
    const beforeStep = calls.filter(
      (c) =>
        c.method === 'POST' && c.path === '/api/control/finance/plan-change-compensations/' + id(1),
    ).length;
    await dialog.getByRole('button', { name: opEn.reauthenticate, exact: true }).click();
    await dialog.locator('.operator-security [role=status]').waitFor();
    assert.equal(
      calls.filter(
        (c) =>
          c.method === 'POST' &&
          c.path === '/api/control/finance/plan-change-compensations/' + id(1),
      ).length,
      beforeStep,
      'Step-up must not auto-submit a financial mutation',
    );
    assert.equal(
      await dialog.locator('[data-field=documentSha256] input').inputValue(),
      'a'.repeat(64),
    );
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();
    states.push('operator explicit retry after step-up preserves evidence');
  }
  await page.getByRole('dialog').locator('.app-structured-data').first().waitFor();
  assert.ok(calls.length > count, op.key + ' sent a request');
  if (selectable) {
    const target = boundRecord ?? selectable[0];
    const requests = calls.slice(count).filter((call) => call.method === 'POST');
    assert.equal(requests.length, 1);
    assert.equal(requests[0].path, '/api' + op.path.replace('{id}', target.id));
    assert.deepEqual(requests[0].body, op.key === 'representation.verify' ? {} : { reasonCode: 'fixture_code' });
  }
  if (op.key === 'erasure.preflight') {
    const requests = calls.slice(count).filter((call) => call.path.startsWith('/api/core/privacy/erasure-cases/'));
    assert.equal(requests.length, 1);
    assert.equal(requests[0].method, 'GET');
    assert.equal(requests[0].path, '/api/core/privacy/erasure-cases/' + row.id + '/preflight');
    assert.deepEqual(requests[0].query, {});
    assert.equal(requests[0].body, null);
    const response = page.getByRole('dialog');
    for (const text of [en.preflightScope, en.blockers.chat_room_sole_owner, en.blockers.device_student_session_closed])
      await response.getByText(text, { exact: true }).waitFor();
  }
  if (op.key === 'credential.rotate' || op.key === 'credential.revoke') {
    const action = op.key.split('.')[1];
    assert.ok(calls.slice(count).some((call) =>
      call.method === 'POST' &&
      call.path === `/api/core/accounts/${row.id}/service-credentials/${serviceCredential.credentialId}/${action}`,
    ), `${op.key} must submit the public credential identifier`);
  }
  assert.equal(await page.getByRole('dialog').locator('textarea').count(), 0);
  await page.keyboard.press('Escape');
  await page.getByRole('dialog').waitFor({ state: 'hidden' });
  states.push(op.key);
}
async function navigate(path, selector) {
  await navigateClientSide(page, path);
  await page.locator(selector).waitFor();
  await page.waitForFunction(() => !document.querySelector('main .app-skeleton'));
}
mkdirSync(artifacts, { recursive: true });
try {
  await page.goto(base + '/admin/login');
  await page.locator('#admin-identifier').fill('operator@example.test');
  await page.locator('#admin-password').fill('Fixture-password');
  await page.locator('form button[type=submit]').click();
  await page.waitForURL((u) => u.pathname === '/admin');
  await page.setViewportSize({ width: 5120, height: 1000 });
  await page.waitForFunction(() => {
    const shell = document.querySelector('.app-workspace-shell--has-sidebar');
    const sidebar = shell?.querySelector('.app-workspace-shell__aside')?.getBoundingClientRect();
    const main = shell?.querySelector('main')?.getBoundingClientRect();
    const header = shell?.querySelector('.app-header');
    const band = header?.getBoundingClientRect();
    const inner = header?.querySelector('.app-header__inner')?.getBoundingClientRect();
    if (!shell || !sidebar || !main || !header || !band || !inner) return false;
    const leftBand = getComputedStyle(shell, '::before');
    return Math.abs(sidebar.left - 1280) < 1 && Math.abs(main.right - 3840) < 1
      && Math.abs(band.right - innerWidth) < 1 && Math.abs(inner.right - main.right) < 1
      && leftBand.backgroundColor === getComputedStyle(header).backgroundColor
      && Math.abs(parseFloat(leftBand.blockSize) - band.height) < 1;
  });
  await page.setViewportSize({ width: 1440, height: 1000 });
  states.push('ultrawide Core sidebar and content align under a full-width header band');
  await page.evaluate(() => document.fonts.ready);
  const originalScale = await page.evaluate(() => {
    const style = document.documentElement.style;
    const scale = style.getPropertyValue('--ui-font-scale');
    style.setProperty('--ui-font-scale', '1.4');
    return scale;
  });
  const sidebarLabels = page.locator('.app-workspace-sidebar a [data-tooltip-label]');
  const clipped = await sidebarLabels.evaluateAll(labels =>
    labels.flatMap((label, index) => label.scrollWidth > label.clientWidth
      ? [{ index, title: label.textContent.trim() }] : []));
  assert.ok(clipped.length, 'Exercise truncated links in the expanded Core sidebar');
  for (const { index, title } of clipped) {
    await sidebarLabels.nth(index).hover();
    const tip = page.getByRole('tooltip', { name: title, exact: true });
    await tip.waitFor();
    assert.equal(await tip.evaluate(el => getComputedStyle(el).pointerEvents), 'none');
    await page.keyboard.press('Escape');
    await tip.waitFor({ state: 'hidden' });
  }
  await page.evaluate(scale => document.documentElement.style.setProperty('--ui-font-scale', scale), originalScale);
  states.push('clipped sidebar links reveal the full label and dismiss with Escape at 140% text');
  for (const resource of coreResources) {
    const isRegistry = ['representations', 'erasureCases', 'privacyIncidents', 'distributionConsents'].includes(resource.key);
    const path =
      resource.key === 'roles' || resource.key === 'permissions'
        ? '/admin/rbac'
        : resource.key === 'legalHolds'
          ? '/admin/privacy'
          : isRegistry
            ? '/admin/privacy/registry'
            : '/admin/' + resource.key;
    await navigate(
      path,
      resource.key === 'roles' || resource.key === 'permissions'
        ? '.admin-tabs'
        : resource.key === 'legalHolds'
          ? '.admin-tabs'
          : isRegistry
            ? '.privacy-registry'
            : '.admin-resource',
    );
    if (resource.key === 'permissions') {
      const reducedMotion = await page.evaluate(() => matchMedia('(prefers-reduced-motion: reduce)').matches);
      await page.locator('.app-tabs__tab').nth(1).click();
      if (!reducedMotion) {
        const panel = page.locator('.app-tabs__panel--enter:not([hidden])');
        await panel.waitFor();
        const enter = await panel.evaluate((el) => {
          const animation = el.getAnimations().find((item) => item.animationName?.includes('app-tab-enter'));
          return animation ? { name: animation.animationName, duration: animation.effect.getTiming().duration } : null;
        });
        assert.ok(enter && enter.duration > 0, `The tab change needs an app-tab-enter animation: ${JSON.stringify(enter)}`);
        states.push('switching role tabs animates the incoming panel');
      }
    }
    if (resource.key === 'legalHolds') await page.locator('.app-tabs__tab').nth(1).click();
    if (resource.key === 'representations') await page.locator('.app-tabs__tab').nth(0).click();
    if (resource.key === 'erasureCases') await page.locator('.app-tabs__tab').nth(1).click();
    if (resource.key === 'privacyIncidents') await page.locator('.app-tabs__tab').nth(2).click();
    if (resource.key === 'distributionConsents') await page.locator('.app-tabs__tab').nth(3).click();
    if (resource.title.startsWith('admin.')) {
      await page.locator('.admin-resource').getByRole('heading', { name: label(resource.title), exact: true }).waitFor();
    }
    await page.locator('.admin-resource tbody tr').first().waitFor();
    if (resource.create) {
      const op = coreOperations.find((o) => o.key === resource.create);
      await page
        .locator('.admin-resource__controls')
        .getByRole('button', { name: 'Create', exact: true })
        .click();
      await fill(op);
    }
    for (const key of resource.global ?? []) {
      const op = coreOperations.find((o) => o.key === key);
      await page
        .locator('.admin-resource__controls')
        .getByRole('button', { name: 'More table controls', exact: true })
        .click();
      await page
        .getByRole('menu', { name: 'Actions', exact: true })
        .getByRole('menuitem', { name: label(op.label), exact: true })
        .click();
      await fill(op);
    }
    if (resource.key === 'audit') {
      const audit = page.locator('.admin-resource tbody');
      await audit.getByText(messages.audit.actions.auth.session.refreshed).waitFor();
      await audit.getByText('auth.session.refreshed', { exact: true }).waitFor();
      const filters = page.getByRole('form', { name: 'Audit filters', exact: true });
      const picker = filters.locator('[data-field=actorAccountId]');
      const action = page.getByRole('searchbox', { name: 'Action', exact: true });
      const more = page.getByRole('button', { name: 'More table controls', exact: true });
      await action.waitFor();
      assert.equal(await more.getAttribute('aria-expanded'), 'false');
      assert.equal(await filters.count(), 0);
      const top = page.locator('.admin-resource__controls');
      const row = await top.locator('#audit-action, .app-pagination, button[aria-label="More table controls"]').evaluateAll(items =>
        items.map(el => el.getBoundingClientRect()).map(box => Math.round(box.y + box.height / 2)));
      assert.equal(row.length, 3);
      assert.equal(new Set(row).size, 1, 'Search, pagination and more actions share a row');
      await more.press('Enter');
      await filters.waitFor();
      const boxes = await filters.locator('.app-dropdown__trigger, .app-radio, button[type=submit], button[aria-label="Reset"]').evaluateAll(
        controls => controls.map(control => {
          const { top, bottom } = control.matches('input')
            ? control.closest('.app-input__control').getBoundingClientRect()
            : control.getBoundingClientRect();
          return [Math.round(top), Math.round(bottom)];
        }),
      );
      assert.equal(boxes.length, 6);
      assert.equal(new Set(boxes.map(box => box.join())).size, 1, 'Audit controls must share a baseline and height');
      assert.equal(await picker.getByRole('button').count(), 1, 'Paging stays inside the actor menu');
      const trigger = picker.getByRole('button', { name: /^Actor account/ });
      await trigger.click();
      const menu = page.getByRole('menu', { name: 'Actor account' });
      await menu.getByRole('menuitem', { name: /Load more/ }).click();
      await menu.getByRole('menuitemradio', { name: /Remote actor/ }).waitFor();
      await page.getByRole('searchbox', { name: 'Search…', exact: true }).fill('remote');
      await page.waitForFunction(() => document.querySelectorAll('[role=menuitemradio]').length === 1);
      assert.equal(calls.filter(c => c.path === '/api/core/accounts').at(-1).query.q, 'remote');
      await menu.getByRole('menuitemradio', { name: /Remote actor/ }).click();
      await picker.getByText('Remote actor', { exact: true }).waitFor();
      await trigger.click();
      await menu.getByRole('menuitemradio', { name: /^Account 1 / }).waitFor();
      await page.keyboard.press('Escape');
      await menu.waitFor({ state: 'hidden' });
      assert.match(await trigger.innerText(), /Remote actor/);
      await action.fill('auth.');
      await filters.getByRole('radio', { name: 'Success', exact: true }).check();
      await select(picker);
      await filters.getByRole('button', { name: 'Apply filters', exact: true }).click();
      await page.waitForFunction(
        () => !document.querySelector('.admin-resource__controls [aria-busy=true]'),
      );
      const request = calls.filter((c) => c.path === '/api/core/audit-events').at(-1);
      assert.equal(request.query.action, 'auth.');
      assert.equal(request.query.success, 'true');
      assert.equal(request.query.actorAccountId, id(1));
      const unfiltered = page.waitForRequest(req => {
        const url = new URL(req.url());
        return url.pathname === '/api/core/audit-events' &&
          ['actorAccountId', 'success', 'action'].every(key => !url.searchParams.has(key));
      });
      await filters.getByRole('button', { name: 'Reset', exact: true }).click();
      await unfiltered;
      assert.ok(await filters.getByRole('radio', { name: 'All', exact: true }).isChecked());
      await filters.getByRole('button', { name: 'Apply filters' }).press('Escape');
      assert.equal(await more.getAttribute('aria-expanded'), 'false');
      assert.ok(await more.evaluate(el => el === document.activeElement));
      states.push('audit authoritative filters');
    }
    for (const key of resource.actions) {
      const op = coreOperations.find((o) => o.key === key);
      if (resource.key === 'representations') {
        const target = key === 'representation.verify' ? authorities[3] : authorities[2];
        const entry = page.locator(`.admin-resource [data-row-key="${target.id}"]`);
        await entry.getByRole('button', { name: /^Actions for / }).click();
        await page.getByRole('menu').last().getByText(label(op.label), { exact: true }).click();
        await fill(op, target);
        continue;
      }
      const selectedIndex = op.key === 'account.approve' ? 2 : op.key === 'account.enable' ? 3 : 0;
      if (selectedIndex === 0 && op.blocked?.(row)) continue;
      const first = page.locator('.admin-resource tbody tr').nth(selectedIndex);
      await first.getByRole('button', { name: /^Actions for / }).click();
      await page.getByRole('menu').last().getByText(label(op.label), { exact: true }).click();
      await fill(op);
    }
  }
  await navigate('/admin/privacy', '.admin-tabs');
  await page.locator('.app-tabs__tab').nth(2).click();
  await page.locator('.wb-workflows').waitFor();
  for (const op of coreOperations.filter((o) =>
    ['representation', 'erasure', 'incident', 'distribution'].some((g) =>
      o.key.startsWith(g + '.'),
    ),
  )) {
    await page
      .locator('.wb-workflows')
      .getByRole('button', { name: label(op.label), exact: true })
      .click();
    await fill(op);
  }
  await stableScreenshot(page, join(artifacts, 'workflows-core-desktop.png'));
  for (const op of coreOperations)
    assert.ok(
      calls.some(
        (call) =>
          call.method === op.method &&
          new RegExp('^/api' + op.path.replace(/\{\w+\}/g, '[^/]+') + '$').test(call.path),
      ),
      op.key + ' has no observed request',
    );
  await navigate('/admin/persons', '.admin-resource');
  await page.locator('.admin-resource tbody tr').first().waitFor();
  restricted = true;
  await page
    .locator('.admin-resource__controls')
    .getByRole('button', { name: 'Refresh', exact: true })
    .click();
  await page.locator('.admin-resource .app-error').waitFor();
  assert.equal(await page.locator('.admin-resource tbody tr').count(), 0);
  restricted = false;
  await page
    .locator('.admin-resource__controls')
    .getByRole('button', { name: 'Refresh', exact: true })
    .click();
  await page.locator('.admin-resource tbody tr').first().waitFor();
  states.push('403 evicts warmed directory rows');
  uncertainPerson = true;
  await page
    .locator('.admin-resource__controls')
    .getByRole('button', { name: 'Create', exact: true })
    .click();
  let unknownDialog = page.getByRole('dialog');
  await unknownDialog.locator('[data-field=givenName] input').fill('Unknown');
  await unknownDialog.locator('[data-field=familyName] input').fill('Outcome');
  const beforeUnknown = calls.filter(
    (c) => c.method === 'POST' && c.path === '/api/core/persons',
  ).length;
  await unknownDialog.getByRole('button', { name: 'Save', exact: true }).click();
  await unknownDialog.getByText(en.uncertain, { exact: true }).waitFor();
  assert.equal(
    await unknownDialog.getByRole('button', { name: 'Save', exact: true }).isDisabled(),
    true,
  );
  assert.equal(
    calls.filter((c) => c.method === 'POST' && c.path === '/api/core/persons').length,
    beforeUnknown + 1,
  );
  await page.keyboard.press('Escape');
  await page.getByRole('dialog', { name: 'Unsaved changes' }).getByRole('button', { name: 'Discard changes' }).click();
  await unknownDialog.waitFor({ state: 'hidden' });
  await page
    .locator('.admin-resource__controls')
    .getByRole('button', { name: 'Create', exact: true })
    .click();
  unknownDialog = page.getByRole('dialog');
  await unknownDialog.getByText(en.uncertain, { exact: true }).waitFor();
  assert.equal(
    await unknownDialog.getByRole('button', { name: 'Save', exact: true }).isDisabled(),
    true,
  );
  await page.keyboard.press('Escape');
  await page.getByRole('dialog').waitFor({ state: 'hidden' });
  states.push('uncertain write requires review even after reopening');
  await signOutCore(page);
  await navigateClientSide(page, '/login');
  await page.locator('#login-email').fill('customer@example.test');
  await page.locator('#login-password').fill('Fixture-password');
  await page.locator('#login-password').press('Enter');
  await page.waitForURL((u) => u.pathname === '/cabinet');
  await page.getByRole('link', { name: /Fixture account/ }).first().click();
  const switchAccount = page.getByRole('button', { name: 'Switch account Fixture account', exact: true });
  const accountPicker = page.getByRole('dialog', { name: 'Switch account', exact: true });
  const desktopViewport = page.viewportSize();
  await page.setViewportSize({ width: 320, height: 740 });
  const fontScale = await page.evaluate(() => {
    const style = document.documentElement.style;
    const previous = style.getPropertyValue('--ui-font-scale');
    style.setProperty('--ui-font-scale', '1.4');
    return previous;
  });
  await switchAccount.press('Enter');
  const currentAccount = accountPicker.locator('a[aria-current="page"]');
  await currentAccount.waitFor();
  assert.equal(await currentAccount.getAttribute('href'), '/accounts/' + id(1));
  assert.equal(await accountPicker.evaluate((dialog) => dialog.scrollWidth > dialog.clientWidth), false);
  await page.keyboard.press('Escape');
  await accountPicker.waitFor({ state: 'hidden' });
  assert.equal(await switchAccount.evaluate((button) => button === document.activeElement), true);
  await switchAccount.press('Enter');
  await accountPicker.locator('a[href="/accounts/' + id(98) + '"]').press('Enter');
  await page.waitForURL((url) => url.pathname === '/accounts/' + id(98));
  await accountPicker.waitFor({ state: 'hidden' });
  await page.evaluate((value) => {
    if (value) document.documentElement.style.setProperty('--ui-font-scale', value);
    else document.documentElement.style.removeProperty('--ui-font-scale');
  }, fontScale);
  await page.setViewportSize(desktopViewport);
  states.push('commercial.account-picker-shares-cabinet-links');
  await navigateClientSide(page, '/accounts/' + id(1) + '/members');
  await page.getByRole('button', { name: opEn.addExisting, exact: true }).waitFor();
  await page.getByRole('button', { name: opEn.addExisting, exact: true }).click();
  await page.locator('#membership-existing-user').fill(id(2));
  await page.getByRole('dialog').getByRole('checkbox', { name: en.confirmAction }).check();
  await stableScreenshot(page, join(artifacts, 'workflows-direct-membership.png'));
  await page.getByRole('dialog').getByRole('button', { name: 'Add', exact: true }).click();
  await page.getByRole('dialog').waitFor({ state: 'hidden' });
  const membership = calls.find(
    (c) => c.method === 'POST' && c.path === '/api/control/accounts/' + id(1) + '/memberships',
  );
  assert.deepEqual(membership.body, { user_id: id(2), role: 'technical' });
  assert.equal(membership.authorization, null);
  assert.equal(membership.commercialSession, '1');
  states.push('commercial.direct-membership');
  const notification = page.locator('.app-toast--success').last();
  const transition = await notification.evaluateHandle((element) => ({
    frames: new Promise((resolve) => {
      const opacity = [];
      function sample() {
        if (!element.isConnected) {
          resolve(opacity);
          return;
        }
        if (element.classList.contains('toast-leave-to')) opacity.push(Number(getComputedStyle(element).opacity));
        requestAnimationFrame(sample);
      }
      requestAnimationFrame(sample);
    }),
  }));
  try {
    await notification.getByRole('button', { name: 'Dismiss notification', exact: true }).click();
    const opacity = await transition.evaluate(({ frames }) => frames);
    assert.ok(opacity.length > 0, 'Expected a frame while the notification moves out');
    assert.ok(opacity.every((value) => value === 1), 'Notification must stay opaque and readable while leaving');
  } finally {
    await transition.dispose();
  }
  states.push('success notification stays readable throughout its dismissal');
  await navigate('/operator', 'main .app-error');
  assert.equal(await page.locator('#operator-email').count(), 0);
  assert.equal(calls.filter((c) => c.path === '/api/control/operator/me').length, 0);
  states.push('customer without operator rights stays in the same shell and sees access denied');
  const customerPage = page;
  page = await newFixturePage();
  await installRoutes(page);
  await page.goto(base + '/operator');
  await page.locator('#operator-email').waitFor();
  await page.locator('#operator-email').fill('operator@example.test');
  await page.locator('#operator-password').fill('Fixture-password');
  await page.locator('.app-sign-in button[type=submit]').click();
  await page.locator('.operator-console__tabs').waitFor();
  const operatorMain = page.getByRole('main');
  const operatorCommands = {
    resolve: [id(1), 'check'],
    event: [id(1), 'plus'],
    close: [id(1), 'lock'],
    current: [id(2), 'info'],
    propose: [id(1), 'file-text'],
    approve: [id(2), 'check-circle'],
    reject: [id(2), 'close'],
  };
  for (const [tab, keys] of [
    ['requests', ['intake', 'resolve']],
    ['incidents', ['detect', 'event', 'close']],
    ['compensations', ['current', 'propose', 'approve', 'reject']],
  ]) {
    const tabs = page.locator('.operator-console__tabs');
    const target = { name: opEn[tab], exact: true };
    await tabs.getByRole('tab', target).click();
    await tabs.getByRole('tab', { ...target, selected: true }).waitFor();
    for (const key of keys) {
      const op = operatorOperations.find((o) => o.key === 'commercial.' + key);
      if (operatorCommands[key]) {
        const [row, icon] = operatorCommands[key];
        await operatorMain.locator(`[data-row-key="${row}"]`).getByRole('button', { name: /^Actions for / }).click();
        const command = page.getByRole('menuitem', { name: opEn[key], exact: true });
        const glyph = await command.locator('svg[aria-hidden="true"] use').getAttribute('href');
        assert.equal(glyph.split('#').at(-1), icon, key);
        await command.click();
      } else {
        await operatorMain.getByRole('button', { name: opEn[key], exact: true }).first().click();
      }
      await fill(op);
    }
  }
  // Closing the result dialog reloads the registry asynchronously.
  await operatorMain.locator(`[data-row-key="${id(1)}"]`).filter({ hasText: '$1,250.00' }).waitFor();
  await operatorMain.locator(`[data-row-key="${id(2)}"]`).filter({ hasText: '€420.00' }).waitFor();
  assert.ok((await operatorMain.innerText()).includes('$1,250.00'));
  assert.ok((await operatorMain.innerText()).includes('€420.00'));
  await stableScreenshot(page, join(artifacts, 'workflows-commercial-desktop.png'));
  const operatorCalls = calls.filter(
    (c) => c.path.includes('/operator/') || c.path.includes('/finance/'),
  );
  assert.ok(operatorCalls.every((c) => c.authorization === 'Bearer operator-fixture'));
  for (const width of [320, 393, 768, 1440]) {
    await page.setViewportSize({ width, height: 1000 });
    const overflow = await page.evaluate(() => {
      const { clientWidth, scrollWidth } = document.documentElement;
      if (scrollWidth <= clientWidth + 1) return [];
      return Array.from(document.querySelectorAll('body *'))
        .filter((element) => element.getBoundingClientRect().right > clientWidth + 1)
        .slice(0, 12)
        .map((element) => element.getAttribute('class') || element.tagName);
    });
    assert.deepEqual(overflow, [], `Commercial operator viewport overflow at ${width}px`);
  }
  await page.setViewportSize({ width: 393, height: 1000 });
  await stableScreenshot(page, join(artifacts, 'workflows-commercial-mobile.png'));
  const accessibility = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
    .analyze();
  assert.deepEqual(accessibility.violations, []);
  await shellAction(page, 'logout', opEn.signOut);
  await page.locator('.app-sign-in').waitFor();
  await page.context().close();
  page = customerPage;
  await page.bringToFront();
  await navigateClientSide(page, '/accounts/' + id(1) + '/members');
  await page.getByText('No members yet.', { exact: true }).waitFor();
  assert.equal(await page.getByRole('button', { name: 'More table controls', exact: true }).count(), 0);
  await page.getByRole('button', { name: opEn.addExisting, exact: true }).waitFor();
  assert.equal(new URL(page.url()).pathname, '/accounts/' + id(1) + '/members');
  states.push('operator logout preserves the independent customer session');
  assert.deepEqual(errors, []);
  writeFileSync(
    join(artifacts, 'workflows-results.json'),
    JSON.stringify(
      {
        fixtureOnly: true,
        passed: true,
        states,
        calls: calls.map(({ method, path }) => ({ method, path })),
        coreOperations: coreOperations.length + coreResources.length,
        commercialOperations: operatorOperations.length + 1,
        violations: 0,
      },
      null,
      2,
    ),
  );
  console.log(
    JSON.stringify({
      fixtureOnly: true,
      passed: true,
      states: states.length,
      coreOperations: coreOperations.length + coreResources.length,
      commercialOperations: 10,
    }),
  );
} catch (error) {
  await page.screenshot({ path: join(artifacts, 'workflows-failure.png') });
  writeFileSync(
    join(artifacts, 'workflows-failure.json'),
    JSON.stringify({ states, errors, lastCalls: calls.slice(-8) }, null, 2),
  );
  throw error;
} finally {
  await browser.close();
}
