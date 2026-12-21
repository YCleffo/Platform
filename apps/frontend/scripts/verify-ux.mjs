import { mkdirSync, writeFileSync } from 'node:fs';
import { launchBrowser, mockSignedInCommercialUi, selectDropdown } from './e2e-support.mjs';

const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
const artifacts = process.env.PLATFORM_VERIFY_OUTPUT ?? 'screenshots';
const browser = await launchBrowser();
const errors = [];
const check = (value, message) => {
  if (!value) throw new Error(message);
};
const shots = [];
const observedExternalOrigins = new Set();
mkdirSync(artifacts, { recursive: true });
let activePage;
async function shot(page, name, fullPage = false) {
  await page.screenshot({ path: `${artifacts}/${name}.png`, animations: 'disabled', fullPage });
  shots.push(name);
}
async function overflow(page) {
  check(
    await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1),
    `${page.viewportSize().width}px horizontal overflow`,
  );
}
try {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await mockSignedInCommercialUi(context);
  await context.addInitScript(() => {
    localStorage.setItem('platform.locale', 'en');
    localStorage.setItem('platform.theme', 'light');
    // Count only window/document registrations owned by overlays, not element handlers.
    const targets = new Map();
    const add = EventTarget.prototype.addEventListener;
    const remove = EventTarget.prototype.removeEventListener;
    function records(target, type, options) {
      if (
        ![window, document].includes(target) ||
        !['keydown', 'pointerdown', 'pointermove', 'resize', 'scroll'].includes(type)
      )
        return null;
      const key = `${type}:${typeof options === 'boolean' ? options : !!options?.capture}`;
      if (!targets.has(target)) targets.set(target, new Map());
      const types = targets.get(target);
      if (!types.has(key)) types.set(key, new Set());
      return types.get(key);
    }
    EventTarget.prototype.addEventListener = function (type, listener, options) {
      // Browser automation lazily installs its own global hit-test listener.
      // Measure application listeners, not the Playwright injected script.
      if (this === window && type === 'pointerdown' && options?.capture && options?.passive === false &&
          new Error().stack?.includes('at InjectedScript._setupHitTargetInterceptors')) {
        return add.call(this, type, listener, options);
      }
      const listeners = records(this, type, options);
      const signal = options?.signal;
      if (listeners && !signal?.aborted) {
        listeners.add(listener);
        if (signal) add.call(signal, 'abort', () => listeners.delete(listener), { once: true });
      }
      return add.call(this, type, listener, options);
    };
    EventTarget.prototype.removeEventListener = function (type, listener, options) {
      records(this, type, options)?.delete(listener);
      return remove.call(this, type, listener, options);
    };
    window.__overlayListenerCount = () =>
      [...targets.values()].reduce(
        (sum, types) =>
          sum + [...types.values()].reduce((sum, listeners) => sum + listeners.size, 0),
        0,
      );
  });
  const page = await context.newPage();
  activePage = page;
  page.on('request', (request) => {
    const url = new URL(request.url());
    if (['http:', 'https:'].includes(url.protocol) && url.origin !== new URL(base).origin) {
      observedExternalOrigins.add(url.origin);
      if (['font', 'image', 'stylesheet'].includes(request.resourceType()))
        errors.push(`External visual asset: ${url.origin}`);
    }
  });
  page.on('pageerror', (error) => errors.push(error.stack || String(error)));
  page.on('console', (message) => {
    if (message.type() === 'error') errors.push(message.text());
  });
  await page.goto(`${base}/settings/appearance`, { waitUntil: 'networkidle' });
  check(
    await page.locator('#appearance-preset-default input[type=radio]').isChecked(),
    'Default preset should be selected initially',
  );
  await page.locator('#appearance-preset-reading').click();
  check(
    (await page.locator('#appearance-font-scale').inputValue()) === '1.2',
    'Reading preset did not increase text',
  );
  await page.locator('#appearance-preset-default').click();
  check(
    (await page.locator('#appearance-font-scale').inputValue()) === '1',
    'Default preset failed',
  );
  await page.locator('#appearance-sizing-controls > button').click();
  await page.getByRole('button', { name: 'Increase Font size', exact: true }).click();
  check(
    (await page.locator('#appearance-font-scale').inputValue()) === '1.05',
    'Precise range step failed',
  );
  await page.getByRole('button', { name: 'Reset to default: Font size', exact: true }).click();
  check(
    (await page.locator('#appearance-font-scale').inputValue()) === '1',
    'Per-control reset failed',
  );
  await page.locator('#appearance-font-scale').focus();
  await page.keyboard.press('End');
  check(
    (await page.locator('#appearance-font-scale').inputValue()) === '1.4',
    'Keyboard range edit failed',
  );
  await page.locator('#appearance-preset-default').click();
  check(
    (await page.locator('#appearance-font-scale').inputValue()) === '1',
    'Default preset did not restore keyboard edits',
  );
  const advancedTrigger = page.locator('#appearance-advanced .app-disclosure__trigger');
  check(
    (await advancedTrigger.getAttribute('aria-expanded')) === 'false',
    'Advanced appearance should be collapsed initially',
  );
  await advancedTrigger.click();
  await page
    .getByRole('button', { name: 'Increase Button horizontal padding', exact: true })
    .click();
  check(
    (await page.locator('#appearance-button-x').inputValue()) === '17',
    'Advanced controls are inaccessible',
  );
  await page.locator('#appearance-preset-default').click();
  check(
    (await page.locator('#appearance-button-x').inputValue()) === '16',
    'Default preset did not restore advanced controls',
  );
  await advancedTrigger.click();
  await page.locator('#appearance-button-x').waitFor({ state: 'hidden' });
  await page.evaluate(() => scrollTo(0, 0));
  await shot(page, 'ux-settings-desktop-light', true);
  await page.getByRole('radio', { name: 'Dark', exact: true }).check();
  await page.waitForFunction(() => !document.documentElement.hasAttribute('data-theme-changing'));
  await shot(page, 'ux-settings-desktop-dark', true);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.waitForFunction(() => document.documentElement.dataset.motion === 'reduced');
  await page.locator('#appearance-motion-controls > button').click();
  check(
    await page.locator('#appearance-speed').isDisabled(),
    'Live system motion preference was ignored',
  );
  check(
    await page.getByRole('button', { name: 'Increase Animation speed', exact: true }).isDisabled(),
    'Disabled motion can be bypassed with a stepper',
  );
  await page.emulateMedia({ reducedMotion: 'no-preference' });

  await page.goto(`${base}/__dev/components`, { waitUntil: 'networkidle' });
  // Keep the same action when other header controls appear after session restoration.
  const iconButton = page.locator('.app-header').getByTestId('operations-drawer-trigger');
  const tooltip = page.locator('[role="tooltip"]');
  await iconButton.waitFor();
  const baseline = await page.evaluate(() => window.__overlayListenerCount());
  const iconLabel = await iconButton.getAttribute('aria-label');
  const originalStyle = await iconButton.getAttribute('style');
  for (const edge of ['top', 'bottom']) {
    await iconButton.evaluate((button, edge) => {
      button.style.cssText = `position: fixed; right: 0; ${edge}: 0; z-index: 100;`;
    }, edge);
    await iconButton.hover();
    await tooltip.waitFor();
    check(
      (await tooltip.textContent()) === iconLabel,
      'Icon tooltip should display the accessible name',
    );
    const buttonBox = await iconButton.boundingBox();
    const tooltipBox = await tooltip.boundingBox();
    const { width, height } = page.viewportSize();
    check(
      tooltipBox.x >= 8 &&
        tooltipBox.x + tooltipBox.width <= width - 7 &&
        tooltipBox.y >= 8 &&
        tooltipBox.y + tooltipBox.height <= height - 7,
      'Tooltip exceeds the visible area',
    );
    check(
      edge === 'top'
        ? tooltipBox.y >= buttonBox.y + buttonBox.height
        : tooltipBox.y + tooltipBox.height <= buttonBox.y,
      'Tooltip did not flip away from the edge',
    );
    check(
      await tooltip.evaluate((element) => {
        const box = element.getBoundingClientRect();
        const hit = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);
        return getComputedStyle(element).pointerEvents === 'none' && !!hit && !element.contains(hit);
      }),
      'The tooltip allows pointer events underneath',
    );
    // Cross the bubble vertically so the pointer does not land on the adjacent avatar.
    await page.mouse.move(
      Math.min(buttonBox.x + buttonBox.width / 2, tooltipBox.x + tooltipBox.width - 4),
      tooltipBox.y + tooltipBox.height / 2,
      { steps: 8 },
    );
    await tooltip.waitFor({ state: 'detached' });
  }
  await iconButton.evaluate((button, style) => {
    if (style === null) button.removeAttribute('style');
    else button.setAttribute('style', style);
  }, originalStyle);
  await page.keyboard.press('Tab');
  await iconButton.focus();
  await tooltip.waitFor();
  await page.keyboard.press('Escape');
  await tooltip.waitFor({ state: 'detached' });
  check(
    (await page.evaluate(() => window.__overlayListenerCount())) === baseline,
    'Tooltip listeners leaked',
  );

  const timings = [];
  for (let index = 0; index < 30; index++) {
    const start = performance.now();
    await page.locator('#demo-search').click();
    await page.locator('.app-menu').getByRole('searchbox').fill(`test-${index}`);
    await page.getByRole('button', { name: 'Clear search', exact: true }).click();
    check(
      await page.locator('.app-menu').getByRole('searchbox').evaluate((el) => el === document.activeElement),
      'Clear search lost keyboard focus',
    );
    await page.keyboard.press('Escape');
    if (index % 3 === 0) {
      await page.locator('#demo-dialog-open').click();
      await page.locator('#demo-dialog').click();
      await page.keyboard.press('Escape');
      await page.keyboard.press('Escape');
      await page.getByRole('dialog').waitFor({ state: 'hidden' });
    }
    timings.push(performance.now() - start);
  }
  await page.waitForFunction(() => document.querySelectorAll('.app-menu').length === 0);
  check((await page.locator('.app-menu').count()) === 0, 'Orphan popup after interaction stress');
  check(
    (await page.evaluate(() => window.__overlayListenerCount())) === baseline,
    'Overlay listeners leaked after repeated interactions',
  );
  await page.locator('#demo-hierarchy').click();
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowRight');
  await page.keyboard.press('ArrowRight');
  await shot(page, 'ux-cascade-desktop');
  await page.keyboard.press('Escape');
  await page.keyboard.press('Escape');
  await page.keyboard.press('Escape');
  await page.goto(`${base}/settings/appearance`, { waitUntil: 'networkidle' });
  await selectDropdown(page, 'appearance-language', 'ru');
  await page.setViewportSize({ width: 393, height: 852 });
  await page.evaluate(() => scrollTo(0, 0));
  await overflow(page);
  await shot(page, 'ux-settings-mobile-ru');
  await page.locator('input[name="appearance-theme"][value="dark"]').check();
  await page.waitForFunction(() => !document.documentElement.hasAttribute('data-theme-changing'));
  await page.evaluate(() => scrollTo(0, 0));
  await shot(page, 'ux-settings-mobile-ru-dark');
  await page.locator('#appearance-sizing-controls > button').click();
  await page.locator('#appearance-font-scale').scrollIntoViewIfNeeded();
  await shot(page, 'ux-settings-mobile-ranges');
  await advancedTrigger.click();
  await page.locator('#appearance-button-x').scrollIntoViewIfNeeded();
  await overflow(page);
  await shot(page, 'ux-settings-mobile-advanced');
  await page.locator('#appearance-animations').scrollIntoViewIfNeeded();
  await shot(page, 'ux-settings-mobile-motion');
  await page.locator('#appearance-preset-reading').click();
  await page.locator('#appearance-font-scale').focus();
  await page.keyboard.press('End');
  await page.setViewportSize({ width: 320, height: 740 });
  await page.evaluate(() => scrollTo(0, 0));
  await overflow(page);
  await shot(page, 'ux-settings-320-large-font');
  await page.goto(`${base}/__dev/components`);
  await page.locator('#demo-hierarchy').click();
  await page.locator('[data-menu-id="tools"]').click();
  await overflow(page);
  await shot(page, 'ux-cascade-mobile-back');
  await page.keyboard.press('Escape');
  await page.keyboard.press('Escape');
  await page.setViewportSize({ width: 844, height: 390 });
  await page.locator('#demo-hierarchy').click();
  await page.locator('[data-menu-id="tools"]').click();
  for (const panel of await page.locator('.app-menu__panel').all()) {
    const box = await panel.boundingBox();
    check(box.y >= 0 && box.y + box.height <= 391, 'Landscape menu exceeds visible height');
  }
  await shot(page, 'ux-cascade-landscape');
  check(errors.length === 0, errors.join('\n'));
  timings.sort((a, b) => a - b);
  const result = {
    passed: true,
    cycles: 30,
    dialogCycles: 10,
    listenerBaseline: baseline,
    listenerFinal: baseline,
    interactionCycleP95Ms: timings[Math.ceil(timings.length * 0.95) - 1],
    externalOriginsOutsideVisualAssets: [...observedExternalOrigins],
    screenshots: shots,
  };
  writeFileSync(`${artifacts}/ux-results.json`, JSON.stringify(result, null, 2));
  console.log('UX CHECKS PASSED:', JSON.stringify(result));
  await context.close();
} catch (error) {
  if (activePage && !activePage.isClosed())
    await activePage.screenshot({ path: `${artifacts}/ux-failure.png`, fullPage: true });
  throw error;
} finally {
  await browser.close();
}
