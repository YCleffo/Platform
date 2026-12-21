import { chromium } from 'playwright';
import { mockCommercialGuest, selectDropdown } from './e2e-support.mjs';

const BASE = process.env.BASE_URL ?? 'http://localhost:5173';
const viewports = [
  [320, 568], [320, 740], [360, 640], [360, 800], [375, 812], [390, 844], [393, 852],
  [414, 896], [430, 932], [600, 960], [768, 1024], [820, 1180], [844, 390], [1024, 768],
  [1280, 800], [1366, 768], [1440, 900], [1920, 1080], [2560, 1440], [3440, 1440],
].map(([width, height]) => ({ width, height }));

// No backend is required: these are static/guard states of the SPA.
const routes = [
  { path: '/login', expected: '/login', selector: 'form' },
  { path: '/admin/login', expected: '/admin/login', selector: 'form' },
  { path: '/admin', expected: '/admin/login', selector: 'form', requiresLogin: true },
  { path: '/register', expected: '/register', selector: 'form' },
  { path: '/verify-email', expected: '/verify-email', selector: '.app-form-shell' },
  { path: '/resend-verification', expected: '/resend-verification', selector: 'form' },
  { path: '/forgot-password', expected: '/forgot-password', selector: 'form' },
  { path: '/reset-password', expected: '/reset-password', selector: '.app-form-shell' },
  { path: '/reset-password?token=synthetic', expected: '/reset-password', selector: 'form' },
  { path: '/does-not-exist', expected: '/does-not-exist', selector: '.not-found' },
  { path: '/', expected: '/', selector: '.catalog' },
  { path: '/plans', expected: '/plans', selector: '.plans' },
  { path: '/plans/business', expected: '/plans/business', selector: '.plan-detail' },
  { path: '/settings', expected: '/settings', selector: '.app-settings-page__directory' },
  { path: '/settings/appearance', expected: '/settings/appearance', selector: '.appearance-view' },
  { path: '/settings/shortcuts', expected: '/settings/shortcuts', selector: '#shortcut-spotlight' },
  { path: '/settings/navigation', expected: '/settings/navigation', selector: '#settings-mobile-nav-label' },
  { path: '/settings/bottom-nav', expected: '/settings/bottom-nav', selector: '.sortable__handle' },
  { path: '/__dev/components', expected: '/__dev/components', selector: '.components-view' },
  { path: '/cabinet', expected: '/login', selector: 'form', requiresLogin: true },
  { path: '/mfa', expected: '/login', selector: 'form' },
  { path: '/accounts/018f0000-0000-7000-8000-000000000001', expected: '/login', selector: 'form', requiresLogin: true },
  { path: '/accounts/018f0000-0000-7000-8000-000000000001/members', expected: '/login', selector: 'form', requiresLogin: true },
  { path: '/settings/security', expected: '/login', selector: 'form', requiresLogin: true },
  { path: '/settings/developer', expected: '/admin/login', selector: 'form', requiresLogin: true, redirect: '/admin/accounts' },
  { path: '/accounts/018f0000-0000-7000-8000-000000000001/invitations', expected: '/login', selector: 'form', requiresLogin: true },
  { path: '/invitation', expected: '/invitation', selector: '.invitation-accept' },

];

const problems = [];

async function launch() {
  for (const channel of ['chrome', 'msedge']) {
    try {
      return await chromium.launch({ channel, headless: true });
    } catch {
      // try next channel
    }
  }
  return chromium.launch({ headless: true });
}

const browser = await launch();
const widthConcurrency = Math.max(1, Number.parseInt(process.env.RESPONSIVE_CONCURRENCY ?? '3', 10) || 3);

async function newGuestContext(options) {
  const context = await browser.newContext(options);
  await mockCommercialGuest(context);
  return context;
}

async function verifyWidth(viewport) {
  const { width, height } = viewport;
  const context = await newGuestContext({ viewport });
  await context.addInitScript(() => {
    localStorage.setItem('platform.theme', 'light');
    localStorage.setItem('platform.locale', 'en');
  });
  const page = await context.newPage();
  const pageErrors = [];
  page.on('pageerror', (error) => pageErrors.push(String(error)));
  page.on('console', (message) => {
    if (message.type() !== 'error') {
      return;
    }
    const url = message.location().url ?? '';
    // The SPA intentionally shows an error state when the backend is unavailable;
    // those network failures are expected here. Real JS errors still surface via pageerror.
    if (url.includes('/api/') || url.includes('local.adguard.org') || url.endsWith('/favicon.ico') || url.endsWith('/favicon.svg')) {
      return;
    }
    pageErrors.push(`${message.text()} (${url})`);
  });

  for (const route of routes) {
    const label = `${width}×${height} ${route.path}`;
    try {
      await page.goto(`${BASE}${route.path}`, { waitUntil: 'domcontentloaded', timeout: 15000 });
      await page.locator(route.selector).first().waitFor({ timeout: 5000 });
      const { pathname, searchParams } = new URL(page.url());
      if (pathname !== route.expected) {
        problems.push(`${label}: resolved to ${pathname}, expected ${route.expected}`);
      }
      if (route.requiresLogin && searchParams.get('redirect') !== (route.redirect ?? route.path)) {
        problems.push(`${label}: sign-in did not keep the requested destination`);
      }
      if ((await page.$(route.selector)) === null) {
        problems.push(`${label}: missing selector ${route.selector}`);
      }
      const overflow = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        clientWidth: document.documentElement.clientWidth,
      }));
      if (overflow.scrollWidth > overflow.clientWidth + 1) {
        problems.push(`${label}: HORIZONTAL OVERFLOW ${overflow.scrollWidth} > ${overflow.clientWidth}`);
      }
      const layoutIssues = await page.evaluate(() => {
        const issues = [];
        const seenIds = new Map();
        for (const element of document.querySelectorAll('[id]')) {
          const id = element.id;
          const count = (seenIds.get(id) ?? 0) + 1;
          seenIds.set(id, count);
          if (count === 2) issues.push(`duplicate DOM id "${id}"`);
        }
        for (const image of document.images) {
          if (
            image.complete &&
            image.currentSrc &&
            image.naturalWidth === 0 &&
            image.getAttribute('alt') !== ''
          ) {
            issues.push(`broken image ${image.currentSrc.slice(0, 120)}`);
          }
        }
        const controls = document.querySelectorAll(
          'button, a[href], input:not([type="hidden"]), select, textarea',
        );
        for (const control of controls) {
          if (
            control.closest('[aria-hidden="true"]') ||
            (control instanceof HTMLInputElement &&
              ['submit', 'button', 'reset'].includes(control.type) &&
              control.value.trim())
          ) {
            continue;
          }
          const label = control.getAttribute('aria-label')?.trim();
          const title = control.getAttribute('title')?.trim();
          const text = control.textContent?.trim();
          const labels = 'labels' in control ? control.labels?.length ?? 0 : 0;
          const imageAlt = control.querySelector('img[alt]')?.getAttribute('alt')?.trim();
          const labelledBy = control.getAttribute('aria-labelledby');
          const labelled = labelledBy
            ? labelledBy.split(/\s+/).some((id) => Boolean(document.getElementById(id)?.textContent?.trim()))
            : false;
          if (!label && !title && !text && labels === 0 && !labelled && !imageAlt) {
            issues.push(
              `interactive element without accessible name: ${control.tagName.toLowerCase()}.${String(control.className).slice(0, 80)}`,
            );
          }
        }
        return [...new Set(issues)];
      });
      for (const issue of layoutIssues) problems.push(`${label}: ${issue}`);
    } catch (error) {
      problems.push(`${label}: ERROR ${String(error)}`);
    }
  }

  if (pageErrors.length > 0) {
    problems.push(`${width}×${height}: console/page errors -> ${pageErrors.join(' | ')}`);
  }
  await context.close();
}

async function mapLimit(items, limit, worker) {
  const queue = [...items];
  await Promise.all(
    Array.from({ length: Math.min(limit, queue.length) }, async () => {
      for (;;) {
        const item = queue.shift();
        if (item === undefined) return;
        await worker(item);
      }
    }),
  );
}

const navigationOnly = process.argv.includes('--navigation-only');
if (!navigationOnly) await mapLimit(viewports, widthConcurrency, verifyWidth);

// Theme + keyboard + localization checks (mobile reference width).
if (!navigationOnly) {
  const context = await newGuestContext({ viewport: { width: 393, height: 852 } });
  const page = await context.newPage();

  await page.goto(`${BASE}/login`, { waitUntil: 'networkidle' });
  await page.evaluate(() => localStorage.setItem('platform.theme', 'light'));
  await page.reload({ waitUntil: 'networkidle' });
  const light = await page.evaluate(() => ({
    theme: document.documentElement.dataset.theme,
    bg: getComputedStyle(document.body).backgroundColor,
  }));

  await page.evaluate(() => localStorage.setItem('platform.theme', 'dark'));
  await page.reload({ waitUntil: 'networkidle' });
  const dark = await page.evaluate(() => ({
    theme: document.documentElement.dataset.theme,
    bg: getComputedStyle(document.body).backgroundColor,
  }));

  if (light.theme !== 'light' || dark.theme !== 'dark') {
    problems.push(`theme: expected light/dark, got ${light.theme}/${dark.theme}`);
  }
  if (light.bg === dark.bg) {
    problems.push(`theme: light and dark backgrounds are identical (${light.bg})`);
  }

  // Keyboard: Tab from the email field must reach the password field.
  await page.evaluate(() => localStorage.setItem('platform.theme', 'light'));
  await page.reload({ waitUntil: 'networkidle' });
  await page.focus('#login-email');
  await page.keyboard.press('Tab');
  const focusedId = await page.evaluate(() => document.activeElement?.id ?? '');
  if (focusedId !== 'login-password') {
    problems.push(`keyboard: Tab from email focused "${focusedId}", expected "login-password"`);
  }

  // RU rendering.
  await page.evaluate(() => localStorage.setItem('platform.locale', 'ru'));
  await page.reload({ waitUntil: 'networkidle' });
  const title = (await page.textContent('h1'))?.trim() ?? '';
  if (title !== 'Вход в Platform') {
    problems.push(`i18n: RU login title was "${title}", expected "Вход в Platform"`);
  }

  await context.close();
}

async function verifyNavigation() {
  const context = await newGuestContext({
    viewport: { width: 393, height: 852 },
    isMobile: true,
    hasTouch: true,
    reducedMotion: 'reduce',
  });
  try {
    await context.addInitScript(() => { localStorage.setItem('platform.locale', 'en'); });
    const page = await context.newPage();
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    const cdp = await context.newCDPSession(page);
    async function swipe(x, y, targetX, targetY = y) {
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
      for (const progress of [.25, .5, .75, 1]) {
        await cdp.send('Input.dispatchTouchEvent', {
          type: 'touchMove',
          touchPoints: [{ x: x + (targetX - x) * progress, y: y + (targetY - y) * progress }],
        });
      }
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    }
    await page.route('**/api/control/catalog/plans', (route) => route.fulfill({
      json: {
        plans: [{
          id: '018f0000-0000-7000-8000-000000000021', code: 'starter', version: 1, name: 'Starter',
          prices: [{ id: '018f0000-0000-7000-8000-000000000022', currency: 'RUB', amount_minor: 99000, billing_period: 'month' }],
          features: { seats: 3, analytics: false, sso: false, support: 'email' },
        }, {
          id: '018f0000-0000-7000-8000-000000000023', code: 'business', version: 1, name: 'Business',
          prices: [{ id: '018f0000-0000-7000-8000-000000000024', currency: 'RUB', amount_minor: 129000, billing_period: 'month' }],
          features: { seats: 20, analytics: true, support: 'priority' },
        }, {
          id: '018f0000-0000-7000-8000-000000000025', code: 'team', version: 1, name: 'Team',
          prices: [{ id: '018f0000-0000-7000-8000-000000000026', currency: 'RUB', amount_minor: 249000, billing_period: 'month' }],
          features: { seats: 50, analytics: true, support: 'priority' },
        }, {
          id: '018f0000-0000-7000-8000-000000000027', code: 'enterprise', version: 1, name: 'Enterprise',
          prices: [{ id: '018f0000-0000-7000-8000-000000000028', currency: 'RUB', amount_minor: 499000, billing_period: 'month' }],
          features: { seats: 100, analytics: true, sso: true, support: 'priority' },
        }],
      },
    }));
    await page.goto(`${BASE}/plans`, { waitUntil: 'domcontentloaded' });
    const heading = page.getByRole('heading', { level: 1, name: 'Compare plans' });
    await heading.waitFor();
    const activeCatalog = page.locator('.app-bottom-nav:visible a[aria-current="page"][href="/"]');
    await activeCatalog.waitFor();
    const menuButton = page.getByRole('button', { name: 'Open menu', exact: true });
    await menuButton.click();
    const menu = page.getByRole('dialog', { name: 'Menu', exact: true });
    await menu.waitFor();
    if (await menu.getByRole('navigation', { name: 'Primary navigation' }).locator('a[href="/"], a[href="/settings"]').count() !== 2
      || await page.locator('.app-bottom-nav[inert]').count() !== 1)
      throw new Error('The mobile menu must expose primary destinations while the bottom bar is inactive');
    await page.keyboard.press('Escape');
    await menu.waitFor({ state: 'hidden' });
    if (!(await menuButton.evaluate((element) => element === document.activeElement))) {
      throw new Error('Mobile navigation menu did not restore focus');
    }
    await page.setViewportSize({ width: 844, height: 390 });
    await page.locator('.app-workspace-sidebar__nav:visible a[aria-current="page"][href="/"]').waitFor();
    await page.locator('.app-bottom-nav').waitFor({ state: 'hidden' });
    await page.setViewportSize({ width: 393, height: 852 });

    await page.locator('.app-bottom-nav a[href="/settings"]').tap();
    await page.waitForURL((url) => url.pathname === '/settings');
    await page.getByRole('link', { name: 'Appearance', exact: true }).tap();
    await page.waitForURL((url) => url.pathname === '/settings/appearance');
    await page.locator('#appearance-sizing-controls > button').tap();
    const slider = page.locator('#appearance-font-scale');
    await slider.scrollIntoViewIfNeeded();
    const { x, y, width, height } = await slider.boundingBox();
    await swipe(x + width * .25, y + height / 2, x + width * .75);
    if (new URL(page.url()).pathname !== '/settings/appearance') throw new Error('Slider drag changed section');

    await page.goto(`${BASE}/plans`, { waitUntil: 'domcontentloaded' });
    await heading.waitFor();
    const comparison = page.locator('.plans__table');
    await comparison.getByText('Business', { exact: true }).filter({ visible: true }).first().waitFor();
    const columnsFit = await comparison.evaluate((element) =>
      element.scrollWidth <= element.clientWidth + 1 &&
      element.querySelectorAll('thead th').length === 2 &&
      [...element.querySelectorAll('tbody tr:has(td)')].every((row) => row.cells.length === 2),
    );
    if (!columnsFit) throw new Error('Plan comparison did not fit two columns');
    for (const width of [720, 767, 810]) {
      await page.setViewportSize({ width, height: 852 });
      if (!(await comparison.evaluate((element) => element.scrollWidth <= element.clientWidth + 1)))
        throw new Error(`Plan comparison has horizontal scrolling at ${width}px`);
    }
    await page.setViewportSize({ width: 393, height: 852 });
    await selectDropdown(page, 'comparison-plan', '018f0000-0000-7000-8000-000000000023');
    const chosenPlan = (url) => url.pathname === '/plans' && url.searchParams.get('plan') === 'business';
    await page.waitForURL(chosenPlan);
    if (await comparison.getByRole('link', { name: /^View details/ }).count())
      throw new Error('The comparison still has an extra details link');
    const chooseBusiness = comparison.locator('tfoot').getByRole('link', { name: 'Select the Business plan', exact: true });
    await chooseBusiness.click();
    await page.waitForURL((url) => url.pathname === '/login' &&
      url.searchParams.get('redirect') === '/plans/business?planPrice=018f0000-0000-7000-8000-000000000024');
    await page.goBack();
    await page.waitForURL(chosenPlan);
    await chooseBusiness.waitFor();
    if (!(await page.locator('#comparison-plan').innerText()).includes('Business'))
      throw new Error('Plan choice was not restored after Back');
    // Use a fresh history entry so the OS/browser edge gesture cannot navigate
    // forward into the preceding purchase-intent scenario.
    await page.goto(`${BASE}/plans`, { waitUntil: 'domcontentloaded' });
    await heading.waitFor();
    const visibleTitle = page.locator('.app-header .app-layout__section-title').filter({ hasText: 'Compare plans' });
    await visibleTitle.waitFor();
    // Page gestures start on non-interactive content inside main. The persistent header stays fixed.
    const firstFeature = comparison.locator('tbody tr:has(td)').first();
    await firstFeature.scrollIntoViewIfNeeded();
    const row = await firstFeature.boundingBox();
    const touchY = row.y + row.height / 2;
    await swipe(380, touchY, 220);
    await swipe(260, touchY, 240, touchY + 95);
    if (new URL(page.url()).pathname !== '/plans') throw new Error('Edge or vertical swipe changed section');

    await swipe(220, touchY, 110);
    await page.waitForURL((url) => url.pathname === '/settings');
    await page.locator('.app-bottom-nav:visible a[aria-current="page"][href="/settings"]').waitFor();
    await page.locator('.app-settings-page__directory').waitFor();
    await page.goBack({ waitUntil: 'domcontentloaded' });
    await page.waitForURL((url) => url.pathname === '/plans');
    await activeCatalog.waitFor();
    if (pageErrors.length > 0) throw new Error(`Navigation runtime errors: ${pageErrors.join('; ')}`);
  } finally {
    await context.close();
  }
}

try {
  await verifyNavigation();
} catch (error) {
  problems.push(`mobile navigation: ${String(error)}`);
}

await browser.close();

if (problems.length > 0) {
  console.error('RESPONSIVE CHECKS FAILED:');
  for (const problem of problems) {
    console.error(`  ${problem}`);
  }
  process.exit(1);
}

console.log(
  (navigationOnly
    ? 'NAVIGATION CHECKS PASSED: mobile and desktop active links, menu focus, slider and touch gestures.\n'
    : 'RESPONSIVE CHECKS PASSED: routes, guards, overflow (320–1920), console, theme, keyboard, RU and navigation.\n') +
    'READ-ONLY SMOKE: no authentication and no data mutations.\n' +
    'NOT_VERIFIED here: authenticated cabinet, account workspace, Security Center, MFA and membership mutations (need an isolated runtime).',
);
