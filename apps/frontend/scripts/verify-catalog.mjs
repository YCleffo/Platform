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
      const cta = card.getByRole('link', { name: 'Выбрать этот тариф', exact: true });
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
      assert.equal(await card.getByText('Единый вход (SSO)', { exact: true }).count(), 0);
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
      const table = page.getByRole('table', { name: 'Сравнение тарифов' });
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
