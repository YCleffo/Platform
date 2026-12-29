import assert from 'node:assert/strict';
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync, writeFileSync } from 'node:fs';
import { launchBrowser } from './e2e-support.mjs';
import { chromium, firefox, webkit } from 'playwright';

const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
const requestedEngine = process.env.PLAYWRIGHT_BROWSER;
const engines = { chromium, firefox, webkit };
if (requestedEngine && !Object.hasOwn(engines, requestedEngine)) {
  throw new Error(`Unsupported Playwright browser: ${requestedEngine}`);
}
const browser = requestedEngine ? await engines[requestedEngine].launch() : await launchBrowser();
const results = [];
const settingsRangeChecks = [];
const settingsVariants = [
  { width: 320, height: 740, locale: 'ru', theme: 'light' },
  { width: 393, height: 852, locale: 'en', theme: 'dark' },
  { width: 844, height: 390, locale: 'ru', theme: 'dark' },
  { width: 1440, height: 900, locale: 'en', theme: 'light' },
];
const rangeNames = {
  en: [
    ['Font size', 'Decrease Font size', 'Increase Font size'],
    ['Animation speed', 'Decrease Animation speed', 'Increase Animation speed'],
    ['Theme transition', 'Decrease Theme transition', 'Increase Theme transition'],
  ],
  ru: [
    ['Размер шрифта', 'Уменьшить: Размер шрифта', 'Увеличить: Размер шрифта'],
    ['Скорость анимаций', 'Уменьшить: Скорость анимаций', 'Увеличить: Скорость анимаций'],
    ['Смена темы', 'Уменьшить: Смена темы', 'Увеличить: Смена темы'],
  ],
};
mkdirSync('screenshots', { recursive: true });

async function verifySettingsRanges() {
  for (const variant of settingsVariants) {
    const { width, height, locale, theme } = variant;
    const context = await browser.newContext({ viewport: { width, height }, reducedMotion: 'reduce' });
    try {
      await context.addInitScript(({ locale, theme }) => {
        localStorage.setItem('platform.locale', locale);
        localStorage.setItem('platform.theme', theme);
      }, variant);
      const page = await context.newPage();
      await page.goto(base + '/settings/appearance');
      for (const id of ['appearance-sizing-controls', 'appearance-advanced', 'appearance-motion-controls']) {
        const disclosure = page.locator(`#${id} > button[aria-expanded]`);
        assert.equal(await disclosure.getAttribute('aria-expanded'), 'false');
        await disclosure.click();
      }
      const [fontSize] = rangeNames[locale];
      const fontRange = page.getByRole('group', { name: fontSize[0], exact: true });
      await fontRange.waitFor();
      for (const [rangeName, decrease, increase] of rangeNames[locale]) {
        const range = page.getByRole('group', { name: rangeName, exact: true });
        assert.equal(await range.getByRole('slider', { name: rangeName, exact: true }).count(), 1);
        const decrement = range.getByRole('button', { name: decrease, exact: true });
        const increment = range.getByRole('button', { name: increase, exact: true });
        assert.match(await decrement.locator('svg[aria-hidden="true"] use').getAttribute('href') ?? '', /#minus$/);
        assert.match(await increment.locator('svg[aria-hidden="true"] use').getAttribute('href') ?? '', /#plus$/);
      }
      const contrast = await fontRange.evaluate((range) => {
        function luminance(color) {
          const rgb = color.match(/[\d.]+/g).map((value) => Number(value) / 255);
          const weights = [0.2126, 0.7152, 0.0722];
          return weights.reduce((sum, weight, index) => {
            const channel = rgb[index];
            const linear = channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
            return sum + weight * linear;
          }, 0);
        }
        function ratio(color, background) {
          const first = luminance(color);
          const second = luminance(background);
          return (Math.max(first, second) + 0.05) / (Math.min(first, second) + 0.05);
        }
        const button = getComputedStyle(range.querySelector('.app-range__step'));
        const rail = getComputedStyle(range.querySelector('.app-range__rail'));
        const card = getComputedStyle(range.closest('.app-card'));
        return {
          stepSymbol: ratio(button.color, button.backgroundColor),
          rail: ratio(rail.backgroundColor, card.backgroundColor),
        };
      });
      assert.ok(contrast.stepSymbol >= 4.5, `${theme} ${width}px step symbol contrast ${contrast.stepSymbol}`);
      assert.ok(contrast.rail >= 3, `${theme} ${width}px range rail contrast ${contrast.rail}`);
      settingsRangeChecks.push({ ...variant, names: rangeNames[locale], contrast });
    } finally {
      await context.close();
    }
  }
}

async function verifySettingsNavigation() {
  const context = await browser.newContext({
    viewport: { width: 390, height: 844 },
    reducedMotion: 'reduce',
  });
  try {
    await context.addInitScript(() => localStorage.setItem('platform.locale', 'en'));
    const page = await context.newPage();
    await page.goto(base + '/settings');
    const navigation = page.getByRole('main').getByRole('navigation', { name: 'Interface settings', exact: true });
    const heading = page.getByRole('main').getByRole('heading', { level: 1 });
    const link = (path) => navigation.getByRole('link').and(page.locator(`a[href="${path}"]`));
    await navigation.waitFor();
    const sections = ['/settings/appearance', '/settings/shortcuts', '/settings/navigation', '/settings/bottom-nav'];
    assert.deepEqual(await navigation.getByRole('link').evaluateAll(links =>
      links.map(link => new URL(link.href).pathname)), sections, 'guests only see public settings');
    assert.equal(await page.locator('a[href="/__dev/components"]').count(), 0);
    assert.equal(await page.getByRole('tablist', { name: 'Interface settings', exact: true }).count(), 0);
    assert.equal(await heading.count(), 1);
    await link('/settings/shortcuts').click();
    await page.getByRole('banner').locator('a[data-page-back][href="/settings"]').click();
    await link('/settings/shortcuts').waitFor();
    await page.goto(base + '/__dev/components');
    await page.locator('.components-view').waitFor();
    assert.equal(await navigation.count(), 0, 'component examples are not a Settings tab');
    await page.goBack();
    await link('/settings/appearance').waitFor();
    assert.equal(await heading.count(), 1);
  } finally {
    await context.close();
  }
}

async function verifySettingsAtLargeText() {
  for (const [index, width] of [320, 390, 768, 1024, 1440, 1920].entries()) {
    const context = await browser.newContext({ viewport: { width, height: 850 }, reducedMotion: 'reduce' });
    try {
      await context.addInitScript(({ locale, theme, colorMode }) => {
        localStorage.setItem('platform.locale', locale);
        localStorage.setItem('platform.theme', theme);
        localStorage.setItem('platform.appearance.v1', JSON.stringify({
          fontScale: 1.4, animations: false, colorMode, accentColor: '#366051', backgroundColor: '#E7E1D1',
        }));
      }, {
        locale: index % 2 === 0 ? 'ru' : 'en',
        theme: index % 2 === 0 ? 'light' : 'dark',
        colorMode: index % 3 === 0 ? 'custom' : 'default',
      });
      const page = await context.newPage();
      await page.goto(base + '/settings/appearance');
      await page.getByRole('main').getByRole('heading', { level: 1 }).waitFor();
      assert.deepEqual(await page.evaluate(() => {
        const root = document.documentElement;
        return {
          fontScale: getComputedStyle(root).getPropertyValue('--ui-font-scale').trim(),
          overflow: root.scrollWidth > root.clientWidth + 1,
        };
      }), { fontScale: '1.4', overflow: false }, `Settings at ${width}px and 140% text`);
    } finally {
      await context.close();
    }
  }
}

async function verifyFormControls() {
  const cases = [
    { width: 320, height: 740, theme: 'dark', fontScale: 1.4, colorMode: 'custom', animations: false, reducedMotion: 'no-preference' },
    { width: 393, height: 852, theme: 'light', fontScale: 1.4, colorMode: 'default', animations: true, reducedMotion: 'reduce' },
    { width: 1440, height: 900, theme: 'light', fontScale: 1, colorMode: 'default', animations: true, reducedMotion: 'no-preference' },
  ];
  for (const { width, height, reducedMotion, ...appearance } of cases) {
    const context = await browser.newContext({ viewport: { width, height }, hasTouch: width < 768, reducedMotion });
    try {
      await context.addInitScript(({ theme, ...options }) => {
        localStorage.setItem('platform.locale', 'en');
        localStorage.setItem('platform.theme', theme);
        localStorage.setItem('platform.appearance.v1', JSON.stringify({ ...options, accentColor: '#366051', backgroundColor: '#E7E1D1' }));
      }, appearance);
      const page = await context.newPage();
      const overflow = () => page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
      const visibleRing = (control) => control.evaluate((element) => {
        const { outlineWidth, outlineStyle, outlineOffset } = getComputedStyle(element);
        return outlineStyle === 'solid' && parseFloat(outlineWidth) >= 2 && parseFloat(outlineOffset) < 0;
      });
      await page.goto(base + '/login');
      const email = page.locator('#login-email');
      const password = page.locator('#login-password');
      await email.focus();
      await page.keyboard.press('Tab');
      assert.ok(await password.evaluate((input) => input === document.activeElement), 'Tab reaches password');
      const passwordBox = password.locator('..');
      assert.ok(await visibleRing(passwordBox), 'Password focus is drawn inside the field');
      await page.keyboard.press('Tab');
      const toggle = passwordBox.getByRole('button', { name: 'Show password' });
      assert.ok(await toggle.evaluate((button) => button === document.activeElement), 'Tab reaches password visibility independently');
      assert.ok(await visibleRing(toggle), 'Password toggle has a separate inner focus indicator');
      assert.equal(await visibleRing(passwordBox), false, 'Toggle focus does not also outline the surrounding field');
      await page.keyboard.press('Enter');
      assert.equal(await password.getAttribute('type'), 'text');
      assert.equal(await passwordBox.getByRole('button', { name: 'Hide password' }).evaluate((button) => button === document.activeElement), true, 'Enter does not move focus back into the password');
      const submit = page.locator('form button[type="submit"]');
      assert.equal(await submit.locator('svg use[href$="#login"]').count(), 1, 'Login button has a Solar icon and keeps its text');
      assert.match((await submit.innerText()).trim(), /sign in/i);
      assert.ok((await submit.boundingBox()).height >= 44, 'Primary action fits a touch target');
      assert.equal(await overflow(), false, `No horizontal overflow on /login at ${width}px`);
      const hasTransition = (control) => control.evaluate((el) =>
        getComputedStyle(el).transitionDuration.split(',').some((part) => parseFloat(part) > 0));
      assert.equal(await hasTransition(submit), false, 'Button feedback is immediate');
      assert.equal(await hasTransition(passwordBox), appearance.animations && reducedMotion !== 'reduce',
        'Both sources of reduced motion are honored by the field');
      await page.keyboard.press('Tab');
      assert.ok(await submit.evaluate((element) => element === document.activeElement), 'Tab reaches the submit button');
      await page.keyboard.press('Enter');
      await page.locator('#login-email[aria-invalid="true"]').waitFor();
      assert.ok(await email.evaluate((input) => input === document.activeElement), 'Invalid submission focuses the first error');
      assert.ok(await visibleRing(email.locator('..')), 'The focus ring remains visible on an invalid field');
      assert.ok(await email.evaluate((input) => {
        const { borderTopColor, outlineColor } = getComputedStyle(input.parentElement);
        return borderTopColor !== outlineColor && Boolean(document.getElementById(input.getAttribute('aria-describedby')));
      }), 'The error border and focus ring stay distinct, and the field references its error text');

      await page.goto(base + '/__dev/components');
      await page.locator('#demo-dialog-open').click();
      const dialog = page.getByRole('dialog');
      const dropdown = dialog.locator('#demo-dialog');
      const fieldHeights = await dialog.evaluate(el => [
        el.querySelector('#demo-dialog').getBoundingClientRect().height,
        el.querySelector('#demo-dialog-date').parentElement.getBoundingClientRect().height,
      ]);
      assert.ok(Math.abs(fieldHeights[0] - fieldHeights[1]) <= 1, `Matching field sizing at ${width}px and font scale ${appearance.fontScale}: ${fieldHeights}`);
      await dropdown.focus();
      await page.keyboard.press('Enter');
      await page.getByRole('menu').waitFor();
      await page.keyboard.press('Escape');
      assert.ok(await dropdown.evaluate((element) => element === document.activeElement), 'Escape returns focus to the dropdown');
      assert.ok(await visibleRing(dropdown), 'Dropdown ring is visible inside the dialog scroll container');
      assert.equal(await overflow(), false, `No document overflow in the dialog at ${width}px`);
      await page.keyboard.press('Escape');
      await dialog.waitFor({ state: 'hidden' });
      assert.ok(await page.locator('#demo-dialog-open').evaluate((element) => element === document.activeElement), 'Dialog restores focus to its opener');
    } finally {
      await context.close();
    }
  }
}

async function scan(page, label) {
  const invalidReferences = await page.locator('[aria-controls], [aria-labelledby], [aria-describedby], [aria-owns]').evaluateAll(elements => elements.flatMap(element =>
    ['aria-controls', 'aria-labelledby', 'aria-describedby', 'aria-owns'].flatMap(attribute => (element.getAttribute(attribute)?.split(/\s+/) ?? []).filter(id => id && !document.getElementById(id)).map(id => `${attribute}: ${id}`))));
  if (invalidReferences.length) throw new Error(`${label}: dangling ARIA references: ${invalidReferences.join(', ')}`);
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
  results.push({ label, violations: result.violations.map(item => ({ id: item.id, impact: item.impact, description: item.description,
    nodes: item.nodes.map(node => ({ target: node.target, summary: node.failureSummary })) })), incomplete: result.incomplete.map(item => ({ id: item.id, count: item.nodes.length })) });
}
try {
  await verifySettingsNavigation();
  await verifySettingsAtLargeText();
  await verifySettingsRanges();
  await verifyFormControls();
  for (const theme of ['light', 'dark']) {
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
    await context.addInitScript(theme => { localStorage.setItem('platform.locale', 'en'); localStorage.setItem('platform.theme', theme); }, theme);
    const page = await context.newPage();
    for (const path of ['/login', '/admin/login', '/register', '/verify-email', '/verify-email?token=synthetic', '/resend-verification', '/forgot-password', '/reset-password', '/reset-password?token=synthetic', '/invitation', '/does-not-exist', '/settings', '/settings/appearance', '/settings/shortcuts', '/settings/bottom-nav', '/__dev/components']) {
      await page.goto(base + path, { waitUntil: 'networkidle' });
      await scan(page, `${theme} ${path}`);
    }
    await page.locator('#demo-hierarchy').click();
    await page.keyboard.press('ArrowDown'); await page.keyboard.press('ArrowRight'); await page.keyboard.press('ArrowRight');
    await scan(page, `${theme} cascade`);
    for (let n = 0; n < 3; n++) await page.keyboard.press('Escape');
    await page.locator('#demo-dialog-open').click(); await page.locator('#demo-dialog').click();
    await scan(page, `${theme} modal dropdown`);
    await page.keyboard.press('Escape'); await page.keyboard.press('Escape');
    await page.setViewportSize({ width: 393, height: 852 });
    await page.goto(base + '/settings', { waitUntil: 'networkidle' }); await scan(page, `${theme} mobile settings`);

    const plansPage = await context.newPage();
    await plansPage.route('**/api/control/catalog/plans', (route) => route.fulfill({
      json: {
        plans: [
          { id: '018f0000-0000-7000-8000-000000000021', code: 'starter', version: 1, name: 'Starter',
            prices: [{ id: '018f0000-0000-7000-8000-000000000022', currency: 'RUB', amount_minor: 99000, billing_period: 'month' }],
            features: { seats: 3, analytics: false, sso: false, support: 'email' } },
          { id: '018f0000-0000-7000-8000-000000000023', code: 'business', version: 1, name: 'Business',
            prices: [{ id: '018f0000-0000-7000-8000-000000000024', currency: 'RUB', amount_minor: 299000, billing_period: 'month' }],
            features: { seats: 25, analytics: true, sso: true, support: 'priority' } },
        ],
      },
    }));
    await plansPage.goto(base + '/plans', { waitUntil: 'networkidle' });
    await scan(plansPage, `${theme} plans`);
    await plansPage.setViewportSize({ width: 393, height: 852 });
    await plansPage.reload({ waitUntil: 'networkidle' });
    await scan(plansPage, `${theme} mobile plans`);
    await plansPage.close();

    await context.close();
  }
  writeFileSync('screenshots/accessibility.json', JSON.stringify({ engine: 'axe-core 4.14', tags: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'], results, settingsRangeChecks }, null, 2));
  const bad = results.filter(result => result.violations.length);
  if (bad.length) { console.error(JSON.stringify(bad, null, 2)); throw new Error(`Accessibility violations in ${bad.length} states`); }
  console.log(`ACCESSIBILITY CHECKS PASSED: ${results.length} axe states, ${settingsRangeChecks.length} range cases, form focus, reduced motion and six widths at 140% text. Manual screen-reader review remains open.`);
} finally { await browser.close(); }
