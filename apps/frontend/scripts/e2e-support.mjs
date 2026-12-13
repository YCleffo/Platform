import { createHmac } from 'node:crypto';
import { chromium } from 'playwright';
import assert from 'node:assert/strict';
import { once } from 'node:events';
import { waitForVerificationToken } from '../../../scripts/test-support/mailpit.mjs';

export { waitForMailToken, waitForVerificationToken } from '../../../scripts/test-support/mailpit.mjs';

export async function mockDefaultBranding(context) {
  await context.route('**/api/branding', (route) =>
    route.fulfill({ json: { data: { name: 'Platform', favicon: null } } }),
  );
}

export async function mockCommercialGuest(context) {
  await context.route('**/api/control/me', (route) =>
    route.fulfill({
      status: 401,
      json: { error: { code: 'authentication_required', message: 'Authentication required.' } },
    }),
  );
}

export async function mockSignedInCommercialUi(context) {
  await mockDefaultBranding(context);
  await context.route('**/api/control/me', (route) => route.fulfill({
    json: {
      id: '01900000-0000-7000-8000-000000000001',
      email: 'controls@example.test',
      status: 'active',
      email_verified_at: null,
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

export async function stableScreenshot(page, path) {
  await page.waitForFunction(() => !document.documentElement.hasAttribute('data-theme-changing'));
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
  await setup.getByRole('button', { name: 'I have saved the codes', exact: true }).click();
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
    body: JSON.stringify({ email, password }),
  });
  if (registered.status !== 202)
    throw new Error(`Register ${email} failed: HTTP ${registered.status}`);
  const token = await waitForVerificationToken(mailpit, email);
  const verified = await fetch(`${api}/api/control/auth/verify`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token }),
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
    .filter({ hasText: 'Create a commercial account' });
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
  return page.locator('.edu-toolbar:has(#upload-folder) input[type="file"]');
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

export async function assertPrimaryNavigation(page, path) {
  const expected = path.startsWith('/settings')
    ? '/settings'
    : path.startsWith('/accounts/')
      ? '/cabinet'
      : path;
  // history.pushState updates the URL before Vue Router resolves lazy views.
  // Wait for both navigation components, not a heading left on the previous page.
  const selectors = ['.app-layout__nav-link--active', '.app-bottom-nav__link--active'];
  await page.waitForFunction(
    ({ selectors, expected }) =>
      selectors.every((selector) => {
        const active = document.querySelectorAll(selector);
        return active.length === 1 && active[0].getAttribute('href') === expected;
      }),
    { selectors, expected },
  );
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
  return page.locator('[role="dialog"]').filter({ hasText: title });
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
