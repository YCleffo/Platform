import { chromium } from 'playwright';

export async function mockDefaultBranding(context) {
  await context.route('**/api/branding', (route) =>
    route.fulfill({ json: { data: { name: 'Platform', favicon: null } } }),
  );
}

/** Exercise the real menu button and option; no DOM assignments or native select shortcuts. */
export async function selectDropdown(page, id, value) {
  const trigger = page.locator(`[id="${id}"]`);
  await trigger.waitFor();
  if ((await trigger.getAttribute('aria-expanded')) !== 'true') await trigger.click();
  await page.getByRole('menu').and(page.locator(`[id="${id}-menu"]`))
    .locator(`[data-menu-id="${value}"]`).click();
}

export async function stableScreenshot(page, path) {
  await page.waitForFunction(() => !document.documentElement.hasAttribute('data-theme-changing'));
  await page.screenshot({ path, animations: 'disabled' });
}

export async function launchBrowser(options = {}) {
  const args = process.env.E2E_RUNTIME === 'isolated-ci' ? ['--ignore-certificate-errors'] : [];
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

export async function waitForMailToken(
  mailpit,
  email,
  { exclude = null, pattern = /#token=([^\s"'<>&]+)/, timeout = 90_000 } = {},
) {
  const recipient = email.toLowerCase();
  const baseUrl = mailpit.replace(/\/$/, '');
  const search = new URL(`${baseUrl}/api/v1/search`);
  search.searchParams.set('query', `to:${recipient}`);
  const deadline = Date.now() + timeout;
  const signal = AbortSignal.timeout(timeout);
  const checked = new Set();
  while (Date.now() < deadline) {
    const response = await fetch(search, { signal });
    if (!response.ok) throw new Error(`Mailpit search failed: HTTP ${response.status}`);
    const { messages = [] } = await response.json();
    for (const message of messages) {
      if (checked.has(message.ID) || !message.To?.some((address) => address.Address?.toLowerCase() === recipient)) continue;
      const response = await fetch(new URL(`${baseUrl}/api/v1/message/${encodeURIComponent(message.ID)}`), { signal });
      if (response.status === 404) continue;
      if (!response.ok) throw new Error(`Mailpit message retrieval failed: HTTP ${response.status}`);
      const full = await response.json();
      checked.add(message.ID);
      const blob = `${full.Text ?? ''}\n${full.HTML ?? ''}`;
      const match = pattern.exec(blob);
      if (!match) continue;
      const token = decodeURIComponent(match[1]);
      if (token !== exclude) return token;
    }
    const remaining = deadline - Date.now();
    if (remaining > 0) await new Promise((resolve) => setTimeout(resolve, Math.min(1000, remaining)));
  }
  throw new Error(`No usable Mailpit link after checking ${checked.size} messages for the recipient.`);
}

export async function waitForVerificationToken(mailpit, email) {
  return waitForMailToken(mailpit, email, {
    pattern: /verify-email\?token=([^\s"'<>&]+)/,
    timeout: 60_000,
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
  await page.locator('.security-view__session-list').waitFor({ state: 'visible', timeout: 20_000 });
  await assertPrimaryNavigation(page, '/settings/security');
  if ((await page.locator('.security-view__session .app-error-state').count()) !== 0) {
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
