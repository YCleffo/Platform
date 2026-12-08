// Pure UI fixtures: calendar/time, mobile density, breadcrumbs and common dialog chrome.
import assert from 'node:assert/strict';
import { mkdirSync, writeFileSync } from 'node:fs';
import AxeBuilder from '@axe-core/playwright';
import { launchBrowser, stableScreenshot } from './e2e-support.mjs';
const base = process.env.BASE_URL ?? 'http://localhost:5173';
const browser = await launchBrowser();
mkdirSync('screenshots', { recursive: true });
const states = [];
try {
  for (const width of [320, 393, 1440]) for (const locale of ['en', 'ru']) {
    const context = await browser.newContext({ viewport: { width, height: 920 }, hasTouch: width < 768, isMobile: width < 768, ignoreHTTPSErrors: true });
    await context.addInitScript(({ locale }) => { localStorage.setItem('platform.locale', locale); localStorage.setItem('platform.theme', 'dark'); }, { locale });
    const page = await context.newPage(); const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route((url) => url.pathname.startsWith('/api/'), (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ items: [], total: 0 }) }));
    await page.goto(base + '/settings/components');
    await page.locator('#demo-date').waitFor();
    const overflow = () => page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    assert.equal(await overflow(), false);
    if (width < 768) {
      const sizes = await page.locator('.components-view__temporal').evaluate((card) => {
        const c = getComputedStyle(card); const button = card.querySelector('.app-disclosure__trigger');
        return { font: parseFloat(c.fontSize), family: c.fontFamily, padding: parseFloat(c.paddingLeft), button: parseFloat(getComputedStyle(button).fontSize), touchHeight: button.getBoundingClientRect().height };
      });
      const expectedFont = width === 320 ? 11.7 : 12.09;
      assert.ok(Math.abs(sizes.font - expectedFont) < 0.03, `Unexpected font size at ${width}px: ${sizes.font}`);
      assert.match(sizes.family, /Inter/); assert.match(sizes.family, /system-ui/); assert.equal(sizes.padding, 16); assert.ok(sizes.button <= expectedFont + 0.1); assert.ok(sizes.touchHeight >= 44);
    }
    const dateControl = page.locator('#demo-date').locator('..');
    await dateControl.locator('.temporal-trigger').click();
    const calendar = page.locator('.app-temporal:not([aria-hidden="true"])'); await calendar.waitFor();
    const selected = calendar.locator('[data-day="2026-11-05"]');
    await selected.focus(); await selected.press('ArrowRight'); await page.keyboard.press('Enter');
    assert.equal(await page.locator('#demo-date').inputValue(), locale === 'ru' ? '06.11.2026' : '11/06/2026');
    assert.equal(await dateControl.locator('.temporal-trigger').getAttribute('aria-expanded'), 'false');
    if (width === 320 && locale === 'en') {
      await dateControl.locator('.temporal-trigger').click();
      await calendar.locator('.app-temporal__navigation button[aria-expanded]').click();
      const year = calendar.locator('.app-temporal__jump .app-dropdown__trigger').nth(1);
      await year.focus();
      const pageScroll = await page.evaluate(() => window.scrollY);
      await page.keyboard.press('ArrowUp');
      const menu = calendar.getByRole('menu', { name: 'Year', exact: true });
      await menu.waitFor();
      const focusedOption = await menu.evaluate((list) => {
        const focused = document.activeElement;
        const row = focused.getBoundingClientRect();
        const bounds = list.getBoundingClientRect();
        return { inList: list.contains(focused), visible: row.top >= bounds.top - 1 && row.bottom <= bounds.bottom + 1, listScroll: list.scrollTop, pageScroll: window.scrollY };
      });
      assert.ok(focusedOption.inList && focusedOption.visible && focusedOption.listScroll > 0, 'Opening at the last year reveals the focused option');
      assert.equal(focusedOption.pageScroll, pageScroll, 'Revealing the year scrolls only its menu');
      const menuBounds = await menu.evaluate(async (list) => {
        const viewport = window.visualViewport;
        const previous = Object.getOwnPropertyDescriptors(viewport);
        const height = 340;
        const offsetTop = 120;
        Object.defineProperties(viewport, { height: { value: height, configurable: true }, offsetTop: { value: offsetTop, configurable: true } });
        try {
          viewport.dispatchEvent(new Event('resize'));
          await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
          const bounds = list.closest('.app-menu__panel').getBoundingClientRect();
          return { top: bounds.top, bottom: bounds.bottom, visibleTop: offsetTop, visibleBottom: offsetTop + height };
        } finally {
          for (const name of ['height', 'offsetTop']) {
            if (previous[name]) Object.defineProperty(viewport, name, previous[name]);
            else Reflect.deleteProperty(viewport, name);
          }
          viewport.dispatchEvent(new Event('resize'));
        }
      });
      assert.ok(menuBounds.top >= menuBounds.visibleTop && menuBounds.bottom <= menuBounds.visibleBottom, `Menu fits above the simulated on-screen keyboard: ${JSON.stringify(menuBounds)}`);
      await page.keyboard.press('Escape');
      await menu.waitFor({ state: 'hidden' });
      assert.equal(await calendar.isVisible(), true, 'Escape dismisses only the nested menu');
      await page.keyboard.press('Escape');
      await calendar.waitFor({ state: 'hidden' });
    }
    await page.locator('#demo-bounded-date').locator('..').locator('.temporal-trigger').click();
    await calendar.waitFor(); assert.equal(await calendar.locator('[data-day="2026-11-02"]').isDisabled(), true);
    assert.equal(await calendar.locator('[data-day="2026-11-03"]').isDisabled(), false);
    const rect = await calendar.boundingBox(); assert.ok(rect.x >= 0 && rect.x + rect.width <= width + 1 && rect.y >= 0 && rect.y + rect.height <= 921);
    if (width === 320) await stableScreenshot(page, `screenshots/mobile-calendar-${locale}.png`);
    await page.keyboard.press('Escape'); await calendar.waitFor({ state: 'hidden' });
    assert.equal(await page.locator('#demo-disabled-date').locator('..').locator('.temporal-trigger').isDisabled(), true);
    assert.equal(await page.locator('#demo-readonly-date').locator('..').locator('.temporal-trigger').isDisabled(), true);

    await page.locator('#demo-time').locator('..').locator('.temporal-trigger').click();
    const wheels = calendar.getByRole('listbox');
    for (const [index, amount] of [[0, 7], [1, 5]]) {
      const wheel = wheels.nth(index);
      await wheel.press('Home');
      for (let step = 0; step < amount; step++) await wheel.press('ArrowDown');
      assert.equal(await wheel.getByRole('option', { selected: true }).innerText(), `0${amount}`);
    }
    await calendar.getByRole('button', { name: locale === 'ru' ? 'Применить' : 'Apply', exact: true }).click();
    assert.equal(await page.locator('#demo-time').inputValue(), '07:05');
    await page.locator('#demo-time').fill('');
    await page.locator('#demo-time').pressSequentially('1945');
    assert.equal(await page.locator('#demo-time').inputValue(), '19:45');
    await page.locator('#demo-datetime').locator('..').locator('.temporal-trigger').click();
    if (width === 393) await stableScreenshot(page, `screenshots/mobile-datetime-${locale}.png`);
    await page.keyboard.press('Escape');
    const crumb = page.locator('#demo-breadcrumbs');
    await crumb.getByRole('button').click(); await page.getByRole('menu').last().waitFor(); await page.keyboard.press('Escape');
    assert.ok((await crumb.innerText()).includes('…'));
    await page.locator('#demo-dialog-open').click();
    const dialog = page.getByRole('dialog'); await dialog.waitFor();
    const pairedFieldHeights = await dialog.evaluate(el => [
      el.querySelector('#demo-dialog').getBoundingClientRect().height,
      el.querySelector('#demo-dialog-date').parentElement.getBoundingClientRect().height,
    ]);
    assert.ok(Math.abs(pairedFieldHeights[0] - pairedFieldHeights[1]) <= 1, `Field heights mismatch: ${pairedFieldHeights}`);
    await page.locator('#demo-dialog-date').locator('..').locator('.temporal-trigger').click();
    await calendar.waitFor();
    await page.keyboard.press('Escape'); await calendar.waitFor({ state: 'hidden' });
    assert.equal(await dialog.isVisible(), true, 'Calendar Escape must preserve its owner dialog');
    if (width === 393) await stableScreenshot(page, `screenshots/mobile-dialog-${locale}.png`);
    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    assert.deepEqual(axe.violations, []);
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'hidden' });
    if (width === 320) {
      const opener = page.locator('#demo-dialog-open');
      await opener.click();
      const grip = dialog.locator('.app-dialog__grip');
      const close = dialog.getByRole('button', { name: locale === 'ru' ? 'Закрыть' : 'Close', exact: true });
      assert.equal(await close.count(), 1, 'There is only one close control');
      assert.equal(await dialog.locator('.app-dialog__footer').count(), 0);
      const session = await context.newCDPSession(page);
      const drag = async (distance) => {
        await grip.waitFor();
        await grip.hover();
        const box = await grip.boundingBox();
        const panel = await dialog.boundingBox();
        const x = Math.round(box.x + box.width / 2);
        const y = Math.round(box.y + box.height / 2);
        await session.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
        await session.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x, y: y + distance }] });
        await page.waitForFunction((top) => document.querySelector('.app-dialog__panel').getBoundingClientRect().top > top + 12, panel.y);
        await session.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
      };
      try {
        await drag(30);
        await page.waitForFunction(() => getComputedStyle(document.querySelector('.app-dialog__panel')).transform === 'none');
        assert.equal(await dialog.isVisible(), true, 'A short swipe returns the dialog to its resting position');
        await drag(134);
        await dialog.waitFor({ state: 'hidden' });
        assert.ok(await opener.evaluate(el => el === document.activeElement), 'Swipe dismissal restores focus');
      } finally {
        await session.detach();
      }
    }
    assert.equal(await overflow(), false); assert.deepEqual(errors, []);
    states.push({ width, locale, passed: true }); await context.close();
  }
  const context = await browser.newContext({ timezoneId: 'America/New_York' });
  const page = await context.newPage();
  await page.goto(base + '/settings/components'); await page.locator('#demo-datetime').fill('2026-03-08T02:30');
  await page.locator('#demo-date').focus();
  assert.equal(await page.locator('#demo-datetime').evaluate((input) => input.checkValidity()), false, 'Nonexistent DST wall time must be rejected');
  await context.close();
  writeFileSync('screenshots/mobile-components-results.json', JSON.stringify({ passed: true, fixtureOnly: true, states, dstGap: 'rejected' }, null, 2));
  console.log(JSON.stringify({ passed: true, states: states.length, dstGap: 'rejected', fixtureOnly: true }));
} finally { await browser.close(); }
