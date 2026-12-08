// Responsive shell navigation: overflow, active state, menu lifecycle, resize and scroll restoration.
import assert from 'node:assert/strict';
import { launchBrowser, mockDefaultBranding } from './e2e-support.mjs';

const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
const browser = await launchBrowser();
const context = await browser.newContext({
  viewport: { width: 320, height: 568 },
  hasTouch: true,
  isMobile: true,
  ignoreHTTPSErrors: true,
});
await mockDefaultBranding(context);
await context.addInitScript(() => {
  localStorage.setItem('platform.locale', 'ru');
  localStorage.setItem('platform.theme', 'light');
});
const page = await context.newPage();
const errors = [];
page.on('pageerror', (error) => errors.push(error.message));

const noHorizontalOverflow = async () => {
  const sizes = await page.evaluate(() => ({
    document: document.documentElement.scrollWidth,
    body: document.body.scrollWidth,
    viewport: window.innerWidth,
  }));
  assert.ok(
    sizes.document <= sizes.viewport + 1 && sizes.body <= sizes.viewport + 1,
    `horizontal overflow at ${sizes.viewport}px: ${JSON.stringify(sizes)}`,
  );
};

async function verifySkipLink(path, landmarkId) {
  await page.goto(`${base}${path}`);
  const skip = page.locator(`a[href="#${landmarkId}"]`);
  await skip.focus();
  await skip.press('Enter');
  await page.waitForFunction(id => document.activeElement?.id === id, landmarkId);
}

async function verifySmallScreenScaleAndLabels() {
  const fontSize = () => page.evaluate(() => parseFloat(getComputedStyle(document.body).fontSize));
  const override = await page.evaluate(() =>
    document.documentElement.style.getPropertyValue('--ui-font-scale'),
  );
  const scale = (value) => page.evaluate((factor) => {
    const style = document.documentElement.style;
    if (factor === '') style.removeProperty('--ui-font-scale');
    else style.setProperty('--ui-font-scale', factor);
  }, value);
  const settings = page.locator('.app-bottom-nav a[href="/settings"]');
  const label = settings.locator('.app-bottom-nav__label');
  await scale('1');
  const sizes = [];
  for (const width of [500, 440, 390, 320, 280]) {
    await page.setViewportSize({ width, height: 680 });
    sizes.push(await fontSize());
    await noHorizontalOverflow();
  }
  assert.ok(sizes[0] > sizes[1] && sizes[1] > sizes[2] && sizes[2] > sizes[3]);
  assert.equal(sizes[3], sizes[4]);
  await scale('1.4');
  assert.ok(Math.abs(await fontSize() / sizes[4] - 1.4) < 0.01);

  // Emulate extra-large user text so even this four-item bar cannot show the full label.
  await scale('2');
  await label.waitFor({ state: 'hidden' });
  assert.equal(await settings.getAttribute('aria-label'), 'Настройки');
  assert.equal(await settings.locator('svg').isVisible(), true);
  await noHorizontalOverflow();

  await page.setViewportSize({ width: 500, height: 680 });
  await scale('1');
  await label.waitFor();
  assert.ok(await label.evaluate((el) => el.scrollWidth <= el.clientWidth + 1));
  await scale(override);
}

async function verifyRouteMotion() {
  for (const { width, reducedMotion, animations } of [
    { width: 320, reducedMotion: 'no-preference', animations: true },
    { width: 320, reducedMotion: 'reduce', animations: true },
    { width: 393, reducedMotion: 'no-preference', animations: false },
  ]) {
    const motionContext = await browser.newContext({ viewport: { width, height: 816 }, isMobile: true, hasTouch: true, reducedMotion });
    try {
      await mockDefaultBranding(motionContext);
      await motionContext.addInitScript(animations => {
        localStorage.setItem('platform.appearance.v1', JSON.stringify({ fontScale: 1.4, animations }));
      }, animations);
      const motionPage = await motionContext.newPage();
      await motionPage.goto(`${base}/settings`);
      const catalog = motionPage.locator('.app-bottom-nav a[href="/"]');
      await catalog.waitFor();
      await motionPage.evaluate(() => {
        const stage = document.querySelector('.app-layout__page');
        const root = document.documentElement;
        const measurement = { classChanges: 0, maxOverflow: 0, done: false };
        window.routeMotionMeasurement = measurement;
        const observer = new MutationObserver(records => { measurement.classChanges += records.length; });
        observer.observe(stage, { attributes: true, attributeFilter: ['class'] });
        const sample = () => {
          measurement.maxOverflow = Math.max(measurement.maxOverflow, root.scrollWidth - root.clientWidth);
          if (measurement.done) observer.disconnect();
          else requestAnimationFrame(sample);
        };
        requestAnimationFrame(sample);
      });
      await catalog.tap();
      await motionPage.waitForURL(`${base}/`);
      await motionPage.locator('.app-bottom-nav a[href="/"][aria-current="page"]').waitFor();
      const expectsMotion = animations && reducedMotion !== 'reduce';
      if (expectsMotion) await motionPage.waitForFunction(() => window.routeMotionMeasurement.classChanges >= 2);
      const measurement = await motionPage.evaluate(async () => {
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        window.routeMotionMeasurement.done = true;
        return window.routeMotionMeasurement;
      });
      assert.equal(measurement.maxOverflow, 0, `Navigation causes horizontal overflow at ${width}px`);
      if (!expectsMotion) assert.equal(measurement.classChanges, 0, 'Reduced motion must skip the route transition');
    } finally {
      await motionContext.close();
    }
  }
}

try {
  await verifySkipLink('/login', 'auth-main');
  await verifySkipLink('/settings', 'main-content');
  await verifySkipLink('/nonexistent-route-for-ux-fixture', 'main-content');
  assert.equal(
    await page.locator('.app-layout__mobile-title [aria-current="page"]').innerText(),
    await page.getByRole('heading', { level: 1 }).innerText(),
  );
  await page.goto(`${base}/settings`, { waitUntil: 'domcontentloaded' });
  await page.locator('main#main-content').waitFor();
  await verifySmallScreenScaleAndLabels();

  for (const [width, height] of [
    [320, 568],
    [360, 800],
    [390, 844],
    [768, 1024],
    [1024, 768],
    [1366, 768],
    [1920, 1080],
    [568, 320],
  ]) {
    await page.setViewportSize({ width, height });
    await page.waitForTimeout(250);
    await noHorizontalOverflow();
  }

  await page.setViewportSize({ width: 320, height: 568 });
  await page.waitForTimeout(300);

  const bottomNav = page.locator('.app-bottom-nav');
  assert.equal(await bottomNav.isVisible(), true, 'bottom navigation is hidden at 320');
  const targets = await bottomNav.locator('a').evaluateAll((links) =>
    links.map((link) => {
      const rect = link.getBoundingClientRect();
      return { width: rect.width, height: rect.height, current: link.getAttribute('aria-current') };
    }),
  );
  assert.equal(targets.length, 4, 'unexpected bottom navigation item count');
  for (const target of targets) {
    assert.ok(
      target.height >= 44 && target.width >= 44,
      `small bottom-navigation target: ${JSON.stringify(target)}`,
    );
  }
  assert.equal(targets.filter((target) => target.current === 'page').length, 1);

  const mobileTitle = page.locator('.app-layout__mobile-title');
  assert.equal(
    (await mobileTitle.locator('.app-breadcrumbs__current').innerText()).trim(),
    'Настройки',
  );
  assert.equal(await mobileTitle.locator('.app-breadcrumbs__overflow').count(), 0);

  assert.equal(await page.locator('.app-layout__nav').isVisible(), false);
  const menuButton = page.locator('.app-layout__menu-button');
  assert.equal(await menuButton.isVisible(), true);

  await menuButton.click();
  const menu = page.getByRole('dialog');
  await menu.waitFor();
  assert.equal(await menu.evaluate((element) => {
    const header = document.querySelector('.app-header').getBoundingClientRect();
    const hit = document.elementFromPoint(header.left + header.width / 2, header.top + header.height / 2);
    return element.contains(hit);
  }), true, 'the open drawer must cover the sticky header');
  assert.equal(await page.evaluate(() => getComputedStyle(document.body).overflow), 'hidden');
  assert.equal(
    await page.evaluate(() => Boolean(document.activeElement?.closest('[role="dialog"]'))),
    true,
    'focus did not move into the mobile menu',
  );
  for (let index = 0; index < 12; index++) {
    await page.keyboard.press('Tab');
    assert.equal(
      await page.evaluate(() => Boolean(document.activeElement?.closest('[role="dialog"]'))),
      true,
      'focus escaped the mobile menu',
    );
  }
  await page.keyboard.press('Escape');
  await menu.waitFor({ state: 'detached' });
  assert.equal(await page.evaluate(() => getComputedStyle(document.body).overflow), 'visible');
  assert.equal(
    await menuButton.evaluate((element) => element === document.activeElement),
    true,
    'focus was not restored to the menu button',
  );

  await menuButton.click();
  await menu.waitFor();
  await menu.locator('.mobile-menu__link[href="/"]').click();
  await page.waitForURL(`${base}/`);
  await menu.waitFor({ state: 'detached' });
  assert.equal(await page.evaluate(() => getComputedStyle(document.body).overflow), 'visible');
  assert.equal(
    await page.evaluate(() => document.activeElement?.tagName),
    'MAIN',
    'route focus did not move to the page content',
  );

  await page.setViewportSize({ width: 768, height: 900 });
  await page.waitForTimeout(300);
  await noHorizontalOverflow();
  assert.equal(await page.locator('.app-bottom-nav').isVisible(), false);
  assert.equal(await page.locator('.app-layout__menu-button').isVisible(), false);
  assert.equal(await page.locator('.app-layout__nav').isVisible(), true);

  await page.setViewportSize({ width: 320, height: 568 });
  await page.waitForTimeout(300);
  await noHorizontalOverflow();
  assert.equal(await page.locator('.app-bottom-nav').isVisible(), true);
  assert.equal(await page.locator('.app-layout__menu-button').isVisible(), true);

  await page.setViewportSize({ width: 1366, height: 768 });
  await page.goto(`${base}/settings/components`, { waitUntil: 'domcontentloaded' });
  await page.locator('main#main-content').waitFor();
  await page.waitForTimeout(400);
  await page.evaluate(() => window.scrollTo(0, 420));
  assert.ok((await page.evaluate(() => window.scrollY)) > 0, 'page did not scroll');
  await page.locator('header nav a[href="/settings"]').click();
  await page.waitForURL(`${base}/settings`);
  await page.waitForTimeout(500);
  assert.equal(await page.evaluate(() => window.scrollY), 0, 'new route did not reset scroll');
  await page.goBack();
  await page.waitForURL(`${base}/settings/components`);
  await page.waitForTimeout(900);
  assert.ok(
    (await page.evaluate(() => window.scrollY)) > 0,
    'back navigation did not restore the saved scroll position',
  );

  assert.deepEqual(errors, [], `page errors: ${errors.join('; ')}`);
  await verifyRouteMotion();
  console.log('RESPONSIVE NAVIGATION CHECKS PASSED');
} finally {
  await context.close();
  await browser.close();
}
