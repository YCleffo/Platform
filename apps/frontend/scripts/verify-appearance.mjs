import { mkdirSync } from 'node:fs';
import { launchBrowser, mockCommercialGuest, selectDropdown } from './e2e-support.mjs';

const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
const browser = await launchBrowser();
const errors = [];
mkdirSync('screenshots', { recursive: true });
function check(value, message) { if (!value) throw new Error(message); }
function track(page) {
  page.on('pageerror', error => errors.push(error.stack || String(error)));
  page.on('console', message => {
    if (message.type() === 'error' && !message.location().url?.includes('/api/')) errors.push(message.text());
  });
}
async function range(page, id, value) {
  const input = page.locator(`#${id}`);
  const trigger = page.locator('.app-disclosure').filter({ has: input }).locator(':scope > button');
  if (await trigger.getAttribute('aria-expanded') === 'false') await trigger.click();
  await input.waitFor();
  await input.evaluate((input, value) => {
    input.value = String(value);
    input.dispatchEvent(new Event('input', { bubbles: true }));
  }, value);
}
async function settled(page) {
  await page.waitForFunction(() => document.documentElement.dataset.themeChanging === undefined);
}
async function themeIs(page, expected) {
  await page.waitForFunction(theme => document.documentElement.dataset.theme === theme, expected);
  await settled(page);
}
async function overflow(page, label) {
  const bad = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1);
  if (bad) {
    console.error(JSON.stringify(await page.evaluate(() => [...document.querySelectorAll('body *')].map(el => ({
      tag: el.tagName, class: String(el.className), width: el.getBoundingClientRect().width, right: el.getBoundingClientRect().right,
    })).filter(el => el.right > innerWidth + 1).slice(0, 20))));
    await page.screenshot({ path: 'screenshots/settings-overflow.png', fullPage: true });
  }
  check(!bad, `${label}: horizontal overflow`);
}
async function wholeLabels(page, label) {
  const split = await page.locator('.app-radio-group--cards .app-radio__label').evaluateAll(spans => spans.flatMap(span => {
    const range = document.createRange();
    range.selectNodeContents(span);
    return range.getClientRects().length > 1 ? [span.textContent?.trim() ?? ''] : [];
  }));
  check(split.length === 0, `${label}: labels break inside words: ${split.join(', ')}`);
}

async function directoryLayout(page, widths) {
  const directory = page.locator('.app-settings-page-frame__sidebar');
  await page.evaluate(() => document.fonts.ready);
  let first;
  for (const width of widths) {
    await page.setViewportSize({ width, height: 1000 });
    const layout = await directory.evaluate(sidebar => {
      const frame = sidebar.parentElement;
      const bounds = frame.getBoundingClientRect();
      const shell = frame.closest('main').getBoundingClientRect();
      return {
        sidebar: sidebar.getBoundingClientRect().width,
        clipped: sidebar.scrollWidth > sidebar.clientWidth,
        workspace: frame.querySelector('.app-settings-page-frame__workspace').getBoundingClientRect().width,
        wider: bounds.width > frame.parentElement.getBoundingClientRect().width,
        insideShell: bounds.left >= shell.left && bounds.right <= shell.right,
        frameWidth: bounds.width,
        labels: [...sidebar.querySelectorAll('a > span')].map(span => {
          const range = document.createRange();
          range.selectNodeContents(span);
          const style = getComputedStyle(span);
          return {
            text: span.textContent?.trim() ?? '',
            lines: new Set([...range.getClientRects()].map(rect => Math.round(rect.top * 10) / 10)).size,
            truncated: span.scrollWidth > span.clientWidth + 1,
            ellipsis: style.whiteSpace === 'nowrap' && style.overflowX === 'hidden' && style.textOverflow === 'ellipsis',
            name: span.closest('a')?.getAttribute('aria-label'),
          };
        }),
      };
    });
    const invalid = layout.labels.filter(label => label.lines !== 1 || label.name !== label.text || (label.truncated && !label.ellipsis));
    const truncated = layout.labels.filter(label => label.truncated);
    check(!layout.clipped, `${width}px: settings directory must not scroll horizontally`);
    check(invalid.length === 0, `${width}px: settings links must remain single-line, named and safely truncated: ${JSON.stringify(invalid)}`);
    check(layout.wider && layout.insideShell, `${width}px: settings must use more of the shell without overflowing`);
    check(layout.sidebar <= layout.frameWidth * 0.45 + 1, `${width}px: settings directory exceeds its reserved width`);
    if (first) {
      const bothFit = !first.labels.some(label => label.truncated) && truncated.length === 0;
      check(layout.sidebar >= first.sidebar - 1 && first.workspace < layout.workspace,
        `${width}px: settings workspace must grow as the viewport widens: ${JSON.stringify({ first, layout })}`);
      if (bothFit) check(Math.abs(first.sidebar - layout.sidebar) < 1,
        `${width}px: the fully visible directory should keep its intrinsic width`);
    }
    if (truncated.length > 0) {
      const link = directory.getByRole('link', { name: truncated[0].text, exact: true });
      await page.keyboard.press('Tab');
      await link.focus();
      const tooltip = page.getByRole('tooltip');
      await tooltip.waitFor();
      check((await tooltip.textContent())?.trim() === truncated[0].text, `${width}px: truncated setting must expose its full name on keyboard focus`);
      await page.keyboard.press('Escape');
      await tooltip.waitFor({ state: 'hidden' });
      await link.evaluate(element => element.blur());
    }
    first = layout;
  }
}

try {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await mockCommercialGuest(context);
  await context.addInitScript(() => {
    if (!localStorage.getItem('platform.locale')) localStorage.setItem('platform.locale', 'en');
    if (!localStorage.getItem('platform.theme')) localStorage.setItem('platform.theme', 'light');
  });
  const page = await context.newPage(); track(page);
  await page.goto(`${base}/settings/appearance`, { waitUntil: 'domcontentloaded' });
  await page.locator('.appearance-view').waitFor();
  check((await page.locator('.app-workspace-sidebar__nav a[aria-current="page"]').getAttribute('href')) === '/settings', 'Settings navigation is not active');
  {
    await page.setViewportSize({ width: 1440, height: 540 });
    const scrollPanel = page.locator('[data-app-scroll-panel]');
    const scrollRail = page.locator('.app-settings-page-frame__workspace .app-scroll-rail');
    await scrollRail.waitFor();
    const opacityIs = value => page.waitForFunction(value => {
      const handle = document.querySelector('.app-settings-page-frame__workspace .app-scroll-rail__thumb');
      const opacity = handle ? Number(getComputedStyle(handle).opacity) : -1;
      return value === 'transitioning' ? opacity > 0 && opacity < 1 : opacity === value;
    }, value);
    await page.mouse.move(8, 24);
    await opacityIs(0);
    const beforeHover = await scrollPanel.boundingBox();
    await page.mouse.move(beforeHover.x + 30, beforeHover.y + 32);
    await opacityIs('transitioning');
    await opacityIs(1);
    check((await scrollPanel.boundingBox()).width === beforeHover.width, 'Fading the settings rail must not shift content');
    await page.mouse.move(8, 24);
    await opacityIs('transitioning');
    await opacityIs(0);
    await scrollRail.press('End');
    await opacityIs(1);
    check(await scrollPanel.evaluate(el => el.scrollTop > 0), 'The revealed settings rail remains keyboard-operable');
    await scrollRail.press('Home');
    await scrollRail.evaluate(el => el.blur());
    await page.setViewportSize({ width: 1440, height: 1000 });
  }
  const initialFont = await page.evaluate(() => parseFloat(getComputedStyle(document.body).fontSize));
  const iconWidth = () => page.locator('.appearance-view svg[width="var(--icon-s)"]:visible').first()
    .evaluate(icon => icon.getBoundingClientRect().width);
  const initialIcon = await iconWidth();
  const initialSpacing = await page.evaluate(() => ({
    page: parseFloat(getComputedStyle(document.querySelector('.app-layout__main')).paddingLeft),
    card: parseFloat(getComputedStyle(document.querySelector('.appearance-view .app-settings-section')).paddingLeft),
  }));
  const blockSpacing = () => page.locator('.appearance-view').evaluate(view => {
    const [first, second] = view.querySelectorAll('.app-settings-section');
    return {
      realGap: second.getBoundingClientRect().top - first.getBoundingClientRect().bottom,
      sidebarGap: parseFloat(getComputedStyle(view.closest('.app-settings-page-frame')).columnGap),
      padding: parseFloat(getComputedStyle(first).paddingLeft),
    };
  });
  check((await blockSpacing()).realGap === 12, 'Settings cards use the smaller default gap');
  await page.locator('#appearance-advanced > button').click();
  const blockGap = page.getByRole('slider', { name: 'Block gap' });
  for (const [key, value] of [['Home', 4], ['End', 24]]) {
    await blockGap.press(key);
    const spacing = await blockSpacing();
    check(spacing.realGap === value && spacing.sidebarGap === value && spacing.padding === initialSpacing.card,
      `The block gap changes the actual space between cards and columns without changing padding: ${JSON.stringify(spacing)}`);
  }
  await page.getByRole('button', { name: 'Reset to default: Block gap' }).click();
  check((await blockSpacing()).realGap === 12, 'The independent gap reset restores the default layout');
  for (const [density, scale] of [['compact', 0.85], ['spacious', 1.15], ['comfortable', 1]]) {
    const choice = page.locator(`input[name="appearance-density"][value="${density}"]`);
    await choice.check();
    const spacing = await blockSpacing();
    const controlsGap = await choice.evaluate(input => {
      const group = input.closest('fieldset');
      return group.getBoundingClientRect().top - group.previousElementSibling.getBoundingClientRect().bottom;
    });
    check([spacing.realGap, spacing.sidebarGap, controlsGap].every(gap => Math.abs(gap - 12 * scale) < 0.1),
      `Density ${density} must scale page, column and settings gaps`);
    check(Math.abs(spacing.padding - initialSpacing.card * scale) < 0.1, 'Card padding follows density');
    check(initialIcon > 0 && Math.abs(await iconWidth() - initialIcon * scale) < 0.1, `Icon width follows ${density} density`);
  }
  await page.evaluate(() => {
    window.__viewTransitionDurations = [];
    window.__themeTransitionCalls = 0;
    if (typeof document.startViewTransition === 'function') {
      const orig = document.startViewTransition.bind(document);
      document.startViewTransition = function(callback) {
        window.__themeTransitionCalls++;
        const vt = orig(callback);
        vt.ready.then(() => {
          window.__viewTransitionDurations = document.getAnimations()
            .filter(a => a.animationName?.includes('view-transition'))
            .map(a => a.effect?.getTiming()?.duration);
        }).catch(() => {});
        return vt;
      };
    }
  });
  await range(page, 'appearance-theme-duration', 600);
  await page.getByRole('radio', { name: 'Dark', exact: true }).check();
  await page.waitForFunction(() => document.documentElement.dataset.theme === 'dark');
  if (await page.evaluate(() => typeof document.startViewTransition === 'function')) {
    await page.waitForFunction(() => (window.__viewTransitionDurations?.length ?? 0) > 0 || document.documentElement.dataset.themeChanging === undefined, undefined, { timeout: 3000 });
    const durations = await page.evaluate(() => {
      const captured = window.__viewTransitionDurations ?? [];
      if (captured.length > 0) return captured;
      return document.getAnimations()
        .filter(animation => animation.animationName?.includes('view-transition'))
        .map(animation => animation.effect?.getTiming()?.duration);
    });
    check(durations.length > 0 && durations.every(duration => duration === 600), `Theme animations are not synchronized: ${durations}`);
  }
  await settled(page);
  await page.locator('[data-app-scroll]').evaluate(scroll => { scroll.scrollTop = 0; });
  // Rapid changes must leave the last requested theme, without rejected ready promises.
  await page.locator('input[name="appearance-theme"]').evaluateAll(radios => {
    for (let index = 0; index < 10; index++) {
      radios.find(radio => radio.value === (index % 2 === 0 ? 'light' : 'dark')).click();
    }
  });
  await themeIs(page, 'dark');
  check(await page.getByRole('radio', { name: 'Dark', exact: true }).isChecked(), 'Rapid changes lost the latest selection');
  check(await page.evaluate(() => localStorage.getItem('platform.theme') === 'dark'), 'Rapid changes lost the persisted selection');

  await range(page, 'appearance-theme-duration', 0);
  const transitions = await page.evaluate(() => window.__themeTransitionCalls);
  await page.getByRole('radio', { name: 'Light', exact: true }).check();
  await themeIs(page, 'light');
  check(await page.evaluate(previous => window.__themeTransitionCalls === previous, transitions), 'Zero duration started a snapshot transition');
  await range(page, 'appearance-theme-duration', 200);
  await page.locator('#appearance-animations').uncheck();
  await page.getByRole('radio', { name: 'Dark', exact: true }).check();
  await themeIs(page, 'dark');
  await page.getByRole('radio', { name: 'Light', exact: true }).check();
  await themeIs(page, 'light');
  check(await page.locator('#appearance-motion-controls > button svg').evaluate(el =>
    getComputedStyle(el).transitionDuration.split(',').every(value => parseFloat(value) === 0),
  ), 'Animations were not disabled for the settings disclosures');
  await range(page, 'appearance-font-scale', 1.4);
  await range(page, 'appearance-spacing-scale', 1.25);
  check((await blockSpacing()).realGap === 12 && (await blockSpacing()).padding > initialSpacing.card,
    'Overall spacing changes padding but does not rescale the selected block gap');
  await range(page, 'appearance-button-x', 32);
  await range(page, 'appearance-button-y', 16);
  await range(page, 'appearance-radius-scale', 0);
  await page.getByRole('radio', { name: 'Spacious', exact: true }).check();
  await selectDropdown(page, 'appearance-shadows', 'none');
  const reset = page.locator('#appearance-reset-all');
  const rail = page.locator('.app-settings-page-frame__workspace .app-scroll-rail');
  const panel = page.locator('[data-app-scroll-panel]');
  await reset.scrollIntoViewIfNeeded();
  await rail.waitFor();
  const beforeLock = await panel.boundingBox();
  await reset.click();
  const resetConfirm = page.getByRole('dialog').getByRole('button', { name: 'Reset settings', exact: true });
  const confirmPadding = await resetConfirm.evaluate(el => parseFloat(getComputedStyle(el).paddingLeft));
  check(await page.locator('.appearance-view').isVisible(), 'A dialog locks scrolling without hiding the settings behind it');
  check(await rail.isVisible(), 'The scroll rail remains visible during the scroll lock');
  check((await panel.boundingBox()).width === beforeLock.width, 'Scroll lock must not shift the settings layout');
  const lockedScroll = await panel.evaluate(el => el.scrollTop);
  await page.mouse.move(8, 160);
  await page.mouse.wheel(0, -550);
  check(await panel.evaluate(el => el.scrollTop) === lockedScroll, 'Wheel input must not scroll the locked settings');
  await page.keyboard.press('Escape');
  await page.getByRole('dialog').waitFor({ state: 'hidden' });
  const measured = await page.evaluate(() => ({
    font: parseFloat(getComputedStyle(document.body).fontSize),
    pagePadding: parseFloat(getComputedStyle(document.querySelector('.app-layout__main')).paddingLeft),
    cardPadding: parseFloat(getComputedStyle(document.querySelector('.appearance-view .app-settings-section')).paddingLeft),
    shadow: getComputedStyle(document.querySelector('.appearance-view .app-settings-section')).boxShadow,
    radius: getComputedStyle(document.querySelector('.appearance-view .app-settings-section')).borderRadius,
  }));
  check(measured.font > initialFont && Math.abs(confirmPadding - 36.8) < .2, `Font/button settings not applied: ${JSON.stringify({ ...measured, confirmPadding })}`);
  check(measured.shadow === 'none' && measured.radius === '0px', 'Shadow/radius settings not applied');
  // The unified sidebar shell uses the compact 12px gutter. Both density
  // and spacing scale it once, just as they scale the card padding.
  check(Math.abs(initialSpacing.page - 12) < .02 && Math.abs(measured.pagePadding - 17.25) < .02
    && Math.abs(initialSpacing.card - 16) < .02 && Math.abs(measured.cardPadding - 23) < .02,
  `Spacing settings do not scale adaptive page/card padding: ${JSON.stringify({ initialSpacing, measured })}`);
  for (const width of [320, 393, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 1000 });
    await page.waitForFunction(desktop =>
      Boolean(document.querySelector('[data-app-scroll-panel]')) === desktop, width >= 768);
    await overflow(page, `${width}px spacious + largest font`);
    await wholeLabels(page, `${width}px spacious + largest font`);
  }
  await page.reload({ waitUntil: 'domcontentloaded' });
  check(await page.locator('#appearance-font-scale').inputValue() === '1.4', 'Preferences were not restored on reload');
  await themeIs(page, 'light');
  check(await page.getByRole('radio', { name: 'Light', exact: true }).isChecked(), 'Theme selection was not restored on reload');
  const other = await context.newPage(); track(other);
  await other.goto(`${base}/settings/appearance`, { waitUntil: 'domcontentloaded' });
  await other.locator('.appearance-view').waitFor();
  await range(page, 'appearance-font-scale', 1.1);
  await other.waitForFunction(() => document.documentElement.style.getPropertyValue('--ui-font-scale') === '1.1');
  await page.locator('#appearance-animations').check();
  await other.waitForFunction(() => document.documentElement.dataset.motion === 'full');
  const openColorEditor = page.locator('#appearance-accent-picker');
  await openColorEditor.click();
  const dialog = page.getByRole('dialog');
  const hex = dialog.locator('#appearance-accent-editor-hex');
  const originalHex = await hex.inputValue();
  await hex.fill('#12');
  const draft = await hex.inputValue();
  await other.getByRole('radio', { name: 'Dark', exact: true }).check();
  await themeIs(page, 'dark');
  check(await dialog.isVisible(), 'Cross-tab theme change closed the dialog');
  check(draft === '#12' && await hex.inputValue() === draft, 'Theme change cleared the color draft');
  const focused = await dialog.evaluate(el => {
    el.dataset.testLocaleDialog = 'preserve';
    return el.contains(document.activeElement);
  });
  check(focused, 'Color editor did not receive focus');
  const appearanceUrl = page.url();
  await selectDropdown(other, 'appearance-language', 'ru');
  await page.waitForFunction(() => document.documentElement.lang === 'ru', null, { timeout: 5000 });
  await dialog.getByRole('button', { name: 'Закрыть', exact: true }).first().waitFor();
  check(await dialog.evaluate(el => el.dataset.testLocaleDialog === 'preserve' && el.contains(document.activeElement)), 'Language change replaced the dialog or lost focus');
  check(await hex.inputValue() === draft, 'Language change cleared the color draft');
  await selectDropdown(other, 'appearance-language', 'en');
  await page.waitForFunction(() => document.documentElement.lang === 'en', null, { timeout: 5000 });
  await dialog.getByRole('button', { name: 'Close', exact: true }).first().waitFor();
  check(page.url() === appearanceUrl && await dialog.evaluate(el => el.dataset.testLocaleDialog === 'preserve' && el.contains(document.activeElement)), 'Round-trip language change navigated away or lost focus');
  await hex.fill(originalHex);
  await page.keyboard.press('Escape');
  await page.getByRole('dialog').waitFor({ state: 'hidden' });
  const dropdown = page.locator('#appearance-shadows');
  await dropdown.click();
  await page.locator('#appearance-shadows-menu').waitFor();
  await other.getByRole('radio', { name: 'Light', exact: true }).check();
  await themeIs(page, 'light');
  check(await page.locator('#appearance-shadows-menu').isVisible(), 'Cross-tab theme change closed the dropdown');
  await page.keyboard.press('Escape');
  await page.locator('#appearance-shadows-menu').waitFor({ state: 'hidden' });
  await other.close();
  await page.locator('#appearance-animations').uncheck();
  await page.locator('#appearance-preset-default').click();
  check(await page.locator('#appearance-font-scale').inputValue() === '1', 'Reset did not restore defaults');
  check(!(await page.locator('#appearance-animations').isChecked()), 'Visual presets must preserve the motion preference');
  await openColorEditor.click();
  await page.getByRole('dialog').waitFor();
  await page.keyboard.press('Escape');
  await page.getByRole('dialog').waitFor({ state: 'hidden' });
  check(await openColorEditor.evaluate(el => el === document.activeElement), 'Dialog did not restore focus');
  await page.locator('#appearance-font-scale').focus();
  await page.keyboard.press('ArrowRight');
  check(await page.locator('#appearance-font-scale').inputValue() === '1.05', 'Range is not keyboard accessible');
  await page.locator('#appearance-preset-default').click();
  await page.locator('[data-app-scroll]').evaluate(scroll => { scroll.scrollTop = 0; });
  await page.screenshot({ path: 'screenshots/settings-desktop-light.png', fullPage: true });
  await page.getByRole('radio', { name: 'Dark', exact: true }).check(); await settled(page);
  await page.screenshot({ path: 'screenshots/settings-desktop-dark.png', fullPage: true });
  await selectDropdown(page, 'appearance-language', 'ru');
  await directoryLayout(page, [1034, 1143]);
  await range(page, 'appearance-font-scale', 1.4);
  await page.getByRole('radio', { name: 'Просторная', exact: true }).check();
  await directoryLayout(page, [768, 1034, 1143]);
  await range(page, 'appearance-spacing-scale', 1.25);
  await directoryLayout(page, [768, 1034, 1143]);
  await range(page, 'appearance-spacing-scale', 1);
  for (const width of [320, 393]) {
    await page.setViewportSize({ width, height: 852 });
    await overflow(page, `${width}px Russian spacious + largest font`);
    await wholeLabels(page, `${width}px Russian spacious + largest font`);
  }
  await page.setViewportSize({ width: 393, height: 852 });
  await page.screenshot({ path: 'screenshots/settings-mobile-ru-dark.png', fullPage: true });
  await overflow(page, 'Russian mobile');
  check(await page.getByRole('link', { name: 'Безопасность', exact: true }).count() === 0, 'Guest settings expose a protected Security link');
  await page.goto(`${base}/settings/security`, { waitUntil: 'domcontentloaded' });
  await page.waitForURL('**/login?**');
  check(new URL(page.url()).searchParams.get('redirect') === '/settings/security', 'Security authentication guard was lost');
  await context.close();

  const reduced = await browser.newContext({ reducedMotion: 'reduce', colorScheme: 'dark', viewport: { width: 393, height: 852 } });
  await mockCommercialGuest(reduced);
  await reduced.addInitScript(() => { localStorage.setItem('platform.theme', 'system'); localStorage.setItem('platform.locale', 'en'); });
  const reducedPage = await reduced.newPage(); track(reducedPage);
  await reducedPage.goto(`${base}/settings/appearance`, { waitUntil: 'domcontentloaded' });
  await reducedPage.locator('#appearance-motion-controls > button').click();
  check(await reducedPage.locator('#appearance-speed').isDisabled(), 'System reduced motion is not respected');
  check(await reducedPage.evaluate(() => document.documentElement.dataset.theme === 'dark' && document.documentElement.dataset.motion === 'reduced'), 'System theme/motion not applied');
  await reducedPage.emulateMedia({ colorScheme: 'light' });
  await themeIs(reducedPage, 'light');
  await reducedPage.emulateMedia({ colorScheme: 'dark' });
  await themeIs(reducedPage, 'dark');
  await reducedPage.getByRole('radio', { name: 'Light', exact: true }).check();
  await themeIs(reducedPage, 'light');
  await reducedPage.emulateMedia({ colorScheme: 'light' });
  await reducedPage.emulateMedia({ colorScheme: 'dark' });
  check(await reducedPage.evaluate(() => document.documentElement.dataset.theme === 'light'), 'System appearance overrode explicit Light');
  check(await reducedPage.evaluate(() => !document.getAnimations().some(a => a.animationName?.includes('view-transition'))), 'Reduced motion started a theme animation');
  await reduced.close();

  const blocked = await browser.newContext({ colorScheme: 'dark', locale: 'en-US' });
  await mockCommercialGuest(blocked);
  await blocked.addInitScript(() => {
    Object.defineProperty(window, 'localStorage', { get() { throw new DOMException('Blocked', 'SecurityError'); } });
    Object.defineProperty(document, 'startViewTransition', { value: undefined });
  });
  const initialPage = await blocked.newPage();
  await initialPage.route('**/*', route => {
    const request = route.request();
    const appScript = request.resourceType() === 'script' && new URL(request.url()).pathname !== '/theme-init.js';
    return appScript ? route.abort() : route.continue();
  });
  await initialPage.goto(`${base}/settings/appearance`, { waitUntil: 'domcontentloaded' });
  check(await initialPage.evaluate(() => document.documentElement.dataset.theme === 'dark'), 'Initial theme ignored system dark when storage was blocked');
  check(await initialPage.locator('#app > *').count() === 0, 'Initial theme required loading the application');
  await initialPage.close();
  const blockedPage = await blocked.newPage(); track(blockedPage);
  await blockedPage.goto(`${base}/settings/appearance`, { waitUntil: 'domcontentloaded' });
  await blockedPage.locator('.appearance-view').waitFor();
  await range(blockedPage, 'appearance-font-scale', 1.2);
  check(await blockedPage.evaluate(() => document.documentElement.style.getPropertyValue('--ui-font-scale') === '1.2'), 'Blocked storage prevented session preferences');
  await blockedPage.getByRole('radio', { name: 'Light', exact: true }).check();
  await themeIs(blockedPage, 'light');
  await blocked.close();

  for (const theme of ['light', 'dark']) {
    const tonal = await browser.newContext({ viewport: { width: 320, height: 920 }, reducedMotion: 'reduce' });
    await mockCommercialGuest(tonal);
    await tonal.addInitScript((theme) => {
      localStorage.setItem('platform.locale', 'en');
      localStorage.setItem('platform.theme', theme);
      localStorage.setItem('platform.appearance.v1', JSON.stringify({
        colorMode: 'accent', accentColor: '#D97706', fontScale: 1.4,
      }));
    }, theme);
    const tonalPage = await tonal.newPage();
    track(tonalPage);
    await tonalPage.goto(`${base}/settings/appearance`, { waitUntil: 'domcontentloaded' });
    await tonalPage.locator('.appearance-view').waitFor();
    const token = (page) => page.evaluate(() => {
      const root = document.documentElement;
      const styles = getComputedStyle(root);
      return ['--bg', '--card', '--overlay-surface', '--surface', '--text-1'].map((name) => styles.getPropertyValue(name));
    });
    const amber = await token(tonalPage);
    check(await tonalPage.getByRole('radio', { name: 'Full palette' }).isChecked(), 'Legacy accent was not migrated');
    check(amber.every((color) => color.startsWith('#')), 'The chosen hue must be applied to site surfaces');
    const help = tonalPage.getByRole('button', { name: 'Help: Colors', exact: true });
    await help.focus();
    await tonalPage.getByRole('tooltip').filter({ hasText: 'Full palette colors' }).waitFor();
    await tonalPage.keyboard.press('Escape');
    const swatch = await tonalPage.locator('#appearance-accent-picker').evaluate((input) => {
      const style = getComputedStyle(input);
      return { padding: style.padding, radius: style.borderRadius };
    });
    check(swatch.padding === '0px' && parseFloat(swatch.radius) > 0, 'The color swatch must fill its rounded outline');
    await selectDropdown(tonalPage, 'appearance-palette', 'emerald_fresh');
    const emerald = await token(tonalPage);
    check(emerald.every((color, index) => color !== amber[index]), 'A new hue must recolor every tonal layer');
    await overflow(tonalPage, `Tonal palette ${theme}, 320px, 140% font`);
    await tonal.close();
  }

  for (const theme of ['light', 'dark']) {
    const custom = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    await mockCommercialGuest(custom);
    await custom.addInitScript(
      ({ theme }) => {
        localStorage.setItem('platform.locale', 'en');
        localStorage.setItem('platform.theme', theme);
        localStorage.setItem(
          'platform.appearance.v1',
          JSON.stringify({
            colorMode: 'custom',
            accentColor: '#FACC15',
            backgroundColor: theme === 'dark' ? '#101A2B' : '#FFF7E6',
          }),
        );
      },
      { theme },
    );
    const customPage = await custom.newPage();
    track(customPage);
    await customPage.goto(`${base}/settings/appearance`, { waitUntil: 'domcontentloaded' });
    await customPage.locator('.appearance-view').waitFor();
    await customPage.locator('#appearance-reset-all').click();
    await customPage.getByRole('dialog').getByRole('button', { name: 'Reset settings', exact: true }).waitFor();
    const customMeasured = await customPage.evaluate(() => {
      const rgb = (value) => value.match(/[\d.]+/g)?.slice(0, 3).map(Number) ?? [];
      const luminance = (value) => {
        const channels = rgb(value);
        if (channels.length !== 3) return null;
        const linear = channels.map((channel) => {
          const v = channel / 255;
          return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
        });
        return 0.2126 * linear[0] + 0.7152 * linear[1] + 0.0722 * linear[2];
      };
      const contrast = (a, b) => {
        const first = luminance(a);
        const second = luminance(b);
        if (first === null || second === null) return 0;
        return (Math.max(first, second) + 0.05) / (Math.min(first, second) + 0.05);
      };
      const button = getComputedStyle(
        document.querySelector('[role="dialog"] .app-button--primary'),
      );
      const card = getComputedStyle(document.querySelector('.appearance-view .app-settings-section'));
      return {
        button: contrast(button.color, button.backgroundColor),
        text: contrast(card.color, card.backgroundColor),
        theme: document.documentElement.dataset.theme,
      };
    });
    check(customMeasured.theme === theme, `Custom palette theme mismatch: ${JSON.stringify(customMeasured)}`);
    check(
      customMeasured.button >= 4.5 && customMeasured.text >= 4.5,
      `Custom palette contrast is unreadable: ${JSON.stringify(customMeasured)}`,
    );
    await custom.close();
  }

  check(errors.length === 0, errors.join('\n'));
  console.log('APPEARANCE CHECKS PASSED: synchronized theme, ten rapid changes, zero-duration and fallback switches, system/reduced motion, density/font/padding/radius/shadows, persistence, multi-tab RU/EN without dialog, draft or focus reset, 320–1440px, guards and blocked storage.');
} catch (error) { console.error(errors.join('\n')); throw error; }
finally { await browser.close(); }
