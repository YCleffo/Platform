import { createHmac, randomUUID } from 'node:crypto';
import { chromium } from 'playwright';
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { waitForVerificationToken } from '../../../scripts/test-support/mailpit.mjs';

export { waitForMailToken, waitForVerificationToken } from '../../../scripts/test-support/mailpit.mjs';

export function redactBrowserFailure(message, password = process.env.E2E_PASSWORD) {
  const safe = message.replace(/([?#&](?:ticket|token)=)[^\s&#"']+/gi, '$1[redacted]');
  return password ? safe.replaceAll(password, '[redacted]') : safe;
}

export function workspaceFixture(availableModules, organizations = [], notificationsAvailable = true) {
  return {
    context: { organizations, availableModules, notificationsAvailable },
    capabilities: {
      modules: Object.fromEntries(availableModules.map((code) => [code, true])),
      features: {
        'chat.calls.audio': false,
        'chat.calls.video': false,
        'activity.platform-typing': availableModules.includes('activity'),
      },
      limits: {},
    },
  };
}

export function featureFlagsFixture(request, items = []) {
  const include = new URL(request.url()).searchParams.get('include');
  if (include === null) return items;
  assert.equal(include, 'knownCodes');
  return { items, knownCodes: ['chat.calls'] };
}

// Chromium rejects a numeric WebAuthn RP ID even on a secure loopback origin.
export function passkeyOrigin() {
  const origin = new URL(process.env.BASE_URL ?? 'http://localhost:5173');
  if (origin.hostname === '127.0.0.1' || origin.hostname === '[::1]') origin.hostname = 'localhost';
  return origin.origin;
}

export async function mockDefaultBranding(context) {
  await context.route('**/api/branding', (route) =>
    route.fulfill({ json: { data: { name: 'Platform', favicon: null } } }),
  );
}

// Fixture-only dashboards must not probe a running backend outside their /api routes.
export async function blockDashboardHealthRequests(context) {
  await context.route('**/health/**', (route) => route.abort('connectionrefused'));
}

export async function mockCommercialGuest(context) {
  await mockDefaultBranding(context);
  await context.route('**/api/control/site-analytics', (route) =>
    route.fulfill({ json: { items: [] } }),
  );
  await context.route('**/api/control/catalog/plans', (route) =>
    route.fulfill({ json: { plans: [] } }),
  );
  await context.route('**/api/control/me', (route) =>
    route.fulfill({
      status: 401,
      json: { error: { code: 'authentication_required', message: 'Authentication required.' } },
    }),
  );
}

/** HTTP fixture for a verified personal account. Register only for isolated UI scenarios. */
export function createWorkspaceSessionFixture(platformUserId) {
  const account = { id: randomUUID(), personId: randomUUID(), platformUserId };
  const issued = new Set();
  const sessions = new Map();
  const expiry = '2099-01-01T00:00:00Z';
  return async (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname;
    const method = request.method();
    const headers = request.headers();
    const tab = headers['x-platform-browser-tab'];
    const reply = async (json) => {
      await route.fulfill({ json });
      return true;
    };
    const core = (data) => reply({ status: 'success', data });
    if (method === 'POST' && ['/api/control/me/workspace-login', '/api/auth/workspace-login'].includes(path)) {
      assert.equal(headers['x-platform-expected-control-user'], platformUserId);
      assert.match(tab, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
      assert.deepEqual(request.postDataJSON(), {});
      if (path === '/api/control/me/workspace-login') {
        assert.equal(headers['x-platform-commercial-session'], '1');
        assert.equal(headers.authorization, undefined);
        issued.add(tab);
        return reply({ status: 'issued' });
      }
      assert.ok(issued.delete(tab), 'Exchange requires a login issued for this tab');
      const sessionId = randomUUID();
      const tokens = {
        sessionId, accessToken: randomUUID(), refreshToken: randomUUID(),
        accessExpiresAt: expiry, sessionExpiresAt: expiry,
      };
      const identity = {
        account, sessionId, roles: ['core.member'], permissions: ['workspace.use'], locale: null, timezone: 'UTC',
      };
      sessions.set(tab, { ...tokens, identity });
      return core({ status: 'authenticated', tokenType: 'Bearer', ...tokens });
    }
    if (method === 'POST' && path === '/api/auth/refresh' && request.postDataJSON()?.browserSession && sessions.has(tab)) {
      return core(sessions.get(tab));
    }
    const session = [...sessions.values()].find((item) => headers.authorization === `Bearer ${item.accessToken}`);
    if (!session) return false;
    if (method === 'POST' && path === '/api/auth/logout') {
      sessions.delete(tab);
      await route.fulfill({ status: 204 });
      return true;
    }
    if (method !== 'GET') return false;
    if (path === '/api/auth/me') return core(session.identity);
    if (path === '/api/auth/me/profile') return core({
      person: {
        id: account.personId, givenName: 'UI', familyName: 'Fixture', middleName: null,
        displayName: 'UI Fixture', birthDate: null, jobTitle: null,
      },
      avatarBase64: null,
    });
    if (path === '/api/auth/me/settings') return core({
      schema_version: 2,
      settings: {
        interface: { animations: true, transparency: true },
        notifications: { browser: true, sound: true, email: false },
        privacy: { show_online_status: false },
      },
    });
    const workspace = workspaceFixture(['workspace'], [], false);
    if (path === '/api/auth/me/capabilities') return core(workspace.capabilities);
    if (path === '/api/workspace/context') return core(workspace.context);
    if (path === '/api/auth/me/privacy/collection-notices') return core({ items: [] });
    if (path === '/api/workspace/preferences') return core({ items: [], preferences: {} });
    return false;
  };
}

export async function mockSignedInCommercialUi(context) {
  const platformUserId = '01900000-0000-7000-8000-000000000001';
  const workspace = createWorkspaceSessionFixture(platformUserId);
  await mockDefaultBranding(context);
  await context.route('**/api/**', async (route) => {
    if (!(await workspace(route))) await route.fallback();
  });
  await context.route('**/api/control/me', (route) => route.fulfill({
    json: {
      id: platformUserId,
      email: 'controls@example.test',
      status: 'active',
      email_verified_at: '2026-01-01T00:00:00Z',
      last_login_at: null,
      created_at: '2026-01-01T00:00:00Z',
      updated_at: '2026-01-01T00:00:00Z',
    },
  }));
}

/** Exercise the real menu button and option; no DOM assignments or native select shortcuts. */
export async function selectDropdown(page, id, value) {
  const trigger = page.locator(`[id="${id}"]`);
  await trigger.waitFor();
  if ((await trigger.getAttribute('aria-expanded')) !== 'true') await trigger.click();
  await page.getByRole('menu').and(page.locator(`[id="${id}-menu"]`))
    .locator(`[data-menu-id="${value}"]`).click();
}

export async function verifyBottomNavigationSettings(screen, original, removedRoute) {
  const section = screen.locator('[data-settings-section-link="settings-bottom-nav"]:visible');
  const touch = await screen.evaluate(() => navigator.maxTouchPoints > 0);
  const activate = (item) => (touch ? item.tap() : item.click());
  const bar = screen.locator('.app-bottom-nav');
  const order = () => bar.locator('a').evaluateAll((links) => links.map((link) => link.getAttribute('href')));
  await bar.locator('a[href="' + original[0] + '"]').waitFor();
  assert.equal(await screen.locator('.app-header').count(), 1);
  assert.equal(await bar.count(), 1);
  assert.deepEqual(await order(), original);
  const sizes = await bar.locator('a').evaluateAll((links) => links.map((link) => {
    const { width, height } = link.getBoundingClientRect();
    return { width, height };
  }));
  for (const { width, height } of sizes) assert.ok(width >= 44 && height >= 44, JSON.stringify({ width, height }));
  await activate(section);
  const rows = screen.locator('.sortable__item');
  await rows.first().waitFor();
  const assertRowsFit = async () => {
    const clipped = await rows.evaluateAll((items) => items.some((item) => {
      const row = item.getBoundingClientRect();
      const list = item.parentElement.getBoundingClientRect();
      return row.left < list.left - 1 || row.right > list.right + 1 ||
        [...item.children].some((child) => {
          const box = child.getBoundingClientRect();
          return box.left < row.left - 1 || box.right > row.right + 1;
        });
    }));
    assert.equal(clipped, false, 'Every action, label and position fits inside its navigation row');
  };
  await assertRowsFit();
  const remaining = original.filter((_, position) => position !== 1);
  assert.equal(await rows.locator('.sortable__index, .app-icon-button').count(), 0);
  const picker = screen.locator('#bottom-navigation-edit');
  const option = screen.locator(`#bottom-navigation-edit-menu [data-menu-id="${removedRoute}"]`);
  await activate(picker);
  assert.equal(await option.getAttribute('aria-checked'), 'true');
  await activate(option);
  assert.equal(await option.getAttribute('aria-checked'), 'false');
  assert.deepEqual(await order(), remaining);
  const focusIsOn = (row) => row.locator('.sortable__handle').evaluate((el) => el === document.activeElement);
  await screen.keyboard.press('Escape');
  await screen.waitForFunction(() => document.activeElement?.id === 'bottom-navigation-edit');
  await activate(picker);
  await activate(option);
  assert.equal(await option.getAttribute('aria-checked'), 'true');
  await screen.keyboard.press('Escape');
  await screen.waitForFunction(() => document.activeElement?.id === 'bottom-navigation-edit');
  const restored = [...remaining, original[1]];
  assert.deepEqual(await order(), restored);
  await rows.first().locator('.sortable__handle').press('Alt+ArrowDown');
  assert.equal(await focusIsOn(rows.nth(1)), true);
  assert.equal(await screen.locator('.sortable + span + [role=status]').innerText().then(text => text.includes('2')), true);
  assert.equal(await screen.getByRole('tooltip').count(), 0);
  const reordered = [restored[1], restored[0], ...restored.slice(2)];
  assert.deepEqual(await order(), reordered);
  assert.equal(await bar.locator('a[aria-current="page"]').getAttribute('href'), '/settings');
  assert.ok(await screen.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
  await screen.reload();
  await rows.first().waitFor();
  assert.deepEqual(await order(), reordered);
  await assertRowsFit();
  await screen.setViewportSize({ width: 1366, height: 850 });
  await screen.locator('.app-workspace-sidebar__nav:visible').waitFor();
  const desktop = screen.locator('.app-workspace-sidebar__group').first().locator('a');
  assert.deepEqual(await desktop.evaluateAll((links) => links.map((link) => link.getAttribute('href'))), original,
    'Customizing the phone leaves desktop links unchanged');
  await screen.locator('.app-settings-section__actions .app-icon-button').click();
  assert.deepEqual(await order(), original);
}

export function localDateTime(instant, timezone) {
  const parts = Object.fromEntries(
    new Intl.DateTimeFormat('en-CA', {
      timeZone: timezone,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    })
      .formatToParts(new Date(instant))
      .map(({ type, value }) => [type, value]),
  );
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

export async function holdBrowserResponse(page, pathname, sendRequest) {
  const cdp = await page.context().newCDPSession(page);
  // Pause delivery only after the browser has sent the request with its own cookies and headers.
  await cdp.send('Fetch.enable', {
    patterns: [{ urlPattern: `*${pathname}`, requestStage: 'Response' }],
  });
  const [[response]] = await Promise.all([
    once(cdp, 'Fetch.requestPaused', { signal: AbortSignal.timeout(15_000) }),
    sendRequest(),
  ]);
  return {
    status: response.responseStatusCode,
    async release() {
      await cdp.send('Fetch.disable');
      await cdp.detach();
    },
  };
}

export async function waitForStableAppearance(page) {
  // Closing a dialog restores focus while the backdrop and a new tooltip can
  // both be fading. Measure the actual tooltip, including its final contrast.
  await page.waitForFunction(() => {
    if (document.documentElement.hasAttribute('data-theme-changing')) return false;
    if (document.querySelector('.dialog-enter-active, .dialog-leave-active, .app-tooltip__bubble--leaving')) return false;
    return [...document.querySelectorAll('.app-tooltip__bubble')].every(
      bubble => bubble.getAnimations().length === 0,
    );
  });
}

export async function stableScreenshot(page, path) {
  await waitForStableAppearance(page);
  await page.screenshot({ path, animations: 'disabled' });
}

export function totp(secret, counter = Math.floor(Date.now() / 30000)) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  const bits = [...secret].map((c) => alphabet.indexOf(c).toString(2).padStart(5, '0')).join('');
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const bytes = Buffer.alloc(8); bytes.writeBigUInt64BE(BigInt(counter));
  const mac = createHmac('sha1', key).update(bytes).digest();
  return String((mac.readUInt32BE(mac.at(-1) & 15) & 0x7fffffff) % 1000000).padStart(6, '0');
}

export function totpFactory(secret) {
  let lastCounter = 0;
  return async () => {
    const counter = Math.max(Math.floor(Date.now() / 30_000), lastCounter + 1);
    const readyAt = counter * 30_000 + 250;
    if (readyAt > Date.now()) await new Promise((resolve) => setTimeout(resolve, readyAt - Date.now()));
    lastCounter = counter;
    return totp(secret, counter);
  };
}

export async function virtualPasskey(page) {
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('WebAuthn.enable');
  const { authenticatorId } = await cdp.send('WebAuthn.addVirtualAuthenticator', {
    options: {
      protocol: 'ctap2',
      transport: 'internal',
      hasResidentKey: true,
      hasUserVerification: true,
      isUserVerified: true,
      automaticPresenceSimulation: true,
    },
  });
  return { cdp, authenticatorId };
}

export async function setupAuthenticator(page) {
  await page.getByRole('button', { name: 'Connect authenticator', exact: true }).click();
  const setup = dialog(page, 'Connect authenticator');
  const secret = setup.getByTestId('authenticator-setup-secret');
  await secret.waitFor();
  const nextCode = totpFactory((await secret.textContent()).trim());
  await setup.locator('#totp-code').fill(await nextCode());
  await setup.getByRole('button', { name: 'Confirm code', exact: true }).click();
  const recovery = page.getByRole('dialog', { name: 'Recovery codes', exact: true });
  await recovery.getByRole('button', { name: 'I saved the codes', exact: true }).click();
  await recovery.waitFor({ state: 'hidden' });
  return nextCode;
}

export async function launchBrowser(options = {}) {
  const args = process.env.E2E_RUNTIME === 'isolated-ci' ? ['--ignore-certificate-errors'] : [];
  if (process.env.E2E_RUNTIME === 'isolated-ci' && process.env.E2E_LOOPBACK_ALIAS === '1') {
    // Chromium resolves the disposable host itself. System proxies cannot reach the local stack.
    args.push('--host-resolver-rules=MAP e2e.platform.test 127.0.0.1', '--no-proxy-server');
  }
  for (const channel of ['chrome', 'msedge']) {
    try {
      return await chromium.launch({
        channel,
        headless: true,
        ...options,
        args: [...args, ...(options.args ?? [])],
      });
    } catch {
      // try next channel
    }
  }
  return chromium.launch({
    headless: true,
    ...options,
    args: [...args, ...(options.args ?? [])],
  });
}

export async function registerAndVerify({ api, mailpit, email, password }) {
  const registered = await fetch(`${api}/api/control/auth/register`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email }),
  });
  if (registered.status !== 202)
    throw new Error(`Register ${email} failed: HTTP ${registered.status}`);
  const token = await waitForVerificationToken(mailpit, email);
  const verified = await fetch(`${api}/api/control/auth/verify`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token, password }),
  });
  if (verified.status !== 200) throw new Error(`Verify ${email} failed: HTTP ${verified.status}`);
}

export async function submitLogin(page, email, password) {
  await page.fill('#login-email', email);
  await page.fill('#login-password', password);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await page.waitForURL((url) => url.pathname !== '/login', { timeout: 20_000 });
}

export async function createCommercialAccount(page, code, name) {
  const openBtn = page
    .locator('[data-testid="cabinet-create-account"], button:has-text("Create account")')
    .first();
  await openBtn.waitFor({ state: 'visible', timeout: 5000 });
  const createDialog = page
    .locator('[role="dialog"]')
    .filter({ hasText: 'New account' });
  for (let attempt = 0; attempt < 3; attempt++) {
    if (await createDialog.isVisible()) break;
    await openBtn.click().catch(() => {});
    try {
      await createDialog.waitFor({ state: 'visible', timeout: 2000 });
      break;
    } catch {
      // Retry click if dialog hasn't opened yet
    }
  }
  await createDialog.waitFor({ state: 'visible', timeout: 5000 });
  await createDialog.locator('#account-code').fill(code);
  await createDialog.locator('#account-name').fill(name);
  await createDialog.locator('button', { hasText: 'Create account' }).first().click();
  try {
    await createDialog.waitFor({ state: 'hidden', timeout: 20_000 });
  } catch (error) {
    const messages = await createDialog.locator('[role="alert"]').allTextContents();
    throw new Error(
      `Create account did not complete: ${messages.join('; ') || 'no API error displayed'}`,
      {
        cause: error,
      },
    );
  }

  const link = page.locator('a[href^="/accounts/"]').filter({ hasText: name }).first();
  await link.waitFor({ state: 'visible', timeout: 20_000 });
  const href = await link.getAttribute('href');
  if (href === null) throw new Error(`Account link for ${name} has no href.`);
  return href.split('/').pop();
}

export async function navigateClientSide(page, path) {
  await page.evaluate((target) => {
    window.history.pushState({}, '', target);
    window.dispatchEvent(new PopStateEvent('popstate'));
  }, path);
}

export function studentDocumentInput(page) {
  // The outgoing messenger also owns a file input while the route is changing.
  return page.locator('main .app-toolbar:has(#upload-folder) input[type="file"]');
}

export async function verifyChatActions(page) {
  const composer = page.locator('.uchat__composer');
  const row = composer.locator('.uchat__composer-row');
  await row.locator('textarea').waitFor();
  assert.equal(await row.getByRole('button').count(), 2, 'Only attachments and send belong on the input row');
  const attachments = row.locator('[data-context-trigger]');
  await attachments.click();
  for (const action of ['file', 'voice', 'video']) {
    await page.locator(`[data-menu-id="${action}"]`).waitFor();
  }
  await page.keyboard.press('Escape');
  await page.locator('[data-menu-id="file"]').waitFor({ state: 'hidden' });

  await page.locator('.uchat__header [data-context-trigger]').click();
  await page.locator('[data-menu-id="members"]').waitFor();
  await page.keyboard.press('Escape');
  await page.locator('[data-menu-id="members"]').waitFor({ state: 'hidden' });

  const message = page.locator('.uchat__msg').filter({ has: page.locator('.uchat__msg-body') }).first();
  await message.locator('[data-context-trigger]').click();
  await page.locator('[data-menu-action="react-like"]').waitFor();
  await page.locator('[data-menu-id="reply"]').click();
  const reply = composer.locator('.uchat__pin-bar');
  await reply.waitFor();
  assert.ok(await composer.evaluate((el) => el.scrollWidth <= el.clientWidth + 1), 'Reply exceeds the composer width');
  await reply.getByRole('button').click();
  await reply.waitFor({ state: 'hidden' });
}

export async function openTableControls(page) {
  if (!(await page.evaluate(() => matchMedia('(max-width: 767px)').matches))) return;
  const more = page.getByRole('main').getByRole('button', {
    name: /^(More table controls|Ещё действия таблицы)$/,
  });
  const emptyActions = page.getByRole('main').locator('.app-data-table .app-empty__action').first();
  await more.or(emptyActions).first().waitFor();
  await page.getByRole('main').locator('.app-data-table[aria-busy="true"]').first().waitFor({ state: 'hidden' });
  if (await emptyActions.isVisible()) return;
  if ((await more.getAttribute('aria-expanded')) !== 'true') await more.click();
}

export async function revealTableRow(row) {
  await row.waitFor({ state: 'attached' });
  const disclosure = row.locator(':scope > .app-disclosure__trigger[aria-expanded="false"]');
  if (await disclosure.count()) await disclosure.click();
}

export async function clickTableRowLink(link) {
  await revealTableRow(link.locator('xpath=ancestor::*[@data-row-key][1]'));
  await link.click();
}

export async function openCommercialBilling(page, account) {
  const path = `/accounts/${account}/billing`;
  const sections = page.getByRole('navigation', { name: 'Account sections' }).getByRole('link');
  const activeSection = (href) => sections.and(page.locator(`a[aria-current="page"][href="${href}"]`));
  // Wait for the intermediate route to render before reopening billing with the same session.
  if (new URL(page.url()).pathname === path) {
    const members = `/accounts/${account}/members`;
    await sections.and(page.locator(`a[href="${members}"]`)).click();
    await activeSection(members).waitFor();
  }
  await navigateClientSide(page, path);
  await activeSection(path).waitFor();
  await page.locator('#billing-legal-name').waitFor();
  await page.waitForFunction(() => !document.querySelector('.app-skeleton, .billing[aria-busy=true]'));
}

export async function assertPrimaryNavigation(page, path, { guest = false, locale = 'en' } = {}) {
  const expected = path.startsWith('/settings')
    ? '/settings'
    : path.startsWith('/accounts/')
      ? '/cabinet'
      : path;
  // Vue Router updates the URL before a lazy view is ready. Members reach
  // the catalog from the shared menu, outside the five pinned destinations.
  const sidebar = page.locator('.app-workspace-sidebar__nav');
  await sidebar.locator(`a[href="${expected}"][aria-current="page"]`).waitFor({ state: 'attached' });
  assert.equal(await sidebar.locator('a[aria-current="page"]').count(), 1);
  const bar = page.locator('.app-bottom-nav');
  const current = bar.locator('.app-bottom-nav__link--active');
  if (expected !== '/') {
    await bar.locator(`a.app-bottom-nav__link--active[href="${expected}"][aria-current="page"]`).waitFor({ state: 'attached' });
    assert.equal(await current.count(), 1);
    return;
  }
  const catalogLinks = await bar.locator('a').evaluateAll((links) => links.map((link) => link.getAttribute('href')));
  if (guest) {
    assert.deepEqual(catalogLinks, ['/', '/settings']);
    assert.equal(await current.count(), 1);
    assert.equal(await current.getAttribute('href'), '/');
    assert.equal(await current.getAttribute('aria-current'), 'page');
    assert.equal(await bar.locator('a[aria-current="page"]').count(), 1);
  } else {
    assert.deepEqual(catalogLinks, ['/cabinet', '/drive', '/chat', '/notifications-center', '/settings']);
    assert.equal(await current.count(), 0, 'Catalog must not highlight a different pinned destination');
    assert.equal(await bar.locator('a[aria-current="page"]').count(), 0);
  }
  await page.getByRole('button', { name: locale === 'ru' ? 'Открыть меню' : 'Open menu' }).click();
  const menu = page.getByRole('dialog', { name: locale === 'ru' ? 'Меню' : 'Menu' });
  await menu.locator('a[href="/"][aria-current="page"]').waitFor();
  assert.equal(await menu.locator('a[aria-current="page"]').count(), 1);
  await page.keyboard.press('Escape');
  await menu.waitFor({ state: 'detached' });
}

export async function verifySecuritySession(page) {
  await navigateClientSide(page, '/settings/security');
  await page.locator('[data-testid="security-session-list"]').waitFor({ state: 'visible', timeout: 20_000 });
  await assertPrimaryNavigation(page, '/settings/security');
  if ((await page.locator('#commercial-sessions').getByRole('alert').count()) !== 0) {
    throw new Error('Security Center rejected the session API response.');
  }
}

export async function assertAccountNavigation(page, path) {
  const active = page.locator('.account-layout > .app-tabs .app-tabs__tab[aria-current="page"]');
  if ((await active.count()) !== 1 || (await active.getAttribute('href')) !== path) {
    throw new Error(`Account navigation does not select only ${path}.`);
  }
  const activeClasses = await page
    .locator('.account-layout > .app-tabs .app-tabs__tab')
    .evaluateAll((tabs) =>
      tabs
        .filter((tab) => tab.classList.contains('app-tabs__tab--active'))
        .map((tab) => tab.getAttribute('href')),
    );
  if (activeClasses.length !== 1 || activeClasses[0] !== path)
    throw new Error(`Account navigation has stale active indicators: ${activeClasses}`);
}

export function dialog(page, title) {
  return page.getByRole('dialog', { name: title, exact: true });
}

export async function shellAction(page, action, name) {
  const profile = page.locator('header [data-shell-profile]');
  const banner = page.getByRole('banner');
  const direct = name
    ? banner.getByRole('button', { name, exact: true })
    : action === 'locale' ? banner.getByTestId('shell-locale-toggle') : null;
  // A restored session can finish its HTTP request before the router mounts the header.
  await (direct ? profile.or(direct) : profile).waitFor();
  if (!direct || await profile.isVisible()) {
    await profile.click();
    const item = page.locator(`[role="menuitem"][data-menu-id="${action}"]`);
    await (name ? item.and(page.getByRole('menuitem', { name, exact: true })) : item).click();
    await item.waitFor({ state: 'hidden' });
    return;
  }
  await direct.click();
}

// Clearing the local identity may navigate to login before the server commits logout.
export async function signOutCore(page, name) {
  const [response] = await Promise.all([
    page.waitForResponse(result =>
      result.request().method() === 'POST' && new URL(result.url()).pathname === '/api/auth/logout'),
    shellAction(page, 'logout', name),
  ]);
  assert.equal(response.status(), 204, 'Core must acknowledge logout');
  await page.waitForURL(url => url.pathname === '/admin/login', { timeout: 15_000 });
}
