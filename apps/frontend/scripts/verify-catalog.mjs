import assert from 'node:assert/strict';
import { launchBrowser, mockDefaultBranding, selectDropdown } from './e2e-support.mjs';

const base = new URL(process.env.BASE_URL ?? 'http://127.0.0.1:5173');
const month = { id: 'price-month', currency: 'RUB', amount_minor: 299000, billing_period: 'month' };
const year = { id: 'price-year', currency: 'RUB', amount_minor: 2990000, billing_period: 'year' };
const plans = [
  {
    id: 'business-1', code: 'business', name: 'Бизнес', version: 1, prices: [month, year],
    features: { seats: 25, analytics: true, sso: false, api_calls: 100000, storage_gb: 50, support: 'priority' },
  },
  { id: 'demo-1', code: 'demo', name: 'Демо', version: 1, prices: [], features: {} },
  { id: 'team-1', code: 'team', name: 'Команда', version: 1, prices: [], features: { seats: 50 } },
  { id: 'scale-1', code: 'scale', name: 'Масштаб', version: 1, prices: [], features: { seats: 75 } },
  { id: 'business-old', code: 'business', name: 'Бизнес — прежняя версия', version: 0, prices: [], features: {} },
];

async function sceneFrames(page) {
  const scene = page.locator('.platform-scene canvas');
  await scene.scrollIntoViewIfNeeded();
  return scene.evaluate(async (canvas) => {
    // Read a software copy. Repeated readback from the live GPU canvas can
    // change channel rounding even when the app has only painted one frame.
    const copy = document.createElement('canvas');
    const ctx = copy.getContext('2d', { willReadFrequently: true });
    const frame = () => {
      const { width, height } = canvas;
      copy.width = width;
      copy.height = height;
      ctx.drawImage(canvas, 0, 0);
      const data = ctx.getImageData(0, 0, width, height).data;
      let painted = 0;
      let checksum = 0;
      for (let i = 0; i < data.length; i += 4) {
        if (data[i + 3] > 64) painted++;
        checksum = (Math.imul(checksum, 31) + data[i] + 2 * data[i + 1] + 3 * data[i + 2]) >>> 0;
      }
      if (painted < width * height / 12) throw new Error('Platform scene is blank');
      return checksum;
    };
    const samples = [];
    for (let n = 0; n < 4; n++) {
      await new Promise(resolve => requestAnimationFrame(resolve));
      samples.push(frame());
    }
    return samples;
  });
}

async function verifyIntroduction(page, width, theme) {
  await page.getByRole('link', { name: 'О платформе', exact: true }).click();
  await page.waitForURL(url => url.pathname === '/platform');
  const banner = page.getByRole('banner');
  const main = page.getByRole('main');
  await main.getByRole('heading', { name: 'Общее пространство', level: 1 }).waitFor();
  assert.equal(await main.getByRole('heading', { level: 1 }).count(), 1);
  assert.equal(await page.locator('link[rel="canonical"]').getAttribute('href'), new URL('/platform', base).href);
  assert.equal(await banner.getByRole('link', { name: 'Войти', exact: true }).getAttribute('href'), '/login');
  assert.equal(await main.getByRole('link', { name: 'Начать', exact: true }).getAttribute('href'), '/register');
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);

  const team = main.getByRole('tab', { name: 'Команда', exact: true });
  const meeting = main.getByRole('tab', { name: 'Встреча', exact: true });
  const pause = main.getByRole('button', { name: 'Приостановить анимацию', exact: true });
  assert.equal(await pause.count(), 0);
  const still = await sceneFrames(page);
  assert.equal(new Set(still).size, 1, 'Reduced motion keeps the illustration still');
  await team.press('ArrowRight');
  await main.getByRole('tabpanel', { name: 'Встреча' }).getByRole('heading', { name: 'Календарь' }).waitFor();
  assert.equal(await meeting.evaluate(el => el === document.activeElement), true);
  const nextLayer = await sceneFrames(page);
  assert.equal(new Set(nextLayer).size, 1);
  assert.notEqual(nextLayer[0], still[0], 'The selected layer follows the workflow without autoplay');

  if (width === 1440) {
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await pause.waitFor();
    assert.ok(new Set(await sceneFrames(page)).size > 1, 'Animation advances');
    await pause.click();
    const resume = main.getByRole('button', { name: 'Продолжить анимацию', exact: true });
    await resume.waitFor();
    const paused = await sceneFrames(page);
    assert.equal(new Set(paused).size, 1, 'Pause stops playback');
    const other = theme === 'dark' ? 'light' : 'dark';
    await banner.getByRole('button', { name: other === 'light' ? 'Светлая тема' : 'Тёмная тема' }).click();
    await page.waitForFunction(expected => document.documentElement.dataset.theme === expected &&
      !document.documentElement.hasAttribute('data-theme-changing'), other);
    const recolored = await sceneFrames(page);
    assert.notEqual(recolored[0], paused[0], 'Paused illustration uses the current palette');
    assert.equal(new Set(recolored).size, 1);
    await page.setViewportSize({ width: 320, height: 700 });
    await page.waitForFunction(() => document.querySelector('.platform-scene canvas').width <= 320 * devicePixelRatio);
    assert.equal(new Set(await sceneFrames(page)).size, 1, 'Resizing preserves the paused frame');
    await resume.click();
    await pause.waitFor();
    assert.ok(new Set(await sceneFrames(page)).size > 1, 'Playback resumes after resize');
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await pause.waitFor({ state: 'detached' });
    assert.equal(new Set(await sceneFrames(page)).size, 1);
    await page.setViewportSize({ width, height: 900 });
    await banner.getByRole('button', { name: theme === 'light' ? 'Светлая тема' : 'Тёмная тема' }).click();
    await page.waitForFunction(expected => document.documentElement.dataset.theme === expected, theme);
  }

  const locale = banner.getByTestId('shell-locale-toggle');
  await locale.click();
  await main.getByRole('tabpanel', { name: 'Meeting' }).getByRole('heading', { name: 'Calendar' }).waitFor();
  await locale.click();
  await main.getByRole('link', { name: 'Тарифы', exact: true }).press('Enter');
  await page.waitForURL(url => url.pathname === '/');
  assert.equal(await page.locator('.platform-scene').count(), 0);
}

const browser = await launchBrowser();
try {
  for (const [width, theme] of [[320, 'light'], [568, 'light'], [1440, 'dark']]) {
    const touch = width === 568;
    const context = await browser.newContext({ viewport: { width, height: 900 }, reducedMotion: 'reduce', hasTouch: touch });
    try {
      const foreign = new Set();
      let injectedFilterRequests = 0;
      const errors = [];
      const fonts = new Set();
      context.on('request', (request) => {
        const url = new URL(request.url());
        if (!/^https?:$/.test(url.protocol) || url.origin === base.origin) return;
        // A locally installed AdGuard can inject scripts into loopback responses.
        // Frontend sources are checked independently, and no other host is exempt.
        if (url.hostname === 'local.adguard.org') injectedFilterRequests++;
        else foreign.add(url.origin);
      });
      context.on('response', (response) => {
        if (response.ok() && response.request().resourceType() === 'font') {
          fonts.add(new URL(response.url()).pathname);
        }
      });
      await mockDefaultBranding(context);
      await context.route('**/api/control/catalog/plans', (route) => route.fulfill({ json: { plans } }));
      await context.addInitScript((theme) => {
        localStorage.setItem('platform.locale', 'ru');
        localStorage.setItem('platform.theme', theme);
      }, theme);
      const page = await context.newPage();
      page.on('pageerror', (error) => errors.push(error.message));
      await page.goto(base.href);
      const card = page.locator('.plan').filter({ has: page.getByRole('heading', { name: 'Бизнес', exact: true }) });
      await card.waitFor();
      if (width === 320) await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
      await verifyIntroduction(page, width, theme);
      await card.waitFor();
      const cta = card.getByRole('link', { name: 'Выбрать тариф', exact: true });
      const detail = card.getByRole('link', { name: 'Подробнее о тарифе «Бизнес»', exact: true });
      const compareCard = card.getByRole('link', { name: 'Сравнить тариф «Бизнес»', exact: true });
      assert.equal(await page.locator('h1').innerText(), 'Тарифы');
      assert.equal(await page.locator('.catalog .app-page__header').evaluate((header) => header.classList.contains('visually-hidden')), true);
      assert.equal(await page.getByRole('heading', { name: 'Бизнес — прежняя версия' }).count(), 0);
      assert.doesNotMatch(await card.innerText(), /\bv\d+\b/);
      assert.equal(new URL(await detail.getAttribute('href'), base).pathname, '/plans/business');
      await detail.focus();
      assert.equal(await detail.evaluate((link) => link === document.activeElement && getComputedStyle(link).outlineStyle !== 'none'), true);
      const tooltip = page.getByRole('tooltip', { name: 'Подробнее о тарифе «Бизнес»', exact: true });
      await tooltip.waitFor();
      assert.ok(await tooltip.evaluate((tip) => Math.abs(parseFloat(getComputedStyle(tip).maxWidth) - visualViewport.width * .6) < 1));
      const icon = await detail.locator('use').getAttribute('href');
      assert.equal(new URL(icon, base).origin, base.origin);
      assert.equal(new URL(icon, base).hash, '#file-text');
      await page.waitForFunction(() => {
        const glyph = document.querySelector('.plan__details use');
        return glyph && glyph.getBBox().width > 0;
      });
      const ctaFits = await cta.evaluate((button) => {
        const article = button.closest('article');
        const style = getComputedStyle(article);
        const inner = article.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        return Math.abs(button.getBoundingClientRect().width - inner) < 1;
      });
      assert.equal(ctaFits, true, 'The purchase button fills the plan card');
      assert.match(await card.locator('.plan-prices__primary').innerText(), /2\s*990,00\s*₽/);
      assert.equal(await card.getByText('Включено', { exact: true }).count(), 1);
      assert.equal(await card.getByText('Приоритетная', { exact: true }).count(), 1);
      assert.equal(await card.getByText('Единый вход', { exact: true }).count(), 0);
      assert.equal(await card.locator('use[href$="#check"]').count(), 0);
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1), true);
      await detail.press('Enter');
      await page.waitForURL((url) => url.pathname === '/plans/business');
      await page.getByRole('heading', { name: 'Бизнес', exact: true }).waitFor();
      await page.locator('.plan-detail').getByText('Приоритетная', { exact: true }).waitFor();
      assert.doesNotMatch(await page.locator('.plan-detail').innerText(), /\bv\d+\b/);
      await page.getByRole('link', { name: 'Вернуться к тарифам' }).click();
      await compareCard.click();
      await page.waitForURL((url) => url.pathname === '/plans' && url.searchParams.get('plan') === 'business');
      const table = page.getByRole('table', { name: 'Сравнение' });
      await table.getByText('Приоритетная', { exact: true }).waitFor();
      const comparedNames = () => table.locator('thead th[scope="col"]').allTextContents();
      assert.deepEqual(await comparedNames(), ['Бизнес', 'Масштаб']);
      assert.equal(await table.locator('tbody tr').last().getByRole('cell').count(), 2);
      const first = page.locator('#comparison-plan');
      const second = page.locator('#comparison-second-plan');
      const firstMenu = page.locator('#comparison-plan-menu');
      const secondMenu = page.locator('#comparison-second-plan-menu');
      const activate = (trigger) => touch ? trigger.tap() : trigger.click();
      await activate(first);
      await firstMenu.waitFor();
      if (width < 768) await page.waitForFunction(() => history.state?.appMenu === 'comparison-plan-menu');
      const historyLength = await page.evaluate(() => history.length);
      await activate(second);
      await secondMenu.waitFor({ timeout: 2_000 });
      await firstMenu.waitFor({ state: 'detached' });
      assert.equal(await first.getAttribute('aria-expanded'), 'false');
      assert.equal(await second.getAttribute('aria-expanded'), 'true');
      await page.waitForFunction(() => document.activeElement?.closest('#comparison-second-plan-menu'));
      assert.equal(await page.evaluate(() => history.length), historyLength);
      const comparisonUrl = page.url();
      if (width < 768) {
        await page.waitForFunction(() => history.state?.appMenu === 'comparison-second-plan-menu');
        await page.goBack();
        assert.equal(await page.evaluate(() => history.state?.appMenu), undefined);
      } else {
        await page.keyboard.press('Escape');
      }
      await secondMenu.waitFor({ state: 'detached' });
      assert.equal(page.url(), comparisonUrl, 'Closing a replacement dropdown keeps the comparison open');
      await selectDropdown(page, 'comparison-second-plan', 'team-1');
      await page.waitForURL((url) => url.searchParams.get('compare') === 'team');
      await table.locator('thead th').nth(1).getByText('Команда', { exact: true }).waitFor();
      assert.deepEqual(await comparedNames(), ['Бизнес', 'Команда']);
      await selectDropdown(page, 'comparison-plan', 'team-1');
      await page.waitForURL((url) => url.searchParams.get('plan') === 'team' && url.searchParams.get('compare') === 'business');
      await table.locator('thead th').nth(0).getByText('Команда', { exact: true }).waitFor();
      assert.deepEqual(await comparedNames(), ['Команда', 'Бизнес']);
      assert.equal(await table.evaluate((element) => {
        const [first, second] = element.querySelectorAll('thead th');
        const frame = getComputedStyle(element.closest('.app-table-frame'));
        return Math.abs(first.getBoundingClientRect().y - second.getBoundingClientRect().y) < 1
          && parseFloat(frame.borderWidth) > 0 && parseFloat(frame.borderTopLeftRadius) > 0
          && getComputedStyle(second).borderInlineStartWidth === '1px';
      }), true, 'Comparison keeps two side-by-side columns with a divider inside the shared frame');
      assert.equal(await table.evaluate((element) => {
        const column = element.querySelector('thead th[scope="col"]');
        const sections = Array.from(element.querySelectorAll('tbody th[scope="rowgroup"]'));
        const value = element.querySelector('tbody td');
        const valueStyle = getComputedStyle(value);
        return getComputedStyle(column).textAlign === 'center'
          && parseFloat(getComputedStyle(column).fontSize) > parseFloat(valueStyle.fontSize)
          && valueStyle.textAlign === 'left'
          && sections.length > 1
          && sections.every((section) => {
            const style = getComputedStyle(section);
            return section.colSpan === 2
              && style.textAlign === 'center'
              && Number(style.fontWeight) > Number(valueStyle.fontWeight)
              && style.backgroundColor !== valueStyle.backgroundColor;
          });
      }), true, 'Plan names and full-width feature headings stand out from left-aligned values');
      assert.equal(await page.locator('.plans').getByRole('link', { name: /^Подробнее/ }).count(), 0);
      assert.equal(await table.locator('thead, tbody').getByRole('link', { name: /^Выбрать/ }).count(), 0);
      const footer = table.locator('tfoot');
      assert.deepEqual(await footer.getByRole('link').allTextContents(), ['Выбрать', 'Выбрать']);
      assert.equal(await footer.evaluate((element) => {
        const lastFeature = element.previousElementSibling;
        return lastFeature?.tagName === 'TBODY'
          && element.getBoundingClientRect().top >= lastFeature.getBoundingClientRect().bottom - 1
          && Array.from(element.rows[0].cells).every((cell) => getComputedStyle(cell).borderBottomWidth === '0px');
      }), true, 'The purchase buttons form the final two cells without an outer bottom border');
      await footer.getByRole('link', { name: 'Выбрать тариф «Бизнес»', exact: true }).click();
      await page.waitForURL((url) =>
        url.pathname === '/login' && url.searchParams.get('redirect') === '/plans/business?planPrice=price-month',
      );
      await page.goBack();
      await page.waitForURL((url) => url.searchParams.get('plan') === 'team' && url.searchParams.get('compare') === 'business');
      await footer.getByRole('link', { name: 'Выбрать тариф «Бизнес»', exact: true }).waitFor();
      await page.goto(new URL('/settings/appearance', base).href);
      await page.locator('.appearance-view').waitFor();
      await page.evaluate(async () => {
        await Promise.all(['Inter', 'Roboto', 'Space Mono'].map((family) => document.fonts.load(`400 14px "${family}"`)));
      });
      await page.goto(new URL('/login', base).href);
      await page.locator('form').first().waitFor();
      assert.ok(fonts.size >= 3, `Expected local font files: ${[...fonts]}`);
      assert.deepEqual([...foreign], [], 'The application requested a resource from another origin');
      assert.deepEqual(errors, []);
      console.log(`Catalog ${width}px/${theme}: layout, local sprite and ${fonts.size} local font files, no external asset requests${injectedFilterRequests ? ' (excluding local AdGuard injection)' : ''}`);
    } finally {
      await context.close();
    }
  }
} finally {
  await browser.close();
}
