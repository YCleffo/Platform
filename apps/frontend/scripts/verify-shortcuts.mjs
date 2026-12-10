import assert from 'node:assert/strict';
import { launchBrowser, mockDefaultBranding } from './e2e-support.mjs';

const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
const browser = await launchBrowser();
try {
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  await mockDefaultBranding(context);
  await context.addInitScript(() => localStorage.setItem('platform.locale', 'en'));
  const page = await context.newPage();
  await page.goto(`${base}/settings/shortcuts`, { waitUntil: 'domcontentloaded' });
  const spotlight = page.getByTestId('command-palette-dialog');
  const spotlightKey = page.locator('#shortcut-spotlight');
  await spotlightKey.waitFor();
  const trigger = page.getByTestId('command-palette-trigger');
  assert.equal(await trigger.count(), 1);
  assert.match(await trigger.locator('svg use').getAttribute('href'), /#search$/);
  await trigger.click();
  await spotlight.waitFor();
  const prompt = spotlight.getByTestId('command-palette-input');
  await page.waitForFunction(() => document.activeElement?.getAttribute('data-testid') === 'command-palette-input');
  assert.equal(await spotlight.locator('input').count(), 1);
  await page.waitForFunction(() => {
    const rect = document.querySelector('[data-testid="command-palette-dialog"]')?.getBoundingClientRect();
    return rect && rect.x === 0 && rect.y === 0 && rect.width === innerWidth && rect.height === innerHeight;
  });
  await prompt.fill('plans');
  assert.equal(await spotlight.getByRole('option', { name: 'Plans', exact: false }).count(), 1);
  await page.keyboard.press('Escape');
  await spotlight.waitFor({ state: 'hidden' });
  assert.equal(await trigger.evaluate((element) => element === document.activeElement), true);
  await page.keyboard.press('Control+k');
  await spotlight.waitFor();
  await page.keyboard.press('Escape');
  await spotlight.waitFor({ state: 'hidden' });

  await spotlightKey.click();
  const capture = page.locator('.app-toast--accent');
  await capture.waitFor();
  assert.match(await capture.innerText(), /Press the new shortcut/);
  assert.equal(await capture.locator('svg use').count(), 1);
  assert.equal(await capture.evaluate(el => getComputedStyle(el.closest('.app-toast-host')).position), 'fixed');
  assert.match(await capture.innerText(), /Esc or click elsewhere/);
  await page.keyboard.press('Escape');
  await capture.waitFor({ state: 'detached' });
  assert.equal(await spotlightKey.getAttribute('aria-pressed'), 'false');
  await spotlightKey.click();
  await capture.waitFor();
  await page.getByRole('heading', { name: 'Keyboard shortcuts', level: 2 }).click();
  await capture.waitFor({ state: 'detached' });
  assert.equal(await spotlightKey.getAttribute('aria-keyshortcuts'), 'Control+K Meta+K');
  await spotlightKey.click();
  await page.keyboard.press('Alt+ArrowDown');
  await page.getByRole('alert').filter({ hasText: 'already assigned' }).waitFor();
  assert.equal(await spotlight.count(), 0);
  await page.keyboard.press('Alt+F8');
  assert.match(await spotlightKey.innerText(), /Alt\+F8/);
  assert.equal(await spotlight.count(), 0, 'Recording must not trigger the new action');
  await page.keyboard.press('Alt+F8');
  await spotlight.waitFor();
  await page.keyboard.press('Escape');
  await spotlight.waitFor({ state: 'hidden' });
  await page.reload({ waitUntil: 'domcontentloaded' });
  await spotlightKey.waitFor();
  assert.match(await spotlightKey.getAttribute('aria-keyshortcuts'), /Alt\+F8/);
  await page.keyboard.press('Control+k');
  assert.equal(await spotlight.count(), 0, 'The old app binding must not remain active');

  const sortKey = page.locator('#shortcut-sortDown');
  await sortKey.click();
  await page.keyboard.press('Alt+F9');
  assert.match(await sortKey.innerText(), /Alt\+F9/);
  const gallery = await context.newPage();
  await gallery.goto(`${base}/__dev/components`, { waitUntil: 'domcontentloaded' });
  const list = gallery.locator('#demo-sortable');
  await list.waitFor();
  const order = await list.locator('.sortable__label').allTextContents();
  const first = list.locator('.sortable__handle').first();
  await first.focus();
  await gallery.keyboard.press('Alt+ArrowDown');
  assert.deepEqual(await list.locator('.sortable__label').allTextContents(), order);
  await gallery.keyboard.press('Alt+F9');
  assert.deepEqual((await list.locator('.sortable__label').allTextContents()).slice(0, 2), [order[1], order[0]]);

  await page.getByRole('button', { name: 'Restore default shortcuts' }).click();
  await page.keyboard.press('Control+k');
  await spotlight.waitFor();
  await context.close();

  for (const [locale, reducedMotion, title, back] of [
    ['ru', 'no-preference', 'Горячие клавиши', 'Назад'],
    ['en', 'reduce', 'Keyboard shortcuts', 'Back'],
  ]) {
    const mobile = await browser.newContext({ viewport: { width: 320, height: 720 }, reducedMotion });
    await mockDefaultBranding(mobile);
    await mobile.addInitScript((locale) => {
      localStorage.setItem('platform.locale', locale);
      if (!localStorage.getItem('platform.appearance.v1')) {
        localStorage.setItem('platform.appearance.v1', JSON.stringify({ fontScale: 1.4 }));
      }
      window.settingsSlideDirections = [];
      document.addEventListener('transitionrun', (event) => {
        if (event.propertyName !== 'transform' || !event.target.matches('.app-settings-page')) return;
        window.settingsSlideDirections.push(...[...event.target.classList].filter((name) =>
          /^page-slide-(?:left|right)-enter-active$/.test(name)));
      });
    }, locale);
    const settings = await mobile.newPage();
    const missing = [];
    settings.on('console', (message) => {
      if (/\[intlify\].*(?:Not found|Fall back)/i.test(message.text())) missing.push(message.text());
    });
    await settings.goto(`${base}/settings`, { waitUntil: 'domcontentloaded' });
    const section = settings.getByRole('link', { name: title, exact: true });
    await section.press('Enter');
    await settings.waitForURL(`${base}/settings/shortcuts`);
    const backLink = settings.getByRole('link', { name: back, exact: true });
    await backLink.waitFor();
    await settings.waitForFunction(() => document.activeElement?.hasAttribute('data-page-back'));
    const shortcutButtons = settings.locator('button[id^="shortcut-"][aria-keyshortcuts]');
    assert.ok(await shortcutButtons.count() > 10);
    for (const button of await shortcutButtons.all()) {
      const label = await button.getAttribute('aria-label');
      assert.ok(label && !label.includes('shortcuts.'));
      if (locale === 'ru') assert.match(label, /\p{Script=Cyrillic}/u);
    }
    assert.ok(await settings.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await backLink.press('Enter');
    await settings.waitForURL(`${base}/settings`);
    await settings.waitForFunction(() => document.activeElement?.dataset.settingsSectionLink === 'settings-shortcuts');
    const directions = await settings.evaluate(() => window.settingsSlideDirections);
    assert.deepEqual(directions, reducedMotion === 'reduce'
      ? []
      : ['page-slide-left-enter-active', 'page-slide-right-enter-active']);
    assert.deepEqual(missing, []);
    const navigation = settings.locator('[data-settings-section-link="settings-navigation"]');
    if (locale === 'en') {
      await settings.setViewportSize({ width: 500, height: 740 });
      await navigation.click();
      await settings.waitForURL(`${base}/settings/navigation`);
      const navLabel = settings.getByRole('switch', { name: 'Label the active section' });
      const hints = settings.getByRole('switch', { name: 'Show shortcuts in menus' });
      await settings.locator('.app-bottom-nav__label--visible').waitFor();
      await navLabel.uncheck();
      await hints.uncheck();
      await settings.reload();
      assert.equal(await navLabel.isChecked(), false);
      assert.equal(await hints.isChecked(), false);
      assert.equal(await settings.locator('.app-bottom-nav__label--visible').count(), 0);
      await settings.goto(`${base}/__dev/components`);
      await settings.locator('[data-row-key="en"] button[aria-haspopup="menu"]').click();
      const duplicate = settings.locator('[data-menu-id="duplicate"]');
      await duplicate.hover();
      await settings.getByRole('tooltip').filter({ hasText: /Shift.*D/ })
        .waitFor({ state: 'visible', timeout: 650 })
        .then(() => assert.fail('Disabled shortcut hints must not appear'), () => undefined);
    }
    await mobile.close();
  }
  console.log('SHORTCUT CHECKS PASSED: settings navigation, RU/EN labels, motion, spotlight, remapping and reset.');
} finally {
  await browser.close();
}
