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

try {
  await page.goto(`${base}/settings`, { waitUntil: 'domcontentloaded' });
  await page.locator('main#main-content').waitFor();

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
  console.log('RESPONSIVE NAVIGATION CHECKS PASSED');
} finally {
  await context.close();
  await browser.close();
}
