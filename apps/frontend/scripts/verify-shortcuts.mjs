import assert from 'node:assert/strict';
import { launchBrowser, mockDefaultBranding } from './e2e-support.mjs';

const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
const browser = await launchBrowser();
try {
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  await mockDefaultBranding(context);
  await context.addInitScript(() => localStorage.setItem('platform.locale', 'en'));
  const desktopSettings = await context.newPage();
  await desktopSettings.emulateMedia({ reducedMotion: 'no-preference' });
  await desktopSettings.addInitScript(() => {
    window.settingsDesktopSlides = [];
    document.addEventListener('transitionrun', (event) => {
      if (event.propertyName !== 'transform' || !event.target.matches('.app-settings-page')) return;
      window.settingsDesktopSlides.push(...[...event.target.classList].filter((name) =>
        /^page-slide-(?:up|down)-enter-active$/.test(name)));
    });
  });
  await desktopSettings.goto(`${base}/settings`);
  const side = desktopSettings.locator('.app-settings-page-frame__sidebar');
  const activeSection = side.locator('[aria-current="page"]');
  const appearance = desktopSettings.locator('.appearance-view');
  const shellScroll = desktopSettings.locator('[data-app-scroll]');
  const panel = desktopSettings.locator('[data-app-scroll-panel]');
  await appearance.waitFor();
  assert.equal(await activeSection.getAttribute('data-settings-section-link'), 'settings-appearance');
  assert.equal(await desktopSettings.locator('[data-page-back]').count(), 0);
  const sideWidth = await side.boundingBox();
  const contentWidth = await appearance.boundingBox();
  assert.ok(sideWidth.x + sideWidth.width < contentWidth.x);
  const workspace = desktopSettings.locator('.app-workspace-sidebar');
  const toggle = workspace.getByRole('button', { name: 'Collapse sidebar', exact: true });
  const expandedWidth = (await workspace.boundingBox()).width;
  const shell = desktopSettings.locator('.app-workspace-shell');
  const waitForSidebar = () => shell.evaluate(el => Promise.all(el.getAnimations().map(animation => animation.finished)));
  await toggle.click();
  await waitForSidebar();
  const collapsedWidth = (await workspace.boundingBox()).width;
  const wideContent = await appearance.boundingBox();
  assert.ok(collapsedWidth < expandedWidth);
  assert.ok(wideContent.width > 850, 'Desktop settings should use the workspace width');
  assert.equal(wideContent.width - contentWidth.width, expandedWidth - collapsedWidth,
    'Settings occupy the entire width freed by the workspace sidebar');
  await workspace.getByRole('button', { name: 'Expand sidebar', exact: true }).click();
  await waitForSidebar();
  assert.deepEqual(await appearance.boundingBox(), contentWidth);
  const panelBox = await panel.boundingBox();
  assert.equal(contentWidth.width, panelBox.width);
  const rail = desktopSettings.getByRole('scrollbar');
  await rail.waitFor();
  const railBox = await rail.boundingBox();
  assert.equal(panelBox.y, sideWidth.y, 'The viewport and the section list start on the same line');
  const headerBox = await desktopSettings.locator('.app-header').boundingBox();
  assert.equal(panelBox.y - headerBox.y - headerBox.height, 12, 'Desktop settings start close to the header');
  assert.equal(900 - panelBox.y - panelBox.height, 12, 'Compact workspace gutters match above and below settings');
  const corners = await panel.evaluate((element) => {
    const root = document.documentElement;
    const viewport = element.getBoundingClientRect();
    const cards = [...element.querySelectorAll('.app-settings-section')];
    const sample = (card, edge, y) => {
      const bounds = card.getBoundingClientRect();
      element.scrollTop += bounds.top + bounds.height / 3 - edge;
      return [bounds.left + 1, (bounds.left + bounds.right) / 2, bounds.right - 2]
        .map(x => card.contains(document.elementFromPoint(x, y)));
    };
    const sampleEdges = () => [
      sample(cards[1], viewport.top, viewport.top + 2),
      sample(cards.at(-1), viewport.bottom, viewport.bottom - 2),
    ];
    const scale = root.style.getPropertyValue('--ui-radius-scale');
    const previousScroll = element.scrollTop;
    try {
      const style = getComputedStyle(element);
      const radius = style.borderTopLeftRadius;
      const frame = {
        background: style.backgroundColor,
        stroke: style.borderTopWidth,
        outline: style.outlineStyle,
        padding: style.padding,
        nativeScrollbar: style.scrollbarWidth,
        radius,
        cardRadius: getComputedStyle(cards[0]).borderTopLeftRadius,
        cardStroke: getComputedStyle(cards[0]).borderTopWidth,
        cardShadow: getComputedStyle(cards[0]).boxShadow,
        fillsViewport: cards[0].getBoundingClientRect().width === viewport.width,
      };
      const curved = sampleEdges();
      root.style.setProperty('--ui-radius-scale', '0');
      return { frame, curved, square: sampleEdges() };
    } finally {
      if (scale) root.style.setProperty('--ui-radius-scale', scale);
      else root.style.removeProperty('--ui-radius-scale');
      element.scrollTop = previousScroll;
    }
  });
  const { radius } = corners.frame;
  assert.deepEqual(corners.frame, {
    background: 'rgba(0, 0, 0, 0)', stroke: '0px', outline: 'none', padding: '0px', nativeScrollbar: 'none',
    radius, cardRadius: radius, cardStroke: '1px', cardShadow: 'none', fillsViewport: true,
  }, 'Flat cards fill the rounded pane without an inner gutter');
  assert.ok(railBox.x > panelBox.x + panelBox.width, 'The separate scrollbar sits outside the clipping edge');
  assert.equal(railBox.y - panelBox.y, parseFloat(radius));
  assert.equal(panelBox.y + panelBox.height - railBox.y - railBox.height, parseFloat(radius));
  assert.deepEqual(corners.curved, [[false, true, false], [false, true, false]],
    'The rounded scrollport clips both corners of the cards at the top and at the bottom');
  assert.deepEqual(corners.square, [[true, true, true], [true, true, true]],
    'The corners of the cards stay visible when the radius setting is zero');
  const firstPixels = await panel.evaluate((element) => {
    const first = element.querySelector('.app-settings-section');
    const top = element.getBoundingClientRect().top;
    try {
      return [0, 1, 2, 3].map((position) => {
        element.scrollTop = position;
        return [element.getBoundingClientRect().top, top - first.getBoundingClientRect().top];
      });
    } finally {
      element.scrollTop = 0;
    }
  });
  assert.deepEqual(firstPixels, [0, 1, 2, 3].map(position => [panelBox.y, position]),
    'The first card moves one pixel at a time without moving the pane');
  assert.equal(await shellScroll.evaluate(el => el.scrollHeight - el.clientHeight), 0);
  const railThumb = rail.locator('.app-scroll-rail__thumb');
  const idleThumb = await railThumb.boundingBox();
  await rail.press('End');
  assert.equal(await rail.evaluate(el => el.matches(':focus-visible')), true);
  assert.equal(await rail.evaluate(el => getComputedStyle(el).outlineStyle), 'none');
  assert.equal(await railThumb.evaluate(el => getComputedStyle(el).outlineStyle), 'none');
  const focusedThumb = await railThumb.boundingBox();
  assert.ok(focusedThumb.width > idleThumb.width, 'Keyboard focus highlights only the thumb');
  assert.equal(focusedThumb.height, idleThumb.height, 'Keyboard focus preserves thumb travel');
  await desktopSettings.waitForFunction(() => {
    const pane = document.querySelector('[data-app-scroll-panel]');
    return pane.scrollTop === pane.scrollHeight - pane.clientHeight;
  });
  await rail.press('Home');
  const thumb = await railThumb.boundingBox();
  await desktopSettings.mouse.move(thumb.x + thumb.width / 2, thumb.y + thumb.height / 2);
  await desktopSettings.mouse.down();
  await desktopSettings.mouse.move(thumb.x + thumb.width / 2, thumb.y + thumb.height / 2 + 35);
  await desktopSettings.mouse.up();
  await desktopSettings.waitForFunction(() => document.querySelector('[data-app-scroll-panel]').scrollTop > 0);
  await rail.press('Home');
  await desktopSettings.mouse.move(panelBox.x + panelBox.width / 2, panelBox.y + panelBox.height / 2);
  await desktopSettings.mouse.wheel(0, 320);
  await desktopSettings.waitForFunction(() => document.querySelector('[data-app-scroll-panel]').scrollTop === 320);
  assert.deepEqual(await side.boundingBox(), sideWidth);
  assert.equal(await shellScroll.evaluate(el => el.scrollTop), 0);
  const navigationLink = side.locator('[data-settings-section-link="settings-navigation"]');
  const shortcutsLink = side.locator('[data-settings-section-link="settings-shortcuts"]');
  await navigationLink.press('Enter');
  await desktopSettings.waitForURL(`${base}/settings/navigation`);
  await desktopSettings.waitForFunction(() => window.settingsDesktopSlides.length === 1);
  assert.equal(await activeSection.getAttribute('data-settings-section-link'), 'settings-navigation');
  assert.ok(await navigationLink.evaluate((link) => link === document.activeElement));
  assert.deepEqual(await panel.boundingBox(), panelBox, 'A short section must not move or resize the panel');
  assert.deepEqual(await side.boundingBox(), sideWidth);
  assert.equal(await panel.evaluate(el => el.scrollTop), 0);
  await rail.waitFor({ state: 'hidden' });
  await shortcutsLink.press('Enter');
  await desktopSettings.waitForURL(`${base}/settings/shortcuts`);
  await desktopSettings.waitForFunction(() => window.settingsDesktopSlides.length === 2);
  assert.equal(await activeSection.getAttribute('data-settings-section-link'), 'settings-shortcuts');
  assert.deepEqual(await desktopSettings.evaluate(() => window.settingsDesktopSlides),
    ['page-slide-up-enter-active', 'page-slide-down-enter-active']);
  await desktopSettings.goBack();
  await activeSection.and(navigationLink).waitFor();
  await desktopSettings.goBack();
  await appearance.waitFor();
  assert.equal(await activeSection.getAttribute('data-settings-section-link'), 'settings-appearance');
  await desktopSettings.locator('.app-settings-page-frame[data-app-page-transition]').waitFor({ state: 'detached' });
  await desktopSettings.waitForFunction(() => document.querySelector('[data-app-scroll-panel]').scrollTop === 320);
  assert.equal(await shellScroll.evaluate(el => el.scrollTop), 0);
  await desktopSettings.setViewportSize({ width: 390, height: 844 });
  await desktopSettings.locator('main .app-settings-page__directory').waitFor();
  assert.equal(await appearance.count(), 0, 'Mobile settings still open to the section list');
  assert.equal(await side.count(), 0);
  assert.equal(await panel.count(), 0, 'Mobile settings use the shell scroll');
  await desktopSettings.setViewportSize({ width: 1280, height: 900 });
  await appearance.waitFor();
  assert.equal(await activeSection.getAttribute('data-settings-section-link'), 'settings-appearance');
  assert.equal(new URL(desktopSettings.url()).pathname, '/settings');
  const outlines = desktopSettings.getByRole('switch', { name: 'Card outlines' });
  const firstCard = appearance.locator('.app-settings-section').first();
  const buttonBorders = () => firstCard.locator('.app-radio-group--cards .app-radio').evaluateAll(
    options => options.map(option => getComputedStyle(option).borderTopColor),
  );
  const panelGeometry = () => panel.evaluate((element) => {
    const box = node => {
      const { x, y, width, height } = node.getBoundingClientRect();
      return [x, y, width, height];
    };
    const cards = [...element.querySelectorAll('.app-settings-section')];
    return [box(element), element.scrollTop, element.scrollHeight, ...cards.map(box)];
  });
  await outlines.scrollIntoViewIfNeeded();
  assert.equal(await outlines.isChecked(), false);
  assert.equal(await firstCard.evaluate(el => getComputedStyle(el).borderTopColor), 'rgba(0, 0, 0, 0)');
  const before = await panelGeometry();
  const choices = await buttonBorders();
  assert.equal(choices.length, 3);
  assert.ok(choices.every(color => color !== 'rgba(0, 0, 0, 0)'), 'Unselected theme controls have visible edges too');
  await outlines.press('Space');
  assert.equal(await outlines.isChecked(), true);
  assert.deepEqual(await panelGeometry(), before, 'Showing the outline must not move any card or change the scroll offset');
  await desktopSettings.waitForFunction(
    () => getComputedStyle(document.querySelector('.appearance-view .app-settings-section')).borderTopColor !== 'rgba(0, 0, 0, 0)',
  );
  await outlines.press('Space');
  assert.equal(await outlines.isChecked(), false);
  assert.deepEqual(await panelGeometry(), before, 'Hiding the outline must not move any card or change the scroll offset');
  await desktopSettings.waitForFunction(
    () => getComputedStyle(document.querySelector('.appearance-view .app-settings-section')).borderTopColor === 'rgba(0, 0, 0, 0)',
  );
  assert.equal(await firstCard.evaluate(el => getComputedStyle(el).borderTopWidth), '1px');
  assert.deepEqual(await buttonBorders(), choices, 'The preference must not hide control borders');
  await rail.press('End');
  const reset = desktopSettings.locator('#appearance-reset-all');
  assert.deepEqual(await reset.evaluate(button => {
    const viewport = button.closest('[data-app-scroll-panel]');
    const outer = viewport.getBoundingClientRect();
    const inner = button.getBoundingClientRect();
    const { borderBottomLeftRadius, borderBottomRightRadius } = getComputedStyle(button);
    return [
      inner.left === outer.left && inner.right === outer.right && inner.bottom === outer.bottom,
      borderBottomLeftRadius === getComputedStyle(viewport).borderBottomLeftRadius,
      borderBottomRightRadius === getComputedStyle(viewport).borderBottomRightRadius,
    ];
  }), [true, true, true], 'A flush reset button keeps its whole border inside the rounded scroll edge');
  const transparency = desktopSettings.getByRole('switch', { name: 'Reduce transparency' });
  const lines = desktopSettings.getByRole('switch', { name: 'Ruled lines in notes' });
  await lines.waitFor();
  await outlines.check();
  await transparency.check();
  await desktopSettings.reload();
  assert.equal(await transparency.isChecked(), true);
  assert.equal(await outlines.isChecked(), true, 'An explicit choice to enable outlines persists after reload');
  await outlines.uncheck();
  assert.equal(await desktopSettings.locator('html').getAttribute('data-transparency'), 'opaque');
  await desktopSettings.locator('#appearance-accent-picker').click();
  const dialog = desktopSettings.getByRole('dialog');
  await dialog.waitFor();
  assert.equal(await dialog.evaluate(el => getComputedStyle(el.closest('.app-dialog'), '::before').backdropFilter), 'blur(0px)');
  await desktopSettings.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await transparency.uncheck();
  assert.equal(await desktopSettings.locator('html').getAttribute('data-transparency'), null);
  await lines.uncheck();
  await desktopSettings.goto(`${base}/__dev/components`);
  await desktopSettings.locator('#demo-multiline').waitFor();
  assert.equal(await desktopSettings.locator('.app-input__rules').count(), 0);
  await desktopSettings.goto(`${base}/settings`);
  assert.equal(await lines.isChecked(), false, 'The moved setting still affects notes and persists');
  await lines.check();
  await desktopSettings.close();

  const page = await context.newPage();
  await page.emulateMedia({ reducedMotion: 'no-preference' });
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

  await page.evaluate(() => {
    window.recordingMotion = [];
    document.addEventListener('transitionrun', event => {
      if (!event.target.matches('.app-toast--accent')) return;
      const direction = event.target.classList.contains('toast-enter-active') ? 'enter' : 'leave';
      window.recordingMotion.push(`${direction}:${event.propertyName}`);
    });
  });
  await spotlightKey.click();
  const capture = page.locator('.app-toast--accent');
  await capture.waitFor();
  assert.match(await capture.innerText(), /Press the new shortcut/);
  assert.equal(await capture.locator('svg use').count(), 1);
  assert.equal(await capture.evaluate(el => getComputedStyle(el.closest('.app-toast-host')).position), 'fixed');
  assert.match(await capture.innerText(), /Esc or click elsewhere/);
  await page.waitForFunction(() => window.recordingMotion.includes('enter:clip-path') &&
    window.recordingMotion.includes('enter:translate'));
  await page.locator('.app-toast--accent:not(.toast-enter-active)').waitFor();
  await page.keyboard.press('Escape');
  await capture.waitFor({ state: 'detached' });
  assert.deepEqual((await page.evaluate(() => window.recordingMotion)).sort(),
    ['enter:clip-path', 'enter:translate', 'leave:clip-path', 'leave:translate']);
  assert.equal(await spotlightKey.getAttribute('aria-pressed'), 'false');
  await spotlightKey.click();
  await capture.waitFor();
  await page.getByRole('heading', { name: 'Keyboard shortcuts', level: 2 }).click();
  await capture.waitFor({ state: 'detached' });
  assert.equal(await spotlightKey.getAttribute('aria-keyshortcuts'), 'Control+K Meta+K');
  const recordingHint = page.getByRole('switch', { name: 'Show a shortcut recording notice' });
  await recordingHint.uncheck();
  await spotlightKey.click();
  assert.equal(await capture.count(), 0);
  await page.keyboard.press('a');
  const errorToast = page.locator('.app-toast--error');
  await errorToast.filter({ hasText: 'function key' }).waitFor();
  await page.keyboard.press('Escape');
  await errorToast.waitFor({ state: 'detached' });
  await recordingHint.check();
  const measureRows = () => page.locator('.app-settings-row').evaluateAll(rows =>
    rows.map(row => [row.offsetTop, row.offsetHeight]));
  const rowsBeforeError = await measureRows();
  await spotlightKey.click();
  const captureId = await capture.getAttribute('id');
  await page.keyboard.press('a');
  await errorToast.filter({ hasText: 'function key' }).waitFor();
  assert.equal(await errorToast.getAttribute('id'), captureId);
  assert.equal(await spotlightKey.getAttribute('aria-describedby'), captureId);
  assert.equal(await spotlightKey.getAttribute('aria-invalid'), 'true');
  assert.deepEqual(await measureRows(), rowsBeforeError);
  await page.keyboard.press('Alt+ArrowDown');
  await errorToast.filter({ hasText: 'already assigned' }).waitFor();
  assert.equal(await errorToast.getAttribute('id'), captureId);
  assert.deepEqual(await measureRows(), rowsBeforeError);
  assert.equal(await spotlight.count(), 0);
  await page.keyboard.press('Alt+F8');
  await errorToast.waitFor({ state: 'detached' });
  assert.equal(await spotlightKey.getAttribute('aria-invalid'), null);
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

  const rowActions = (key) => gallery.locator(`[data-row-key="${key}"] button[aria-haspopup="menu"]`);
  const rowMenuItem = (name) => gallery.getByRole('menuitem', { name, exact: true });
  const toastHost = gallery.locator('.app-toast-host');
  await rowActions('en').click();
  const copy = rowMenuItem('Copy row');
  assert.equal(await copy.getAttribute('aria-keyshortcuts'), 'Control+C Meta+C');
  await copy.hover();
  const shortcutTip = gallery.getByRole('tooltip').filter({ hasText: /^(Ctrl|\u2318)\+C$/ });
  assert.equal(await shortcutTip.count(), 0, 'The shortcut must wait for sustained hover');
  await shortcutTip.waitFor({ timeout: 2500 });
  await copy.click();
  await shortcutTip.waitFor({ state: 'hidden' });
  await toastHost.getByText('Row copied. Select where to paste it.').waitFor();
  await rowActions('de').click();
  await rowMenuItem('Paste below').click();
  await toastHost.getByText('Row pasted.', { exact: true }).waitFor();
  await rowActions('en').click();
  await rowMenuItem('Delete').click();
  assert.equal(await toastHost.getByText('Row deleted.', { exact: true }).count(), 0);
  const deletion = gallery.getByRole('dialog', { name: /Delete/ });
  await deletion.getByRole('button', { name: 'Delete', exact: true }).click();
  await toastHost.getByText('Row deleted.', { exact: true }).waitFor();
  assert.equal(await rowActions('en').count(), 0);
  assert.equal(await toastHost.count(), 1);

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
    await navigation.click();
    await settings.waitForURL(`${base}/settings/navigation`);
    const preferenceRows = settings.getByRole('main').locator('.app-settings-row');
    await settings.locator('#settings-mobile-page-swipe').waitFor();
    const size = await preferenceRows.evaluateAll(rows => rows.map(row => row.getBoundingClientRect().height));
    assert.equal(size.length, 3);
    assert.ok(Math.max(...size) <= 68 && Math.max(...size) - Math.min(...size) <= 4,
      `Preference switches use equal compact rows: ${size}`);
    assert.equal(await settings.locator('#settings-note-rules, #settings-shortcut-recording-hint').count(), 0);
    if (locale === 'en') {
      await settings.setViewportSize({ width: 500, height: 740 });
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
      await settings.locator('[data-row-key="en"] button[aria-haspopup="dialog"]').click();
      const duplicate = settings.getByRole('dialog').locator('[data-menu-id="duplicate"]');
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
