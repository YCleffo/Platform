import { mkdirSync } from 'node:fs';
import { launchBrowser, mockCommercialGuest, selectDropdown } from './e2e-support.mjs';

const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
const artifacts = process.env.PLATFORM_VERIFY_OUTPUT ?? 'screenshots';
const browser = await launchBrowser();
const errors = [];
let activePage;
const check = (value, message) => {
  if (!value) throw new Error(message);
};
mkdirSync(artifacts, { recursive: true });
async function bounds(page) {
  // Resize and drill/cascade replacement schedule layout on the next frame.
  // Measure the positioned panels, including their entrance animation.
  await page.waitForFunction(() => {
    const panels = [...document.querySelectorAll('.app-menu:not([inert]) .app-menu__panel')];
    return (
      panels.length > 0 &&
      panels.every((panel) => {
        const rect = panel.getBoundingClientRect();
        return (
          rect.left >= 0 &&
          rect.top >= 0 &&
          rect.right <= innerWidth + 1 &&
          rect.bottom <= innerHeight + 1
        );
      })
    );
  });
  for (const panel of await page.locator('.app-menu:not([inert]) .app-menu__panel').all()) {
    const box = await panel.boundingBox();
    const size = page.viewportSize();
    check(
      box &&
        box.x >= 0 &&
        box.y >= 0 &&
        box.x + box.width <= size.width + 1 &&
        box.y + box.height <= size.height + 1,
      `Menu outside viewport: ${JSON.stringify(box)}`,
    );
  }
  check(
    await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1),
    'Menu caused horizontal overflow',
  );
}
try {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await mockCommercialGuest(context);
  await context.addInitScript(() => {
    localStorage.setItem('platform.locale', 'en');
    localStorage.setItem('platform.theme', 'dark');
  });
  const page = await context.newPage();
  const activeMenu = page.locator('.app-menu:not([inert])');
  activePage = page;
  page.on('pageerror', (error) => errors.push(error.stack || String(error)));
  page.on('console', (message) => {
    if (message.type() !== 'error') return;
    if (message.location().url === base + '/api/control/me' && message.text().includes('401')) return;
    const pathname = message.location().url ? new URL(message.location().url, base).pathname : '';
    errors.push([pathname, message.text()].filter(Boolean).join(' '));
  });
  await page.goto(`${base}/__dev/components`, { waitUntil: 'networkidle' });
  await selectDropdown(page, 'demo-single', 'en');
  check(
    (await page.locator('#demo-single').innerText()) === 'English',
    'Single choice did not update',
  );
  await page.locator('#demo-single').focus();
  await page.keyboard.press('ArrowUp');
  check(
    await activeMenu.locator('[data-menu-id="disabled"]').evaluate((el) => el === document.activeElement),
    'ArrowUp did not focus the final item',
  );
  await page.keyboard.press('Enter');
  check(
    (await page.locator('#demo-single').getAttribute('aria-expanded')) === 'true',
    'Disabled choice closed the menu',
  );
  await page.keyboard.press('Home');
  await page.keyboard.press('Enter');
  check(
    (await page.locator('#demo-single').innerText()) === 'Русский',
    'Keyboard selection failed',
  );
  check(
    await page.locator('#demo-single').evaluate((el) => el === document.activeElement),
    'Selection did not restore focus',
  );
  await page.locator('#demo-search').click();
  const searchFocus = await page
    .locator('.app-menu').getByRole('searchbox')
    .evaluate((el) => {
      const native = getComputedStyle(el);
      const field = getComputedStyle(el.parentElement);
      return { native: native.outlineStyle !== 'none' || native.boxShadow !== 'none', field: field.outlineStyle };
    });
  check(!searchFocus.native, 'Search input must not draw a second focus ring');
  check(searchFocus.field === 'solid', 'Search field keeps the shared input focus ring');
  await page.locator('.app-menu').getByRole('searchbox').fill('deu');
  check((await activeMenu.locator('[data-menu-id]').count()) === 1, 'Search did not filter the open menu');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Enter');
  check(
    (await page.locator('#demo-search').innerText()) === 'Deutsch',
    'Search keyboard selection failed',
  );
  await page.locator('#demo-search').click();
  await page.locator('.app-menu').getByRole('searchbox').fill('missing');
  await page.getByRole('status').filter({ hasText: 'Nothing found' }).waitFor();
  await page.keyboard.press('Escape');
  await page.locator('#demo-multiple').click();
  await activeMenu.locator('[data-menu-id="en"]').click();
  check(
    (await activeMenu.locator('[data-menu-id="ru"]').getAttribute('aria-checked')) === 'true' &&
      (await activeMenu.locator('[data-menu-id="en"]').getAttribute('aria-checked')) === 'true',
    'Multiple selection did not persist',
  );
  for (const id of ['de', 'es', 'fr', 'ja']) await activeMenu.locator(`[data-menu-id="${id}"]`).click();
  await page.keyboard.press('Escape');
  // The gallery uses five lanes on wide screens. Give the actual card room for
  // at least three chips before testing what happens when its field narrows.
  await page.setViewportSize({ width: 2320, height: 1000 });
  const chips = page.locator('#demo-multiple .app-dropdown__chips > .app-dropdown__chip:not(.app-dropdown__chip--more)');
  await page.waitForFunction(() => document.querySelectorAll('#demo-multiple .app-dropdown__chips > .app-dropdown__chip:not(.app-dropdown__chip--more)').length > 2);
  const wideCount = await chips.count();
  const hidden = page.locator('#demo-multiple .app-dropdown__chips > .app-dropdown__chip--more');
  check(wideCount === 6 ? !(await hidden.count()) : (await hidden.innerText()) === `+${6 - wideCount}`, 'Overflow reports only hidden choices');
  await page.locator('#demo-multiple').locator('..').evaluate(control => { control.style.width = '175px'; });
  await page.waitForFunction(count => document.querySelectorAll('#demo-multiple .app-dropdown__chips > .app-dropdown__chip:not(.app-dropdown__chip--more)').length < count, wideCount);
  check((await hidden.innerText()) === `+${6 - await chips.count()}`, 'Resizing recomputes visible and hidden choices');
  await page.locator('#demo-multiple').locator('..').evaluate(control => { control.style.width = ''; });
  const multipleHeight = (await page.locator('#demo-multiple').boundingBox())?.height ?? 0;
  check(multipleHeight <= 56, `Multiple trigger wrapped to a second line: ${multipleHeight}px`);
  await page
    .locator('#demo-multiple')
    .locator('..')
    .getByRole('button', { name: 'Clear selection', exact: true })
    .click();
  check(
    (await page.locator('#demo-multiple').innerText()) === 'Choose an option',
    'Clear selection failed',
  );

  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.locator('#demo-hierarchy').click();
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowRight');
  await page.keyboard.press('ArrowRight');
  check(
    (await page.locator('.app-menu:not([inert]) .app-menu__panel').count()) === 3,
    'Desktop hierarchy is not a three-panel cascade',
  );
  await bounds(page);
  const panels = await page.locator('.app-menu:not([inert]) .app-menu__panel').all();
  const boxes = await Promise.all(panels.map((panel) => panel.boundingBox()));
  for (let index = 1; index < boxes.length; index++) {
    const [left, right] = [boxes[index - 1], boxes[index]].sort((a, b) => a.x - b.x);
    check(
      Math.abs(left.x + left.width - right.x - 3) < 0.5,
      'Cascading panels overlap by 3px without leaving a gap',
    );
  }
  const [parent, child] = boxes;
  const opensRight = child.x > parent.x;
  const parentEdge = opensRight ? parent.x + parent.width : parent.x;
  const childEdge = opensRight ? child.x : child.x + child.width;
  const toolsRow = await activeMenu.locator('[data-menu-id="tools"]').boundingBox();
  const crossingY = (Math.max(toolsRow.y, child.y) + Math.min(toolsRow.y + toolsRow.height, child.y + child.height)) / 2;
  const crossingX = (parentEdge + childEdge) / 2;
  check(await page.evaluate(({ x, y }) =>
    document.elementFromPoint(x, y)?.closest('.app-menu__panel')?.getAttribute('data-menu-depth') === '1',
  { x: crossingX, y: crossingY }), 'The child is painted above the parent in the overlap');
  await page.mouse.move(parentEdge + (opensRight ? -3 : 3), crossingY);
  await page.mouse.move(crossingX, crossingY, { steps: 8 });
  // Dwell longer than the intentional leave delay. The seam isn't outside the menu.
  await page.waitForTimeout(240);
  await page.mouse.move(childEdge + (opensRight ? 3 : -3), crossingY, { steps: 8 });
  check((await page.locator('.app-menu:not([inert]) .app-menu__panel').count()) === 3, 'A slow move across the seam keeps the full cascade open');
  await page.screenshot({ path: `${artifacts}/menus-desktop-cascade.png`, animations: 'disabled' });
  // Keep the trigger in view during the resize test, independently of the gallery's
  // responsive grid reflow. A separate test below scrolls the trigger out of view.
  const resizeCard = page.locator('.app-card').filter({ has: page.locator('#demo-hierarchy') });
  const resizeCardStyle = await resizeCard.getAttribute('style');
  await resizeCard.evaluate(card => Object.assign(card.style, {
    position: 'fixed', top: '128px', right: '24px', width: 'min(320px, calc(100vw - 48px))',
  }));
  await page.setViewportSize({ width: 393, height: 852 });
  await page.waitForFunction(() => document.querySelectorAll('.app-menu:not([inert]) .app-menu__panel').length === 1);
  await bounds(page);
  const popupId = await page.locator('#demo-hierarchy').getAttribute('aria-controls');
  check(
    popupId && (await page.locator(`[id="${popupId}"]`).getAttribute('role')) === 'menu',
    'Popup controls reference broke in mobile hierarchy',
  );
  await page.setViewportSize({ width: 1440, height: 1000 });
  await page.waitForFunction(() => document.querySelectorAll('.app-menu:not([inert]) .app-menu__panel').length === 3);
  // Keep a nested menu open across cascade/drill replacement. Its new height
  // must be measured, including on the smallest supported viewport.
  for (const width of [320, 393, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 852 });
    await page.waitForFunction(() =>
      [...document.querySelectorAll('.app-menu:not([inert]) .app-menu__panel')].every((panel) => {
        const rect = panel.getBoundingClientRect();
        return (
          rect.left >= 0 &&
          rect.top >= 0 &&
          rect.right <= innerWidth + 1 &&
          rect.bottom <= innerHeight + 1
        );
      }),
    );
    await bounds(page);
  }
  await page.keyboard.press('ArrowLeft');
  check(
    await activeMenu.locator('[data-menu-id="design"]').evaluate((el) => el === document.activeElement),
    'Back did not restore parent focus',
  );
  await page.keyboard.press('ArrowLeft');
  await page.keyboard.press('Escape');
  await resizeCard.evaluate((card, style) => {
    if (style === null) card.removeAttribute('style');
    else card.setAttribute('style', style);
  }, resizeCardStyle);
  await page.locator('#demo-hierarchy').click();
  await page.locator('.app-menu').getByRole('searchbox').fill('hex');
  await activeMenu.locator('[data-menu-id="colors"]').click();
  check(
    (await page.locator('#demo-hierarchy').innerText()) === 'Colors',
    'Deep search did not select leaf',
  );

  await page.locator('#demo-dialog-open').click();
  await page.getByRole('dialog').waitFor();
  await page.locator('#demo-dialog').click();
  await page.locator('.app-menu').getByRole('searchbox').fill('english');
  await bounds(page);
  check(
    (await page.getByRole('dialog').locator('[role="menu"]').count()) === 1,
    'Menu escaped modal accessibility/focus scope',
  );
  await page.keyboard.press('Escape');
  check(await page.getByRole('dialog').isVisible(), 'Menu Escape closed parent dialog');
  const dialogMenuLayer = page.locator('#demo-dialog-menu-layer');
  await dialogMenuLayer.waitFor({ state: 'detached' });
  await page.locator('#demo-dialog').click();
  await dialogMenuLayer.waitFor();
  await page.waitForFunction(() => getComputedStyle(document.querySelector('#demo-dialog-menu-layer')).opacity === '1');
  check(await dialogMenuLayer.locator('.app-menu__surface').evaluate(el => getComputedStyle(el).boxShadow === 'none'),
    'Dropdown surfaces have no shadow');
  await dialogMenuLayer.evaluate(element => {
    window.__outsideMenuFade = false;
    element.addEventListener('transitionrun', event => {
      if (event.target === element && event.propertyName === 'opacity') {
        window.__outsideMenuFade = element.hasAttribute('inert');
      }
    });
  });
  await page.mouse.click(8, 8);
  await dialogMenuLayer.waitFor({ state: 'detached' });
  check(await page.evaluate(() => window.__outsideMenuFade) && await page.getByRole('dialog').isVisible(),
    'Outside click fades the now-inert menu without dismissing the dialog behind it');
  await selectDropdown(page, 'demo-dialog', 'en');
  await page.keyboard.press('Tab');
  check(
    await page.getByRole('dialog').evaluate((el) => el.contains(document.activeElement)),
    'Tab escaped dialog',
  );
  await page.keyboard.press('Escape');
  await page.getByRole('dialog').waitFor({ state: 'hidden' });

  await page.locator('#demo-context').focus();
  await page.keyboard.press('Shift+F10');
  await activeMenu.locator('[data-menu-id="message"]').click();
  check(
    (await page.locator('#demo-context [role="status"]').innerText()) ===
      'Context action completed.',
    'Context action did not execute',
  );
  check(
    await page.locator('#demo-context').evaluate((el) => el === document.activeElement),
    'Context menu did not restore focus',
  );
  // Exercise bottom/right collision handling, then the site-wide context wrapper.
  await page.evaluate(() =>
    document
      .querySelector('#demo-context')
      .dispatchEvent(
        new MouseEvent('contextmenu', {
          clientX: innerWidth - 2,
          clientY: innerHeight - 2,
          bubbles: true,
          cancelable: true,
        }),
      ),
  );
  await activeMenu.locator('[data-menu-id="nested"]').hover();
  await page.locator('[data-menu-depth="1"]').waitFor();
  await bounds(page);
  await page.mouse.move(10, 10);
  await page.locator('[data-menu-depth="1"]').waitFor({ state: 'hidden' });
  check(await page.locator('[data-menu-depth="0"]').isVisible(), 'Leaving collapses branches but keeps the root menu open');
  await page.keyboard.press('Escape');
  await page.waitForFunction(() => document.querySelectorAll('.app-menu').length === 0);
  const brandLink = page.locator('.app-workspace-sidebar__brand');
  const pageActions = page.getByRole('menu', { name: 'Page actions', exact: true });
  await brandLink.click({ button: 'right' });
  await pageActions.waitFor();
  await page.keyboard.press('Escape');
  await page.waitForFunction(() => document.querySelectorAll('.app-menu').length === 0);
  const native = await brandLink.evaluate(
    (el) => !el.dispatchEvent(new MouseEvent('contextmenu', {
      bubbles: true, cancelable: true, shiftKey: true,
    })),
  );
  check(
    !native && (await page.locator('.app-menu').count()) === 0,
    'Shift+right click must leave the native link menu available',
  );
  await page.locator('.components-view .app-page-section__title').first().click({ button: 'right' });
  await pageActions.waitFor();
  const actionIcons = await pageActions
    .locator('use')
    .evaluateAll((uses) => uses.map((use) => use.getAttribute('href') ?? ''));
  for (const name of ['copy', 'scissors', 'paste', 'share', 'link']) {
    check(
      actionIcons.some((href) => href.endsWith(`#${name}`)),
      `Page actions is missing the Solar ${name} icon`,
    );
  }
  check(
    (await pageActions.locator('svg > :not(use)').count()) === 0,
    'Page actions still contains hand-drawn SVG artwork',
  );
  await page.evaluate(() => {
    Object.defineProperty(navigator, 'share', {
      configurable: true,
      value: async (data) => { window.__sharedPageUrl = data.url; },
    });
  });
  await pageActions.locator('[data-menu-id="share"]').click();
  const shareDialog = page.getByRole('dialog', { name: 'Share', exact: true });
  await shareDialog.waitFor();
  await page.setViewportSize({ width: 320, height: 852 });
  const shareActions = shareDialog.locator('.share-dialog__actions');
  check(await shareActions.getByRole('button').count() === 3, 'Clipboard, QR download and native share are available');
  check(await shareActions.getByRole('button').evaluateAll(buttons => {
    const top = buttons[0].getBoundingClientRect().top;
    return buttons.every(button => Math.abs(button.getBoundingClientRect().top - top) <= 1);
  }), 'Share actions fit on one line at 320px');
  await shareActions.getByRole('button', { name: 'Share', exact: true }).click();
  check(await page.evaluate(() => window.__sharedPageUrl === location.href), 'Native Share receives the current page URL');
  await page.keyboard.press('Escape');
  await shareDialog.waitFor({ state: 'hidden' });

  await page.locator('.components-view .app-page-section__title').first().click({ button: 'right' });
  const pageDialog = page.getByRole('dialog', { name: 'Page actions', exact: true });
  await pageDialog.waitFor();
  check(await page.locator('.app-dialog__preview').count() === 0, 'Page actions do not preview an arbitrary page element');
  check(await pageActions.locator('[data-menu-id="settings"], [data-menu-id="theme"], [data-menu-id="density"]').count() === 0,
    'Page actions omit the settings and appearance controls');
  const shareItem = pageActions.locator('[data-menu-id="share"]');
  await shareItem.click({ button: 'right' });
  await shareItem.dispatchEvent('contextmenu', { pointerType: 'touch', button: 2 });
  check(await page.getByRole('dialog').count() === 1 && await shareItem.isVisible(),
    'A second context gesture inside the mobile menu leaves the existing menu open');
  await page.keyboard.press('Escape');
  await pageDialog.waitFor({ state: 'detached' });

  for (const width of [320, 393, 768, 1024]) {
    console.log(`Verify menu hierarchy at ${width}px`);
    await page.setViewportSize({ width, height: 852 });
    const hierarchyTrigger = page.locator('#demo-hierarchy');
    await hierarchyTrigger.evaluate(async trigger => {
      // Wait for the packed grid to settle, then keep the trigger clear of the viewport edges.
      await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
      trigger.scrollIntoView({ block: 'center', behavior: 'instant' });
    });
    await hierarchyTrigger.click();
    await activeMenu.locator('[data-menu-id="tools"]').click();
    if (width === 1024) {
      // Resizing or painting an overlapping panel may retarget a stationary cursor.
      await activeMenu.locator('[data-menu-id="languages"]').dispatchEvent('pointerenter', { pointerType: 'mouse' });
      await activeMenu.locator('[data-menu-id="languages"]').dispatchEvent('pointermove', { pointerType: 'mouse' });
      check(await activeMenu.locator('[data-menu-id="design"]').isVisible(), 'A stationary pointer must not switch the open branch');
      // This centered field has room for the first cascade but not the third panel.
      // Hovering must leave the parent available for a click into the Back view.
      await activeMenu.locator('[data-menu-id="design"]').hover();
      check(await activeMenu.locator('[data-menu-id="design"]').isVisible(), 'A hover must not remove the parent row when the next panel cannot fit');
    }
    await activeMenu.locator('[data-menu-id="design"]').click();
    await bounds(page);
    if (width < 768) {
      check(
        (await page.locator('.app-menu:not([inert]) .app-menu__panel').count()) === 1,
        `${width}px hierarchy did not switch to Back navigation`,
      );
      check(await page.locator('.app-menu__header--nested').evaluate(header => {
        const rule = header.getBoundingClientRect();
        const back = header.querySelector('.app-menu__back').getBoundingClientRect();
        const list = header.nextElementSibling.getBoundingClientRect();
        return rule.bottom - back.bottom >= 4 && list.top - rule.bottom >= 4;
      }), 'Nested menu items and Back have space on both sides of the divider');
      await page.locator('.app-menu__back').click();
      await activeMenu.locator('[data-menu-id="development"]').waitFor();
    }
    await activeMenu.locator('[data-menu-id]').first().focus();
    // Close all levels explicitly, even after a responsive drill transition.
    for (let count = 0; count < 4 && (await page.locator('.app-menu').count()); count++)
      await page.keyboard.press('Escape');
  }
  await page.setViewportSize({ width: 393, height: 852 });
  await page.locator('#demo-hierarchy').click();
  await activeMenu.locator('[data-menu-id="tools"]').click();
  await page.screenshot({ path: `${artifacts}/menus-mobile-back.png`, animations: 'disabled' });
  await page.locator('.app-menu').getByRole('searchbox').pressSequentially('typography');
  check(
    (await page.locator('.app-menu').getByRole('searchbox').inputValue()) === 'typography',
    'Typing in a nested search lost focus',
  );
  await activeMenu.locator('[data-menu-id="typography"]').click();
  check(
    (await page.locator('#demo-hierarchy').innerText()) === 'Typography',
    'Nested search failed',
  );
  await page.keyboard.press('Escape');
  await page.keyboard.press('Escape');
  await page.goto(`${base}/settings/appearance`, { waitUntil: 'domcontentloaded' });
  const languageLabel = page.locator('label[for="appearance-language"]');
  await languageLabel.click();
  await page.locator('.app-menu:not([inert]) .app-menu__panel').waitFor();
  check(
    (await page.locator('.app-menu').getByRole('searchbox').count()) === 0,
    'Short language dropdown must not show search',
  );
  await languageLabel.click();
  await page.waitForTimeout(400);
  check(
    (await page.locator('.app-menu:not([inert]) .app-menu__panel').count()) === 0,
    'Label click must close an open dropdown without replaying its open animation',
  );
  await page.locator('#appearance-sizing-controls > button').click();
  await page.locator('#appearance-font-scale').focus();
  await page.keyboard.press('End');
  await page.locator('#appearance-advanced > button').click();
  await page.locator('#appearance-spacing-scale').waitFor({ state: 'visible' });
  await page.locator('#appearance-spacing-scale').focus();
  await page.keyboard.press('End');
  await page.getByRole('radio', { name: 'Spacious', exact: true }).check();
  await page.goto(`${base}/__dev/components`);
  await page.setViewportSize({ width: 320, height: 852 });
  await page.locator('#demo-hierarchy').click();
  await activeMenu.locator('[data-menu-id="tools"]').click();
  await bounds(page);
  await activeMenu.locator('[data-menu-id="design"]').click();
  await bounds(page);
  await activeMenu.locator('[data-menu-id="colors"]').click();
  check(
    (await page.locator('#demo-hierarchy').innerText()) === 'Colors',
    'Largest font/density broke nested selection',
  );
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.locator('#demo-hierarchy').click();
  const motion = await activeMenu.evaluate((el) => ({
    name: getComputedStyle(el).animationName,
    duration: getComputedStyle(el).transitionDuration,
  }));
  check(motion.name === 'none', `Reduced motion kept menu animation: ${motion.name}`);
  await page.keyboard.press('Escape');
  await page.waitForFunction(() => document.querySelectorAll('.app-menu').length === 0);
  await page.emulateMedia({ reducedMotion: 'no-preference' });

  await page.setViewportSize({ width: 393, height: 852 });
  await page.goto(`${base}/`, { waitUntil: 'networkidle' });
  const menuButton = page.getByRole('button', { name: 'Open menu' });
  await page.evaluate(() => {
    const panel = document.querySelector('.app-layout__mobile-menu');
    const header = document.querySelector('.app-header');
    const main = document.querySelector('[data-app-scroll]');
    const nav = document.querySelector('.app-bottom-nav');
    const trigger = header.querySelector('.app-layout__menu-button');
    const bars = [...trigger.querySelectorAll('.app-layout__burger-bar')];
    const sample = () => [panel, header, main, nav, trigger].map(element => element.getBoundingClientRect().top);
    const start = sample();
    window.mobileMenuReveal = { start, frames: [] };
    window.mobileMenuToggle = { trigger, bars };
    trigger.addEventListener('click', () => {
      const started = performance.now();
      const trace = () => {
        window.mobileMenuReveal.frames.push(sample());
        if (performance.now() - started < 600) requestAnimationFrame(trace);
      };
      requestAnimationFrame(trace);
    }, { once: true });
  });
  await menuButton.click();
  const mobileMenu = page.getByRole('dialog', { name: 'Menu' });
  await mobileMenu.waitFor();
  const panel = mobileMenu.locator('.app-layout__mobile-menu');
  await page.waitForFunction(() => document.querySelector('.app-header').getBoundingClientRect().bottom >= innerHeight - 1);
  const menuBox = await panel.boundingBox();
  const shellHeader = await page.locator('.app-header').boundingBox();
  check(
    menuBox && shellHeader && Math.abs(menuBox.y) < 1 && menuBox.width >= 392
      && menuBox.height > 700 && Math.abs(menuBox.y + menuBox.height - shellHeader.y) < 1,
    `Mobile menu should fill the space above the displaced header: ${JSON.stringify(menuBox)}`,
  );
  const { start: revealStart, frames } = await page.evaluate(() => window.mobileMenuReveal);
  check(
    revealStart[0] < -700 && frames.some(([top]) => top > revealStart[0] + 1 && top < -1),
    'The navigation panel should slide down from above the viewport',
  );
  check(
    frames.every(([top, header, main, nav]) => Math.abs((top - revealStart[0]) - (header - revealStart[1])) < 3
      && Math.abs((header - revealStart[1]) - (main - revealStart[2])) < 3
      && Math.abs((header - revealStart[1]) - (nav - revealStart[3])) < 3),
    'Header, page and bottom bar should move together',
  );
  check(frames.every((frame) => Math.abs(frame[4] - revealStart[4]) < 1),
    'Open/close control should stay in the original screen position throughout the reveal');
  const closeButton = mobileMenu.getByRole('button', { name: 'Close', exact: true });
  await page.waitForFunction(() => getComputedStyle(window.mobileMenuToggle.bars[1]).opacity === '0');
  check(await closeButton.evaluate((button) => {
    const { trigger, bars } = window.mobileMenuToggle;
    return button === trigger && bars.length === 3 && bars.every((bar, i) => bar === button.querySelectorAll('.app-layout__burger-bar')[i])
      && Math.abs(new DOMMatrixReadOnly(getComputedStyle(bars[0]).transform).b) > 0.5
      && Math.abs(new DOMMatrixReadOnly(getComputedStyle(bars[2]).transform).b) > 0.5;
  }), 'The same button and three bars should animate into a cross');
  check(await panel.evaluate((el) => {
    const links = [...el.querySelectorAll('.mobile-menu__content > nav:first-of-type .mobile-menu__link')];
    const current = links.find(link => link.getAttribute('aria-current') === 'page');
    const preferences = el.querySelector('.mobile-menu__preferences a[href="/settings/appearance"]');
    const rows = links.map(link => link.getBoundingClientRect());
    return getComputedStyle(el).backgroundImage === 'none' && el.querySelectorAll('nav a').length === 3
      && rows.length === 2
      && links[0].getAttribute('href') === '/' && links[1].getAttribute('href') === '/settings'
      && current === links[0] && getComputedStyle(current).backgroundColor !== getComputedStyle(links[1]).backgroundColor
      && preferences && Math.abs(preferences.getBoundingClientRect().width - rows[0].width) < 1
      && rows.every((row, i) => i === 0 || (row.top >= rows[i - 1].bottom && Math.abs(row.width - rows[0].width) < 1));
  }), 'The guest menu marks Plans as current and shows full-width Plans and Settings rows');
  check(
    await page.evaluate(() => getComputedStyle(document.body).overflow === 'hidden'),
    'Mobile menu did not lock body scroll',
  );
  await page.screenshot({ path: `${artifacts}/mobile-menu.png`, animations: 'disabled' });
  await page.keyboard.press('Escape');
  await page.waitForFunction(() => Math.abs(document.querySelector('.app-header').getBoundingClientRect().top) < 1);
  check((await mobileMenu.count()) === 0, 'Escape did not close the mobile menu');
  check(
    await menuButton.evaluate((el) => el === document.activeElement),
    'Mobile menu did not restore focus to its trigger',
  );
  await menuButton.click();
  const signIn = mobileMenu.getByRole('link', { name: 'Sign in', exact: true });
  check(await signIn.getAttribute('href') === '/login', 'Sign-in links directly to the login page');
  await signIn.click();
  await page.waitForURL('**/login');
  await mobileMenu.waitFor({ state: 'detached', timeout: 2_000 });
  check((await mobileMenu.count()) === 0, 'Mobile menu did not close after navigation');
  // Keep enough real scroll travel to move the font field behind the sticky header
  // even when the settings open with all sliders collapsed.
  const appearance = await browser.newPage({ viewport: { width: 1440, height: 740 }, reducedMotion: 'reduce' });
  await mockCommercialGuest(appearance.context());
  await appearance.addInitScript(() => localStorage.setItem('platform.locale', 'en'));
  await appearance.goto(base + '/settings/appearance');
  for (const id of ['appearance-language', 'appearance-font-family', 'appearance-shadows']) {
    const control = appearance.locator(`#${id}`);
    await control.scrollIntoViewIfNeeded();
    const geometry = await control.evaluate(el => {
      const row = el.closest('.app-settings-row');
      const label = row.querySelector('label');
      return {
        button: el.getBoundingClientRect().toJSON(),
        row: row.getBoundingClientRect().toJSON(),
        label: label.getBoundingClientRect().toJSON(),
      };
    });
    check(geometry.button.top > geometry.label.bottom, `${id}: label sits above the field`);
    check(Math.abs(geometry.button.width - geometry.row.width) < 1 && Math.abs(geometry.button.left - geometry.row.left) < 1, `${id}: field fills the settings row`);
    await appearance.mouse.click((geometry.label.right + geometry.row.right) / 2, (geometry.label.top + geometry.label.bottom) / 2);
    check((await control.getAttribute('aria-expanded')) === 'false', `${id}: empty space does not open the list`);
  }

  const font = appearance.locator('#appearance-font-family');
  const placeFont = (distance) => font.evaluate((el, delta) => {
    const header = document.querySelector('header[data-overlay-occluder]');
    const scrollport = el.closest('[data-app-scroll-panel], [data-app-scroll]');
    const visibleTop = Math.max(header.getBoundingClientRect().bottom, scrollport.getBoundingClientRect().top);
    scrollport.scrollBy({ top: el.getBoundingClientRect().bottom - visibleTop - delta, behavior: 'instant' });
  }, distance);
  await placeFont(350);
  await font.click();
  const fontPanel = appearance.locator('.app-menu__panel');
  await fontPanel.waitFor();
  const originalTop = (await fontPanel.boundingBox()).y;
  await placeFont(230);
  await appearance.waitForFunction(previous => {
    const panel = document.querySelector('.app-menu__panel');
    return panel && Math.abs(panel.getBoundingClientRect().top - previous) > 40;
  }, originalTop);
  await bounds(appearance);
  check((await font.getAttribute('aria-expanded')) === 'true', 'Scrolling keeps the menu anchored while its field is visible');

  await placeFont(12);
  await appearance.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  check((await font.getAttribute('aria-expanded')) === 'true', 'A partly visible field does not dismiss its menu');
  await bounds(appearance);

  await placeFont(-4);
  await fontPanel.waitFor({ state: 'hidden' });
  const hiddenAtTop = await font.evaluate(el => {
    const edge = el.getBoundingClientRect().bottom;
    const header = document.querySelector('header[data-overlay-occluder]').getBoundingClientRect();
    const scrollport = el.closest('[data-app-scroll-panel], [data-app-scroll]').getBoundingClientRect();
    return edge > 0 && edge <= Math.max(header.bottom, scrollport.top);
  });
  check(hiddenAtTop && (await font.getAttribute('aria-expanded')) === 'false', 'A field clipped at the top dismisses its menu without scrolling back');

  // Shrink the section into its own scrollport. A field outside that scrollport is
  // invisible even while the surrounding page and the section remain on screen.
  await font.evaluate(el => {
    const scrollport = el.closest('.app-settings-section__body');
    scrollport.style.maxHeight = '165px';
    scrollport.style.overflowY = 'auto';
    scrollport.scrollTop = scrollport.scrollHeight;
    scrollport.scrollIntoView({ block: 'center', behavior: 'instant' });
  });
  await font.click();
  await fontPanel.waitFor();
  await font.evaluate(el => { el.closest('.app-settings-section__body').scrollTop = 0; });
  await fontPanel.waitFor({ state: 'hidden' });
  check((await font.getAttribute('aria-expanded')) === 'false', 'A field scrolled out of its own block also dismisses the menu');
  await appearance.close();

  for (const theme of ['light', 'dark']) {
    const neutral = await browser.newPage({ viewport: { width: 1440, height: 900 }, reducedMotion: 'reduce' });
    await mockCommercialGuest(neutral.context());
    await neutral.addInitScript((theme) => {
      localStorage.setItem('platform.locale', 'en');
      localStorage.setItem('platform.theme', theme);
      localStorage.setItem('platform.appearance.v1', JSON.stringify({
        colorMode: 'monochrome', accentColor: '#475569', surfaceContrast: 0,
      }));
    }, theme);
    await neutral.goto(base + '/settings/appearance');
    await neutral.locator('#appearance-language').click();
    const language = neutral.getByRole('menu', { name: 'Language' });
    await language.getByRole('menuitemradio', { name: 'English' }).waitFor();
    const marker = language.locator('.app-nav-rail__marker');
    check(await marker.count() === 1, 'Choices must share one moving marker');
    const expectMarkerAt = async id => neutral.waitForFunction(target => {
      const list = document.querySelector('[role="menu"]');
      const row = list?.querySelector(`[data-menu-id="${target}"]`)?.getBoundingClientRect();
      const stripe = list?.querySelector('.app-nav-rail__marker')?.getBoundingClientRect();
      return stripe?.height > 0 && row && Math.abs(stripe.y + stripe.height / 2 - (row.y + row.height / 2)) < 1;
    }, id);
    await expectMarkerAt('en');
    await language.locator('[data-menu-id="ru"]').hover();
    await expectMarkerAt('ru');
    await neutral.mouse.move(0, 0);
    await expectMarkerAt('en');
    await neutral.keyboard.press('ArrowDown');
    await expectMarkerAt('ru');
    const contrast = await language.evaluate(menu => {
      const selected = menu.querySelector('[aria-checked="true"]');
      const focused = menu.querySelector(':focus');
      const luminance = color => color.match(/[\d.]+/g).slice(0, 3).map(Number)
        .reduce((sum, channel, i) => {
          const x = channel / 255;
          return sum + [0.2126, 0.7152, 0.0722][i] * (x <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4);
        }, 0);
      const ratio = (a, b) => {
        const x = luminance(a), y = luminance(b);
        return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
      };
      const style = getComputedStyle(selected);
      const stripe = getComputedStyle(menu.querySelector('.app-nav-rail__marker'));
      const check = getComputedStyle(selected.querySelector('.app-menu__check'));
      return {
        text: ratio(style.color, style.backgroundColor),
        stripe: Math.min(ratio(stripe.backgroundColor, style.backgroundColor),
          ratio(stripe.backgroundColor, getComputedStyle(focused).backgroundColor)),
        duplicateStripe: getComputedStyle(selected, '::before').content !== 'none',
        check: ratio(check.color, style.backgroundColor),
        focusedUnselected: focused !== selected,
        stripeWidth: parseFloat(stripe.width),
      };
    });
    check(!contrast.duplicateStripe && contrast.focusedUnselected && contrast.stripeWidth >= 3, `${theme}: selection must stay marked independently of keyboard focus`);
    check(contrast.text >= 4.5 && contrast.stripe >= 3 && contrast.check >= 3, `${theme}: selected row contrast ${JSON.stringify(contrast)}`);
    await neutral.close();
  }
  check(errors.length === 0, errors.join('\n'));
  console.log(
    'MENU CHECKS PASSED: search/empty/clear, single/multiple/disabled, keyboard/focus, three-level cascade, mobile Back, viewport edges, dialog, native and custom context menus.',
  );
  await context.close();
} catch (error) {
  if (activePage && !activePage.isClosed()) {
    await activePage.screenshot({ path: `${artifacts}/menus-failure.png`, fullPage: true });
    console.error(
      await activePage
        .locator('.app-menu__panel')
        .evaluateAll((panels) =>
          panels.map((panel) => ({
            depth: panel.dataset.menuDepth,
            rect: panel.getBoundingClientRect().toJSON(),
            text: panel.textContent,
          })),
        ),
    );
  }
  console.error(errors.join('\n'));
  throw error;
} finally {
  await browser.close();
}
