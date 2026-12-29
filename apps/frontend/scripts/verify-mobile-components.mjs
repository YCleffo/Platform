// Pure UI fixtures: calendar/time, mobile density, breadcrumbs and common dialog chrome.
import assert from 'node:assert/strict';
import { mkdirSync, writeFileSync } from 'node:fs';
import AxeBuilder from '@axe-core/playwright';
import { launchBrowser, stableScreenshot } from './e2e-support.mjs';
const base = process.env.BASE_URL ?? 'http://localhost:5173';
const browser = await launchBrowser();
mkdirSync('screenshots', { recursive: true });
const states = [];

async function measureWithKeyboard(element, { height, offsetTop }, ancestors) {
  return element.evaluate(async (node, { height, offsetTop, ancestors }) => {
    const viewport = window.visualViewport;
    const previous = Object.getOwnPropertyDescriptors(viewport);
    Object.defineProperties(viewport, { height: { value: height, configurable: true }, offsetTop: { value: offsetTop, configurable: true } });
    try {
      viewport.dispatchEvent(new Event('resize'));
      await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
      return {
        visibleTop: offsetTop,
        visibleBottom: offsetTop + height,
        bounds: ancestors.map(selector => {
          const ancestor = node.isConnected && node.closest(selector);
          if (!ancestor || ancestor.closest('[aria-hidden="true"]')) return null;
          const { top, bottom } = ancestor.getBoundingClientRect();
          return { top, bottom };
        }),
      };
    } finally {
      for (const name of ['height', 'offsetTop']) {
        if (previous[name]) Object.defineProperty(viewport, name, previous[name]);
        else Reflect.deleteProperty(viewport, name);
      }
      viewport.dispatchEvent(new Event('resize'));
    }
  }, { height, offsetTop, ancestors });
}

function fitsVisibleViewport({ bounds, visibleTop, visibleBottom }) {
  return bounds.every(box => box && box.top >= visibleTop && box.bottom <= visibleBottom);
}

async function verifyCarouselSwipe(pointer) {
  const context = await browser.newContext({
    viewport: { width: pointer === 'touch' ? 393 : 960, height: 820 },
    hasTouch: pointer === 'touch',
    isMobile: pointer === 'touch',
  });
  try {
    await context.addInitScript(() => localStorage.setItem('platform.locale', 'en'));
    const page = await context.newPage();
    await page.goto(base + '/__dev/components');
    const carousel = page.locator('.app-media-carousel');
    const stage = carousel.locator('.app-media-carousel__stage');
    const track = stage.locator('.app-media-carousel__track');
    const active = stage.locator('.app-media-carousel__slide--current img');
    await carousel.getByRole('button', { name: /Reset zoom|Сбросить/i }).waitFor();
    await stage.scrollIntoViewIfNeeded();
    const box = await stage.boundingBox();
    const x = Math.round(box.x + box.width / 2);
    const y = Math.round(box.y + box.height / 2);
    const original = await active.evaluate((img) => img.getBoundingClientRect().left);
    const url = page.url();
    const session = pointer === 'touch' ? await context.newCDPSession(page) : null;
    const gesture = async (type, shiftedX) => {
      if (session) {
        await session.send('Input.dispatchTouchEvent', {
          type: 'touch' + type[0].toUpperCase() + type.slice(1),
          touchPoints: type === 'end' || type === 'cancel' ? [] : [{ x: shiftedX, y }],
        });
      } else if (type === 'start') {
        await page.mouse.move(shiftedX, y);
        await page.mouse.down();
      } else if (type === 'move') await page.mouse.move(shiftedX, y);
      else await page.mouse.up();
    };
    await gesture('start', x);
    await gesture('move', x - 140);
    await page.waitForFunction(
      (left) => document.querySelector('.app-media-carousel__slide--current img').getBoundingClientRect().left < left - 100,
      original,
    );
    assert.match(await carousel.locator('output').innerText(), /1\s*\/\s*2/);
    const incoming = await stage.locator('.app-media-carousel__slide:not(.app-media-carousel__slide--current) img').last().elementHandle();
    await gesture('end');
    await page.waitForFunction(() => document.querySelector('.app-media-carousel output')?.textContent?.trim() === '2 / 2');
    assert.ok(await incoming.evaluate((img) => img.isConnected && img.closest('.app-media-carousel__slide--current') !== null));
    assert.equal(page.url(), url, 'A gallery swipe must not become page navigation');
    await track.evaluate((element) => Promise.all(element.getAnimations().map((animation) => animation.finished)));
    const settled = await active.evaluate((img) => img.getBoundingClientRect().left);
    await gesture('start', x);
    await gesture('move', x - 19);
    await gesture(pointer === 'touch' ? 'cancel' : 'end');
    await page.waitForFunction(
      (left) => Math.abs(document.querySelector('.app-media-carousel__slide--current img').getBoundingClientRect().left - left) < 1,
      settled,
    );
    assert.match(await carousel.locator('output').innerText(), /2\s*\/\s*2/);
    assert.equal(page.url(), url);
  } finally {
    await context.close();
  }
}

try {
  await verifyCarouselSwipe('touch');
  await verifyCarouselSwipe('mouse');
  // The compact desktop fixture reproduces the combined picker inside a dialog,
  // where neither side of the field alone has room for the full calendar.
  {
    const context = await browser.newContext({ viewport: { width: 960, height: 630 }, reducedMotion: 'reduce' });
    await context.addInitScript(() => {
      localStorage.setItem('platform.locale', 'en');
      localStorage.setItem('platform.theme', 'dark');
    });
    const page = await context.newPage();
    await page.goto(base + '/__dev/components');
    await page.locator('#demo-dialog-open').click();
    const dialog = page.locator('.app-dialog__panel');
    const dropdown = dialog.locator('#demo-dialog');
    await dropdown.click();
    const menu = dialog.locator('.app-menu__panel');
    const dropdownBox = await dropdown.boundingBox();
    const menuBox = await menu.boundingBox();
    assert.ok(Math.abs(menuBox.width - dropdownBox.width) < 1 && Math.abs(menuBox.x - dropdownBox.x) < 1);
    await page.mouse.click(8, 8);
    await menu.waitFor({ state: 'hidden' });
    assert.ok(await dialog.isVisible(), 'Outside click dismisses a dropdown without dismissing its dialog');

    const field = dialog.locator('#demo-dialog-date').locator('..');
    const clear = field.locator('.temporal-clear');
    await clear.hover();
    const tooltip = page.locator('.app-tooltip__bubble').filter({ hasText: 'Clear' });
    await tooltip.waitFor();
    assert.equal(await tooltip.evaluate(el => getComputedStyle(el).boxShadow), 'none');
    const clearCenter = await clear.evaluate(button => {
      const field = button.parentElement.getBoundingClientRect();
      const rect = button.getBoundingClientRect();
      return (rect.left + rect.width / 2 - field.left) / field.width;
    });
    const borderSamples = await page.evaluate(async ({ shot, clearCenter }) => {
      const image = new Image();
      image.src = 'data:image/png;base64,' + shot;
      await image.decode();
      const canvas = document.createElement('canvas');
      canvas.width = image.width;
      canvas.height = image.height;
      const paint = canvas.getContext('2d');
      paint.drawImage(image, 0, 0);
      return [0, canvas.height - 1].map(y => [.25, clearCenter].map(x =>
        [...paint.getImageData(Math.floor(x * canvas.width), y, 1, 1).data]));
    }, { shot: (await field.screenshot({ scale: 'css' })).toString('base64'), clearCenter });
    for (const [aboveText, aboveButton] of borderSamples) {
      assert.deepEqual(aboveButton, aboveText, 'Hover paint on the clear button does not erase the field stroke');
    }
    await field.locator('.temporal-trigger').click();
    const calendar = dialog.locator('.app-temporal');
    await page.waitForFunction(() => document.querySelector('.app-temporal')?.getAttribute('aria-modal') === 'true');
    assert.equal(await calendar.evaluate(el => getComputedStyle(el).boxShadow), 'none');
    const calendarBox = await calendar.boundingBox();
    const fieldBox = await field.boundingBox();
    assert.ok(Math.abs(calendarBox.x - fieldBox.x) < 1 && Math.abs(calendarBox.width - fieldBox.width) < 1);
    const calendarHeader = calendar.locator('.app-temporal__navigation');
    const footer = calendar.getByRole('button', { name: 'Apply', exact: true });
    assert.ok((await calendarHeader.boundingBox()).y >= 12);
    const footerBox = await footer.boundingBox();
    assert.ok(footerBox.y + footerBox.height < 618, 'Apply remains in the viewport');
    assert.ok(await calendar.locator('.app-temporal__content').evaluate(el => el.scrollHeight <= el.clientHeight + 1), 'No clipped calendar when the full viewport has enough room');

    await calendar.locator('.app-temporal__navigation button[aria-expanded]').click();
    await calendar.getByRole('button', { name: /^Year/ }).click();
    await menu.waitFor();
    await page.mouse.click(8, 8);
    await menu.waitFor({ state: 'hidden' });
    assert.ok(await dialog.isVisible() && await calendar.isVisible(), 'Only the nested year menu closes');
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    const scrim = dialog.locator('.app-temporal__scrim');
    await scrim.evaluate(el => {
      window.__calendarScrimFade = false;
      el.addEventListener('transitionrun', (event) => {
        if (event.propertyName === 'opacity') window.__calendarScrimFade = true;
      });
    });
    await page.mouse.click(8, 8);
    await calendar.waitFor({ state: 'hidden' });
    await scrim.waitFor({ state: 'detached' });
    assert.ok(await page.evaluate(() => window.__calendarScrimFade), 'The backdrop fades out with the calendar');
    await page.emulateMedia({ reducedMotion: 'reduce' });
    assert.ok(await dialog.isVisible(), 'The second outside click closes only the date and time picker');
    await page.mouse.click(8, 8);
    await dialog.waitFor({ state: 'hidden' });

    await page.setViewportSize({ width: 360, height: 520 });
    await page.locator('#demo-dialog-open').click();
    await field.locator('.temporal-trigger').click();
    await calendar.getByRole('button', { name: 'Choose a time', exact: true }).waitFor();
    assert.equal(await calendar.getByRole('listbox').count(), 0, 'Short viewports open the date step first');
    await calendar.locator('[data-day="2026-11-06"]').click();
    await calendar.getByRole('button', { name: 'Choose a time', exact: true }).click();
    const hours = calendar.getByRole('listbox', { name: 'Hours' });
    await hours.waitFor();
    const dateAction = await calendar.getByRole('button', { name: 'Date', exact: true }).boundingBox();
    const applyAction = await calendar.getByRole('button', { name: 'Apply', exact: true }).boundingBox();
    assert.ok(Math.abs(dateAction.width - applyAction.width) < 1, 'The two time-step actions share the full footer width');
    await hours.press('Home');
    await hours.press('ArrowDown');
    await calendar.getByRole('button', { name: 'Apply', exact: true }).click();
    assert.equal(await dialog.locator('#demo-dialog-date').inputValue(), '11/06/2026 01:30');
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'hidden' });

    await page.goto(base + '/settings/appearance');
    await page.locator('#appearance-palette').waitFor();
    const readThumb = () => page.locator('html').evaluate(el => {
      const thumb = getComputedStyle(el, '::-webkit-scrollbar-thumb');
      return {
        color: thumb.backgroundColor,
        inset: thumb.borderRightWidth,
        clip: thumb.backgroundClip,
        arrow: getComputedStyle(el, '::-webkit-scrollbar-button').display,
        track: getComputedStyle(el, '::-webkit-scrollbar-track').backgroundColor,
      };
    });
    const original = await readThumb();
    await page.locator('#appearance-palette').click();
    await page.locator('#appearance-palette-menu').getByRole('menuitemradio', { name: /amber/i }).click();
    const amber = await readThumb();
    assert.notEqual(amber.color, original.color, 'Changing the accent recolors the scrollbar immediately');
    assert.equal(amber.inset, '4px');
    assert.equal(amber.clip, 'padding-box');
    assert.equal(amber.arrow, 'none');
    assert.equal(amber.track, 'rgba(0, 0, 0, 0)');
    await context.close();
  }

  for (const width of [320, 393, 1440]) for (const locale of ['en', 'ru']) {
    const context = await browser.newContext({ viewport: { width, height: 920 }, hasTouch: width < 768, isMobile: width < 768, ignoreHTTPSErrors: true });
    await context.addInitScript(({ locale }) => { localStorage.setItem('platform.locale', locale); localStorage.setItem('platform.theme', 'dark'); }, { locale });
    const page = await context.newPage(); const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route((url) => url.pathname.startsWith('/api/'), (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ items: [], total: 0 }) }));
    await page.goto(base + '/__dev/components');
    await page.locator('#demo-date').waitFor();
    const overflow = () => page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    assert.equal(await overflow(), false);
    if (width === 320 && locale === 'en') {
      const help = page.getByRole('button', { name: 'Help: Responsive table', exact: true });
      await help.tap();
      const tip = page.getByRole('tooltip');
      await tip.waitFor();
      assert.ok(await tip.textContent(), 'The question mark opens its explanation on touch');
      await help.tap();
      await tip.waitFor({ state: 'hidden' });
      await help.tap();
      await page.waitForFunction(() => {
        const bubble = document.querySelector('.app-tooltip__bubble:not([aria-hidden="true"])');
        return bubble && getComputedStyle(bubble).opacity === '1';
      });
      const dismissal = await tip.evaluate((bubble) => {
        const content = bubble.querySelector('.app-tooltip__content');
        const before = getComputedStyle(content).visibility;
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        return {
          before,
          after: getComputedStyle(content).visibility,
          fading: bubble.isConnected && bubble.classList.contains('app-tooltip__bubble--leaving'),
          ariaHidden: bubble.getAttribute('aria-hidden'),
        };
      });
      assert.deepEqual(dismissal, { before: 'visible', after: 'visible', fading: true, ariaHidden: 'true' });
      await page.locator('.app-tooltip__bubble--leaving').waitFor({ state: 'detached' });
    }
    if (width < 768) {
      const sizes = await page.locator('.components-view__temporal').evaluate((card) => {
        const c = getComputedStyle(card); const button = card.querySelector('.app-disclosure__trigger');
        return { font: parseFloat(c.fontSize), family: c.fontFamily, padding: parseFloat(c.paddingLeft), button: parseFloat(getComputedStyle(button).fontSize), touchHeight: button.getBoundingClientRect().height };
      });
      const expectedFont = width < 360 ? 11 : 12;
      assert.ok(Math.abs(sizes.font - expectedFont) < 0.03, `Unexpected font size at ${width}px: ${sizes.font}`);
      assert.match(sizes.family, /Inter/); assert.match(sizes.family, /system-ui/); assert.equal(sizes.padding, 12); assert.ok(Math.abs(sizes.button - expectedFont) < 0.03); assert.ok(sizes.touchHeight >= 44);
    }
    const dateControl = page.locator('#demo-date').locator('..');
    await dateControl.locator('.temporal-trigger').click();
    const calendar = page.locator('.app-temporal:not([aria-hidden="true"])'); await calendar.waitFor();
    await page.waitForFunction(() => {
      const panel = document.querySelector('.app-temporal');
      const field = document.getElementById('demo-date')?.closest('.app-input__control');
      if (!panel || !field) return false;
      const maxWidth = visualViewport.width - 24;
      return Math.abs(panel.getBoundingClientRect().width - Math.min(Math.max(field.getBoundingClientRect().width, 220), maxWidth)) < 1;
    });
    const selected = calendar.locator('[data-day="2026-11-05"]');
    await selected.focus(); await selected.press('ArrowRight'); await page.keyboard.press('Enter');
    assert.equal(await page.locator('#demo-date').inputValue(), locale === 'ru' ? '06.11.2026' : '11/06/2026');
    assert.equal(await dateControl.locator('.temporal-trigger').getAttribute('aria-expanded'), 'false');
    if (width === 320 && locale === 'en') {
      // Keep the anchor visible in the keyboard's simulated viewport, independently
      // of where the calendar card sits in the gallery.
      await dateControl.evaluate(field => field.closest('[data-app-scroll]').scrollBy({
        top: field.getBoundingClientRect().top - 216,
        behavior: 'instant',
      }));
      const slowEntry = await page.addStyleTag({ content: ':root { --motion-enter-duration: 2s; }' });
      await dateControl.locator('.temporal-trigger').press('Enter');
      await page.waitForFunction(() => document.querySelector('.temporal-enter-active')?.getAnimations().some(animation => animation.playState === 'running'));
      // Use the keyboard so the nested menu opens before Playwright would consider the picker stationary.
      await calendar.locator('.app-temporal__navigation button[aria-expanded]').press('Enter');
      const year = calendar.getByRole('button', { name: /^Year/ });
      await year.focus();
      const pageScroll = await page.locator('[data-app-scroll]').evaluate(scroll => scroll.scrollTop);
      await page.keyboard.press('ArrowUp');
      const menu = calendar.getByRole('menu', { name: 'Year', exact: true });
      await menu.waitFor();
      const focusedOption = await menu.evaluate((list) => {
        const focused = document.activeElement;
        const row = focused.getBoundingClientRect();
        const bounds = list.getBoundingClientRect();
        return { inList: list.contains(focused), visible: row.top >= bounds.top - 1 && row.bottom <= bounds.bottom + 1, listScroll: list.scrollTop, pageScroll: document.querySelector('[data-app-scroll]').scrollTop };
      });
      assert.ok(focusedOption.inList && focusedOption.visible && focusedOption.listScroll > 0, 'Opening at the last year reveals the focused option');
      assert.equal(focusedOption.pageScroll, pageScroll, 'Revealing the year scrolls only its menu');
      const menuBounds = await measureWithKeyboard(menu, { height: 340, offsetTop: 120 }, ['.app-menu__panel']);
      assert.ok(fitsVisibleViewport(menuBounds), `Menu fits above the simulated on-screen keyboard: ${JSON.stringify(menuBounds)}`);
      await page.keyboard.press('Escape');
      await menu.waitFor({ state: 'hidden' });
      assert.equal(await calendar.isVisible(), true, 'Escape dismisses only the nested menu');
      await page.keyboard.press('Escape');
      await calendar.waitFor({ state: 'hidden' });
      await slowEntry.evaluate(style => style.remove());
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
    if (width === 1440) {
      const wheel = wheels.first();
      await wheel.press('Home');
      await wheel.hover();
      await calendar.and(page.locator('.temporal-enter-active')).waitFor({ state: 'hidden' });
      const band = calendar.locator('.app-time-wheel__selection').first();
      const before = await band.boundingBox();
      const active = wheel.getByRole('option', { selected: true });
      for (const [delta, expected] of [[120, '01'], [960, '02'], [-120, '01'], [-960, '00'], [-120, '00']]) {
        await page.mouse.wheel(0, delta);
        await active.filter({ hasText: new RegExp(`^${expected}$`) }).waitFor();
        assert.equal(await active.innerText(), expected, `Wheel delta ${delta} moves exactly one row, stopping at the boundary`);
      }
      assert.deepEqual(await band.boundingBox(), before, 'The selection band does not move when rolling time');
      assert.ok(await active.evaluate((row) =>
        getComputedStyle(row).transitionDuration.split(',').every((duration) => parseFloat(duration) === 0),
      ), 'Rolling time does not animate the active row');
    }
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
    const dialogDate = page.locator('#demo-dialog-date').locator('..').locator('.temporal-trigger');
    await dialogDate.click();
    await calendar.waitFor();
    if (width === 320 && locale === 'en') {
      await calendar.locator('.app-temporal__navigation button[aria-expanded]').click();
      await calendar.getByRole('button', { name: /^Year/ }).press('ArrowUp');
      const menu = calendar.getByRole('menu', { name: 'Year', exact: true });
      await menu.waitFor();
      // The field starts below the new viewport but is visible once its sheet has moved.
      const keyboardBounds = await measureWithKeyboard(menu, { height: 455, offsetTop: 300 }, [
        '.app-menu__panel', '.app-temporal', '.app-dialog__panel',
      ]);
      assert.ok(fitsVisibleViewport(keyboardBounds), `Dialog, date picker and year menu remain open above the keyboard: ${JSON.stringify(keyboardBounds)}`);
      await page.keyboard.press('Escape');
      await menu.waitFor({ state: 'hidden' });
      assert.equal(await calendar.isVisible(), true, 'Escape dismisses only the nested menu');
    }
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
      const layer = page.locator('.app-dialog');
      await layer.evaluate(element => {
        window.__dragBlurTransitions = 0;
        element.addEventListener('transitionrun', event => {
          if (event.pseudoElement === '::before' && event.propertyName === 'backdrop-filter') {
            window.__dragBlurTransitions++;
          }
        });
      });
      const drag = async (fraction) => {
        await grip.waitFor();
        await grip.hover();
        await page.locator('.app-dialog.dialog-enter-active').waitFor({ state: 'detached' });
        const box = await grip.boundingBox();
        const panel = await dialog.boundingBox();
        const distance = Math.round(panel.height * fraction);
        const x = Math.round(box.x + box.width / 2);
        const y = Math.round(box.y + box.height / 2);
        await session.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
        const dragTo = async (pixels) => {
          const transitions = await page.evaluate(() => window.__dragBlurTransitions);
          await session.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x, y: y + pixels }] });
          await page.waitForFunction((top) => Math.abs(document.querySelector('.app-dialog__panel').getBoundingClientRect().top - top) < 2, panel.y + pixels);
          await page.waitForFunction(({ pixels, transitions }) => {
            const sheet = document.querySelector('.app-dialog');
            const panel = sheet.querySelector('.app-dialog__panel');
            const blur = parseFloat(getComputedStyle(sheet, '::before').backdropFilter.slice(5));
            const strength = 1 - pixels / panel.offsetHeight;
            const shade = Number(getComputedStyle(sheet.querySelector('.app-dialog__shade')).opacity);
            return window.__dragBlurTransitions > transitions &&
              Math.abs(blur - 6 * strength) < .06 && Math.abs(shade - strength) < .01;
          }, { pixels, transitions });
          return await layer.evaluate(el => parseFloat(getComputedStyle(el, '::before').backdropFilter.slice(5)));
        };
        const firstBlur = await dragTo(Math.round(distance / 2));
        const draggedBlur = await dragTo(distance);
        assert.ok(firstBlur < 6 && draggedBlur < firstBlur && draggedBlur > 0, 'The backdrop progressively clears as the sheet follows the finger');
        await page.evaluate(() => {
          const sheet = document.querySelector('.app-dialog');
          const panel = sheet.querySelector('.app-dialog__panel');
          const frames = [];
          window.__sheetRelease = frames;
          const start = performance.now();
          const sample = () => {
            if (!sheet.isConnected) return;
            if (!sheet.classList.contains('app-dialog--dragging')) {
              frames.push(panel.getBoundingClientRect().top);
            }
            if (performance.now() - start < 850) requestAnimationFrame(sample);
          };
          requestAnimationFrame(sample);
        });
        await session.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        return { rest: panel.y, dragged: panel.y + distance, bottom: panel.y + panel.height };
      };
      try {
        const short = await drag(.45);
        await page.waitForFunction((top) => Math.abs(document.querySelector('.app-dialog__panel').getBoundingClientRect().top - top) < 1, short.rest);
        assert.ok((await page.evaluate(() => window.__sheetRelease)).some(y => y > short.rest + 1 && y < short.dragged - 1), 'A partial swipe animates home from the released position');
        assert.equal(await dialog.isVisible(), true, 'A short swipe returns the dialog to its resting position');
        const long = await drag(.6);
        await page.locator('.app-dialog').waitFor({ state: 'detached' });
        assert.ok((await page.evaluate(() => window.__sheetRelease)).some(y => y > long.dragged + 1 && y < long.bottom - 1), 'A committed swipe animates the remaining distance instead of disappearing');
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
  await page.goto(base + '/__dev/components'); await page.locator('#demo-datetime').fill('2026-03-08T02:30');
  await page.locator('#demo-date').focus();
  assert.equal(await page.locator('#demo-datetime').evaluate((input) => input.checkValidity()), false, 'Nonexistent DST wall time must be rejected');
  await context.close();
  writeFileSync('screenshots/mobile-components-results.json', JSON.stringify({ passed: true, fixtureOnly: true, states, dstGap: 'rejected' }, null, 2));
  console.log(JSON.stringify({ passed: true, states: states.length, dstGap: 'rejected', fixtureOnly: true }));
} finally { await browser.close(); }
