// Responsive shell navigation: overflow, active state, menu lifecycle, resize and scroll restoration.
import assert from 'node:assert/strict';
import { launchBrowser, mockDefaultBranding, passkeyOrigin, verifyBottomNavigationSettings } from './e2e-support.mjs';

const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
const browser = await launchBrowser();
const context = await browser.newContext({
  viewport: { width: 320, height: 568 },
  hasTouch: true,
  isMobile: true,
  ignoreHTTPSErrors: true,
});
await mockDefaultBranding(context);
await context.addInitScript(() => {
  localStorage.setItem('platform.locale', 'ru');
  localStorage.setItem('platform.theme', 'light');
});
const page = await context.newPage();
const errors = [];
page.on('pageerror', (error) => errors.push(error.message));

const noHorizontalOverflow = async () => {
  const sizes = await page.evaluate(() => ({
    document: document.documentElement.scrollWidth,
    body: document.body.scrollWidth,
    viewport: window.innerWidth,
  }));
  assert.ok(
    sizes.document <= sizes.viewport + 1 && sizes.body <= sizes.viewport + 1,
    `horizontal overflow at ${sizes.viewport}px: ${JSON.stringify(sizes)}`,
  );
};

async function verifySkipLink(path, landmarkId) {
  await page.goto(`${base}${path}`);
  const skip = page.locator(`a[href="#${landmarkId}"]`);
  await skip.focus();
  await skip.press('Enter');
  await page.waitForFunction(id => document.activeElement?.id === id, landmarkId);
}

async function verifyWideCanvas() {
  const desktop = await browser.newContext({ viewport: { width: 1440, height: 980 }, reducedMotion: 'reduce' });
  await mockDefaultBranding(desktop);
  const screen = await desktop.newPage();
  const header = screen.locator('.app-header');
  const headerContent = header.locator('.app-header__inner');
  const routeSurface = screen.locator('.app-layout__route');
  const settings = screen.locator('.app-settings-page-frame--split');
  const checkFrame = async (viewportWidth, hasSidebar = false) => {
    const band = await header.boundingBox();
    const box = await headerContent.boundingBox();
    const expected = Math.min(viewportWidth, 2560);
    const workspaceStart = (viewportWidth - expected) / 2;
    let contentStart = workspaceStart;
    if (hasSidebar) {
      const sidebar = await screen.locator('.app-workspace-sidebar').boundingBox();
      assert.equal(sidebar.x, workspaceStart, 'The sidebar starts at the shared workspace edge');
      contentStart += sidebar.width;
      assert.equal(band.x, contentStart, 'The header begins beside the sidebar');
      assert.equal(band.x + band.width, viewportWidth, 'The header band reaches the viewport edge');
      assert.equal(band.y + band.height, (await screen.locator('.app-workspace-sidebar__heading').boundingBox()).height);
    } else {
      assert.equal(band.width, viewportWidth, 'The header surface covers the entire viewport');
      assert.equal(band.x, 0);
    }
    assert.equal(box.x, contentStart, 'The header content aligns with the workspace content');
    assert.equal(box.x + box.width, workspaceStart + expected, 'The workspace shares one width ceiling');
    assert.ok(await screen.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    return box;
  };
  try {
    for (const width of [1440, 3840, 5120]) {
      await screen.setViewportSize({ width, height: 980 });
      await screen.goto(`${base}/__dev/components`);
      const gallery = screen.locator('.components-view');
      await gallery.waitFor();
      const box = await checkFrame(width, true);
      const galleryBox = await gallery.boundingBox();
      const gutters = await routeSurface.evaluate(el => parseFloat(getComputedStyle(el.closest('main')).paddingInlineStart));
      assert.equal(gutters, 12, 'The workspace uses the shared compact content gutter');
      assert.ok(galleryBox.x >= box.x + gutters);
      assert.ok(galleryBox.x + galleryBox.width <= box.x + box.width - gutters);
      if (width >= 3840) assert.ok(galleryBox.width > 2200, 'Workspaces keep useful room at 4K');

      await screen.locator('.app-workspace-sidebar__nav a[href="/settings"]').click();
      await settings.waitFor();
      const settingsBox = await settings.boundingBox();
      const extraRoom = await settings.evaluate(el =>
        -parseFloat(getComputedStyle(el).marginInlineStart));
      assert.ok(extraRoom > 0 && extraRoom < gutters, 'Settings use part of the shell padding for more room');
      assert.equal(settingsBox.x, galleryBox.x - extraRoom);
      assert.equal(settingsBox.width, galleryBox.width + 2 * extraRoom,
        'The wider settings frame stays centered in the shared canvas');
      assert.ok(settingsBox.x >= box.x && settingsBox.x + settingsBox.width <= box.x + box.width);
      assert.deepEqual(await headerContent.boundingBox(), box);
    }
    await screen.goto(`${base}/operator`);
    await screen.locator('#operator-email').waitFor();
    await checkFrame(5120);
    await screen.goto(`${base}/login`);
    await screen.locator('#login-email').waitFor();
    await checkFrame(5120);
  } finally {
    await desktop.close();
  }
}

async function verifySmallScreenScaleAndLabels() {
  const fontSize = () => page.evaluate(() => parseFloat(getComputedStyle(document.body).fontSize));
  const override = await page.evaluate(() =>
    document.documentElement.style.getPropertyValue('--ui-font-scale'),
  );
  const scale = (value) => page.evaluate((factor) => {
    const style = document.documentElement.style;
    if (factor === '') style.removeProperty('--ui-font-scale');
    else style.setProperty('--ui-font-scale', factor);
  }, value);
  const settings = page.locator('.app-bottom-nav a[href="/settings"]');
  const label = settings.locator('.app-bottom-nav__label');
  await scale('1');
  const sizes = [];
  for (const width of [500, 440, 390, 360, 359, 320, 280]) {
    await page.setViewportSize({ width, height: 680 });
    sizes.push(await fontSize());
    await noHorizontalOverflow();
  }
  assert.deepEqual(sizes, [12, 12, 12, 12, 11, 11, 11], 'Small phones use the compact base size');
  const heading = page.getByRole('banner').locator('.app-layout__section-title');
  assert.ok(await heading.evaluate(el => parseFloat(getComputedStyle(el).fontSize)) > sizes.at(-1));
  await scale('1.4');
  assert.ok(Math.abs(await fontSize() / sizes.at(-1) - 1.4) < 0.01);

  // Two guest links still have space at double scale. Larger text must switch to icon-only mode.
  await scale('2');
  await label.waitFor();
  await scale('3.5');
  await label.waitFor({ state: 'hidden' });
  assert.equal(await settings.getAttribute('aria-label'), 'Настройки');
  assert.equal(await settings.locator('svg').isVisible(), true);
  await noHorizontalOverflow();

  await page.setViewportSize({ width: 500, height: 680 });
  await scale('1');
  await label.waitFor();
  await page.waitForFunction(() => {
    const label = document.querySelector('.app-bottom-nav a[href="/settings"] .app-bottom-nav__label');
    return label && label.clientWidth > 0 && label.scrollWidth <= label.clientWidth + 1;
  });
  await scale(override);
}

async function verifyRouteMotion() {
  for (const { width, reducedMotion, animations } of [
    { width: 320, reducedMotion: 'no-preference', animations: true },
    { width: 320, reducedMotion: 'reduce', animations: true },
    { width: 393, reducedMotion: 'no-preference', animations: false },
  ]) {
    const motionContext = await browser.newContext({ viewport: { width, height: 816 }, isMobile: true, hasTouch: true, reducedMotion });
    try {
      await mockDefaultBranding(motionContext);
      await motionContext.addInitScript(animations => {
        localStorage.setItem('platform.appearance.v1', JSON.stringify({ fontScale: 1.4, animations }));
      }, animations);
      const motionPage = await motionContext.newPage();
      await motionPage.goto(`${base}/settings`);
      const catalog = motionPage.locator('.app-bottom-nav a[href="/"]');
      await catalog.waitFor();
      await motionPage.evaluate(() => {
        const stage = document.querySelector('.app-layout__page');
        const root = document.documentElement;
        const measurement = { classChanges: 0, maxOverflow: 0, done: false };
        window.routeMotionMeasurement = measurement;
        const observer = new MutationObserver(records => { measurement.classChanges += records.length; });
        observer.observe(stage, { attributes: true, attributeFilter: ['class'] });
        const sample = () => {
          measurement.maxOverflow = Math.max(measurement.maxOverflow, root.scrollWidth - root.clientWidth);
          if (measurement.done) observer.disconnect();
          else requestAnimationFrame(sample);
        };
        requestAnimationFrame(sample);
      });
      await catalog.tap();
      await motionPage.waitForURL(`${base}/`);
      await motionPage.locator('.app-bottom-nav a[href="/"][aria-current="page"]').waitFor();
      const expectsMotion = animations && reducedMotion !== 'reduce';
      if (expectsMotion) await motionPage.waitForFunction(() => window.routeMotionMeasurement.classChanges >= 2);
      const measurement = await motionPage.evaluate(async () => {
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        window.routeMotionMeasurement.done = true;
        return window.routeMotionMeasurement;
      });
      assert.equal(measurement.maxOverflow, 0, `Navigation causes horizontal overflow at ${width}px`);
      if (!expectsMotion) assert.equal(measurement.classChanges, 0, 'Reduced motion must skip the route transition');

      const menuTrigger = motionPage.locator('.app-layout__menu-button');
      await menuTrigger.tap();
      const menuLayer = motionPage.getByRole('dialog');
      await menuLayer.waitFor();
      if (!expectsMotion) {
        assert.equal(await menuLayer.evaluate(el => el.getAnimations({ subtree: true }).length), 0,
          'Reduced motion must skip the mobile menu transition');
      }
    } finally {
      await motionContext.close();
    }
  }
}

async function verifyBarScrub() {
  await page.setViewportSize({ width: 390, height: 800 });
  await page.goto(`${base}/`);
  const current = page.locator('.app-bottom-nav a[aria-current="page"][href="/"]');
  const settings = page.locator('.app-bottom-nav a[href="/settings"]');
  const label = settings.locator('.app-bottom-nav__label');
  await current.locator('.app-bottom-nav__label--visible').waitFor();
  const start = await current.boundingBox();
  const target = await settings.boundingBox();
  const x = start.x + start.width / 2;
  const y = start.y + start.height / 2;
  const client = await context.newCDPSession(page);
  const startTouch = () => client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
  const moveTouch = (position) => client.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: position, y }] });
  try {
    await startTouch();
    await moveTouch(x + 24);
    await page.waitForFunction(() => parseFloat(document.querySelector('.app-layout__page').style.getPropertyValue('--page-scrub-offset')) < 0);
    assert.equal(new URL(page.url()).pathname, '/', 'The outgoing page follows the touch before navigation');
    await client.send('Input.dispatchTouchEvent', { type: 'touchCancel', touchPoints: [] });
    await page.waitForFunction(() => document.querySelector('.app-layout__page').style.getPropertyValue('--page-scrub-offset') === '0px');
    assert.equal(new URL(page.url()).pathname, '/', 'A cancelled swipe restores the same route');
    await label.evaluate((element) => {
      const nav = element.closest('nav');
      window.navLabelFrames = [];
      nav.addEventListener('pointerup', () => {
        const startTime = performance.now();
        const sample = () => {
          const text = element.querySelector('.app-bottom-nav__label-text');
          window.navLabelFrames.push({
            width: element.getBoundingClientRect().width,
            opacity: Number(getComputedStyle(text).opacity),
            visible: [...nav.querySelectorAll('.app-bottom-nav__label')].filter(item =>
              getComputedStyle(item).visibility === 'visible').map(item => ({
                available: item.getBoundingClientRect().width,
                required: item.querySelector('.app-bottom-nav__label-text').getBoundingClientRect().width,
              })),
          });
          if (performance.now() - startTime < 650) requestAnimationFrame(sample);
        };
        requestAnimationFrame(sample);
      }, { once: true });
    });
    await startTouch();
    for (let step = 1; step <= 5; step++) {
      await moveTouch(x + (target.x + target.width / 2 - x) * step / 5);
    }
    await page.locator('.app-layout__page-preview').getByText('Настройки').waitFor();
    assert.equal(new URL(page.url()).pathname, '/');
    await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await page.waitForURL(`${base}/settings`);
    await settings.locator('.app-bottom-nav__label--visible').waitFor();
    await page.waitForFunction(() => {
      const a = document.querySelector('.app-bottom-nav__link--active');
      const pill = document.querySelector('.app-bottom-nav__pill');
      const label = a?.querySelector('.app-bottom-nav__label');
      const text = label?.querySelector('.app-bottom-nav__label-text');
      if (!a || !pill || !label || !text) return false;
      const bounds = a.getBoundingClientRect();
      const capsule = pill.getBoundingClientRect();
      return Math.abs(bounds.left - capsule.left) < 1 && Math.abs(bounds.width - capsule.width) < 1
        && Math.abs(label.getBoundingClientRect().width - text.getBoundingClientRect().width) < 1;
    });
    const maximum = (await label.boundingBox()).width;
    const frames = await page.evaluate(() => window.navLabelFrames);
    const intermediate = frames.filter(({ width }) => width > 1 && width < maximum - 1);
    assert.ok(intermediate.length,
      'The label animates through intermediate widths instead of popping in');
    assert.ok(intermediate.every(({ opacity }) => opacity === 1),
      'The label stays at full opacity throughout the animation');
    for (const { visible } of frames) {
      assert.ok(visible.length <= 1, 'Only one label can be visible at a time');
      for (const { available, required } of visible)
        assert.ok(available >= required - 1, 'Never reveal a partial label');
    }
    const gaps = await settings.evaluate(link => {
      const nav = link.closest('.app-bottom-nav');
      const pill = nav.querySelector('.app-bottom-nav__pill').getBoundingClientRect();
      const outer = nav.getBoundingClientRect();
      return [pill.top - outer.top, outer.bottom - pill.bottom, outer.right - pill.right];
    });
    assert.ok(Math.max(...gaps) - Math.min(...gaps) < 1, 'The outermost capsule has equal vertical and side insets');

    await page.goto(`${base}/settings/navigation`);
    const swipe = page.locator('#settings-mobile-page-swipe');
    await swipe.uncheck();
    await page.reload();
    assert.equal(await swipe.isChecked(), false, 'The navigation gesture preference is saved');
    const drag = async (from, to, top) => {
      await client.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: from, y: top }] });
      await client.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: to, y: top }] });
      await client.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    };
    const activeBox = await settings.boundingBox();
    const catalogBox = await page.locator('.app-bottom-nav a[href="/"]').boundingBox();
    await drag(activeBox.x + activeBox.width / 2, catalogBox.x + catalogBox.width / 2, activeBox.y + activeBox.height / 2);
    await drag(90, 280, 565);
    assert.equal(page.url(), `${base}/settings/navigation`, 'Dragging the page and bottom bar no longer changes sections');
    assert.equal(await page.locator('.app-layout__page-preview').count(), 0);
    await page.locator('.app-bottom-nav a[href="/"]').tap();
    await page.waitForURL(`${base}/`);
  } finally {
    await client.detach();
  }
}

async function verifyBottomPages() {
  const ctx = await browser.newContext({ viewport: { width: 320, height: 700 }, hasTouch: true, isMobile: true });
  try {
    await mockDefaultBranding(ctx);
    await ctx.addInitScript(() => {
      localStorage.setItem('platform.locale', 'ru');
      localStorage.setItem('platform.appearance.v1', JSON.stringify({ fontScale: 1.4 }));
    });
    const screen = await ctx.newPage();
    screen.on('pageerror', error => errors.push(error.message));
    await screen.goto(`${base}/settings`);
    await verifyBottomNavigationSettings(screen, ['/', '/settings'], 'settings');
  } finally {
    await ctx.close();
  }
}

async function verifySignInPresentation() {
  const origin = passkeyOrigin();
  const signInContext = await browser.newContext({ viewport: { width: 920, height: 960 } });
  await mockDefaultBranding(signInContext);
  await signInContext.addInitScript(() => {
    localStorage.setItem('platform.locale', 'ru');
    localStorage.setItem('platform.theme', 'dark');
    localStorage.setItem('platform.appearance.v1', JSON.stringify({
      fontScale: 1.4,
      palettePresetId: 'mt_9009',
      colorMode: 'custom',
      accentColor: '#7FA480',
      backgroundColor: '#EEEBE2',
    }));
  });
  const signIn = await signInContext.newPage();
  await signIn.route('**/api/auth/providers', route => route.fulfill({
    json: { status: 'success', data: { items: [{ code: 'google', loginEnabled: true }] } },
  }));
  const routes = [
    ['/login', 'login-password'],
    ['/admin/login', 'admin-password'],
    ['/drive', 'login-password'],
    ['/operator', 'operator-password'],
  ];
  try {
    await signIn.goto(`${origin}/login`);
    await signIn.locator('#login-email').waitFor();
    const hasEducation = await signIn.evaluate(() =>
      document.querySelector('#app').__vue_app__.config.globalProperties.$router.hasRoute('education-login'));
    if (hasEducation) routes.push(['/education/login', 'education-password']);
    for (const [path, id] of routes) {
      await signIn.goto(`${origin}${path}`);
      const form = signIn.locator('.app-sign-in form');
      const password = form.locator(`#${id}`);
      await password.waitFor();
      assert.equal(await password.getAttribute('placeholder'), '********', path);
      assert.equal(await form.count(), 1, path);
      assert.equal(await signIn.locator('html').getAttribute('data-color-mode'), 'custom');
      if (path === '/drive') {
        assert.equal(new URL(signIn.url()).searchParams.get('redirect'), '/drive');
        assert.equal(new URL(signIn.url()).pathname, '/login');
        assert.equal(await signIn.getByRole('heading', { name: 'Вход', exact: true }).count(), 1);
        assert.equal(await signIn.locator('#login-email:focus').count(), 1);
      }
      for (const width of [920, 320]) {
        await signIn.setViewportSize({ width, height: 980 });
        await signIn.waitForFunction(() => {
          const card = document.querySelector('.app-auth-frame__card');
          const main = card.closest('main');
          const a = card.getBoundingClientRect();
          const b = main.getBoundingClientRect();
          const style = getComputedStyle(main);
          const top = b.top + parseFloat(style.paddingTop);
          const bottom = b.bottom - parseFloat(style.paddingBottom);
          return document.documentElement.scrollWidth <= innerWidth + 1 &&
            (a.height > bottom - top || Math.abs((a.top + a.bottom - top - bottom) / 2) < 3);
        });
      }
      const eye = form.getByRole('button', { name: 'Показать пароль', exact: true });
      await eye.hover();
      assert.equal(await signIn.getByRole('tooltip', { name: 'Показать пароль' }).count(), 0, path);
      assert.equal(await eye.getAttribute('aria-describedby'), null, path);
      await eye.focus();
      await eye.press('Enter');
      assert.equal(await password.getAttribute('type'), 'text', path);
      await form.getByRole('button', { name: 'Скрыть пароль', exact: true }).press('Enter');
      assert.equal(await password.getAttribute('type'), 'password', path);
      const submit = form.locator('button[type="submit"]');
      await submit.hover();
      assert.ok(await submit.evaluate((el) => getComputedStyle(el).transitionDuration.split(',').every(time => parseFloat(time) === 0)), path);
      if (id === 'admin-password' || id === 'education-password') {
        const passkey = form.getByRole('button', { name: 'Войти с ключом', exact: true });
        await passkey.waitFor();
        assert.ok(await passkey.isEnabled(), path);
        const alternatives = form.getByRole('button', { name: 'Другие способы входа', exact: true });
        if (id === 'education-password') {
          assert.equal(await alternatives.count(), 0, path);
          continue;
        }
        assert.equal(await alternatives.getAttribute('aria-expanded'), 'false');
        await alternatives.press('Enter');
        await form.getByRole('button', { name: 'Войти через Google', exact: true }).waitFor();
        assert.ok(await passkey.isVisible(), path);
      }
    }
  } finally {
    await signInContext.close();
  }
}

async function verifyOperatorShell() {
  const operator = await context.newPage();
  await operator.addInitScript(() => {
    localStorage.setItem('platform.appearance.v1', JSON.stringify({
      fontScale: 1.4, colorMode: 'custom', accentColor: '#513a2a', backgroundColor: '#d8d2c3',
    }));
  });
  const operatorErrors = [];
  operator.on('pageerror', (error) => operatorErrors.push(error.message));
  let revoked = false;
  await operator.route('**/api/control/**', (request) => {
    const path = new URL(request.request().url()).pathname;
    if (path === '/api/control/auth/login') {
      return request.fulfill({ json: { access_token: 'operator', refresh_token: 'operator-refresh' } });
    }
    if (path === '/api/control/operator/me') {
      return request.fulfill({
        json: { user: { id: '1', email: 'operator@example.test' }, privacy: false, finance: false, catalog: true },
      });
    }
    if (path === '/api/control/operator/catalog/plans') return request.fulfill({
      json: { plans: [{ id: 'preview', name: 'Тестовый тариф', code: 'preview', version: 1, status: 'published', prices: [], features: {} }] },
    });
    if (path === '/api/control/auth/logout') {
      revoked = request.request().headers().authorization === 'Bearer operator';
      return request.fulfill({ status: 204 });
    }
    return request.fulfill({ status: 404, json: { error: { code: 'resource_not_found' } } });
  });
  try {
    await operator.goto(`${base}/operator`);
    const nav = operator.locator('.app-bottom-nav');
    const catalog = nav.locator('a[href="/operator/catalog"]');
    assert.equal(await catalog.count(), 0, 'catalog shortcut requires an operator session');
    await operator.locator('#operator-email').fill('operator@example.test');
    await operator.locator('#operator-password').fill('test-fixture-only');
    await operator.locator('.app-sign-in button[type="submit"]').click();
    await catalog.waitFor();
    const pinnedHeader = await operator.locator('.app-header').elementHandle();
    const pinnedNav = await nav.elementHandle();
    await catalog.tap();
    await operator.waitForURL(`${base}/operator/catalog`);
    await operator.locator('.catalog-editor').waitFor();
    assert.equal(await catalog.getAttribute('aria-current'), 'page');
    assert.equal(await pinnedHeader.evaluate((node) => node === document.querySelector('.app-header')), true);
    assert.equal(await pinnedNav.evaluate((node) => node === document.querySelector('.app-bottom-nav')), true);

    const accordion = operator.locator('[data-row-key="preview"]');
    await accordion.getByRole('button', { name: 'Тестовый тариф', exact: true }).click();
    await accordion.getByRole('button', { name: 'Просмотреть', exact: true }).waitFor();
    assert.ok(await operator.evaluate(() => {
      const root = document.documentElement;
      return root.dataset.colorMode === 'custom'
        && getComputedStyle(root).getPropertyValue('--ui-font-scale').trim() === '1.4'
        && root.scrollWidth <= window.innerWidth + 1;
    }), 'The mobile catalog fits at 320px with a custom palette and 140% text');
    await operator.setViewportSize({ width: 1440, height: 900 });
    const planTable = operator.getByRole('table');
    await planTable.getByRole('columnheader', { name: 'Версия', exact: true }).waitFor();
    const fullWidth = (await planTable.boundingBox()).width;
    assert.ok(fullWidth > 900, 'The catalog table must not be squeezed into an empty editor column');
    await planTable.getByRole('button', { name: 'Просмотреть', exact: true }).click();
    const editor = operator.getByRole('dialog');
    await editor.waitFor();
    assert.equal((await planTable.boundingBox()).width, fullWidth);
    await operator.keyboard.press('Escape');
    await editor.waitFor({ state: 'hidden' });
    await operator.setViewportSize({ width: 320, height: 568 });
    await operator.getByRole('button', { name: 'Открыть меню', exact: true }).click();
    const menu = operator.getByRole('dialog', { name: 'Меню', exact: true });
    await menu.locator('.mobile-menu__footer button').click();
    await operator.waitForURL(`${base}/operator`);
    await operator.locator('#operator-email').waitFor();
    assert.equal(await catalog.count(), 0);
    assert.equal(revoked, true);
    assert.deepEqual(operatorErrors, []);
  } finally {
    await operator.close();
  }
}

try {
  await verifySkipLink('/login', 'public-main');
  await verifySkipLink('/platform', 'public-main');
  await verifySkipLink('/settings', 'main-content');
  await verifySkipLink('/nonexistent-route-for-ux-fixture', 'main-content');
  assert.equal(await page.locator('main').getByRole('heading', { level: 1 }).count(), 1);
  assert.equal(await page.locator('.app-header .app-breadcrumbs').count(), 0);
  await page.goto(`${base}/plans`, { waitUntil: 'domcontentloaded' });
  const plansHeading = page.locator('main').getByRole('heading', { level: 1 });
  await plansHeading.waitFor();
  assert.equal(await plansHeading.count(), 1);
  assert.equal(await page.locator('.app-header .app-breadcrumbs').count(), 0);
  const back = page.getByRole('banner').locator('[data-page-back][href="/"]');
  await back.waitFor();
  assert.equal(await back.getAttribute('aria-label'), 'Вернуться к тарифам');
  assert.equal(await page.locator('main [data-page-back]').count(), 0);
  await page.setViewportSize({ width: 1024, height: 768 });
  await page.locator('main .app-page-header__navigation a[href="/"]').waitFor();
  assert.equal(await page.locator('main .app-page-header__navigation a[href="/"]').isVisible(), true);
  assert.equal(await back.count(), 0);
  await page.setViewportSize({ width: 320, height: 568 });
  await back.waitFor();
  assert.equal(await page.locator('.app-bottom-nav a[href="/"]').getAttribute('aria-current'), 'page');
  await page.goto(`${base}/settings`, { waitUntil: 'domcontentloaded' });
  await page.locator('main#main-content').waitFor();
  await page.locator('.app-settings-page__directory').waitFor();
  assert.equal(await page.locator('[data-app-scroll]').evaluate(scroller => {
    const css = getComputedStyle(scroller);
    return css.paddingBlockEnd === css.paddingBlockStart && !scroller.hasAttribute('data-scroll-overflow');
  }), true, 'Short pages do not reserve space for scroll clearance');
  await verifySmallScreenScaleAndLabels();

  for (const [width, height] of [
    [320, 568],
    [360, 800],
    [390, 844],
    [768, 1024],
    [1024, 768],
    [1366, 768],
    [1920, 1080],
    [568, 320],
  ]) {
    await page.setViewportSize({ width, height });
    await page.waitForTimeout(250);
    await noHorizontalOverflow();
  }

  await page.setViewportSize({ width: 320, height: 568 });
  await page.waitForTimeout(300);

  const bottomNav = page.locator('.app-bottom-nav');
  assert.equal(await bottomNav.isVisible(), true, 'bottom navigation is hidden at 320');
  const targets = await bottomNav.locator('a').evaluateAll((links) =>
    links.map((link) => {
      const rect = link.getBoundingClientRect();
      return { width: rect.width, height: rect.height, current: link.getAttribute('aria-current') };
    }),
  );
  assert.equal(targets.length, 2, 'unexpected guest navigation item count');
  assert.deepEqual(await bottomNav.locator('a').evaluateAll(links => links.map(link => link.getAttribute('href'))),
    ['/', '/settings']);
  for (const target of targets) {
    assert.ok(
      target.height >= 44 && target.width >= 44,
      `small bottom-navigation target: ${JSON.stringify(target)}`,
    );
  }
  assert.equal(targets.filter((target) => target.current === 'page').length, 1);

  assert.equal(await page.locator('main').getByRole('heading', { level: 1 }).count(), 1);
  assert.equal(await page.locator('.app-header .app-breadcrumbs').count(), 0);
  assert.equal(await bottomNav.locator('a[href="/settings"]').getAttribute('aria-current'), 'page');

  assert.equal(await page.locator('.app-workspace-sidebar__nav').isVisible(), false);
  const menuButton = page.locator('.app-layout__menu-button');
  assert.equal(await menuButton.isVisible(), true);

  await page.locator('[data-settings-section-link="settings-appearance"]').tap();
  await page.waitForURL(`${base}/settings/appearance`);
  await page.locator('.appearance-view').waitFor();
  await page.locator('[data-app-scroll][data-scroll-overflow]').waitFor();
  assert.equal(await page.locator('[data-app-scroll]').evaluate(scroller => {
    const css = getComputedStyle(scroller);
    return parseFloat(css.paddingBlockEnd) > parseFloat(css.paddingBlockStart);
  }), true, 'Long pages reserve clearance above mobile navigation');
  await page.waitForFunction(() => !document.querySelector('[data-app-page-transition]'));
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
  const positionBeforeMenu = await page.locator('[data-app-scroll]').evaluate((scroller) => {
    scroller.scrollTop = 200;
    return scroller.scrollTop;
  });
  const widthBeforeMenu = await page.locator('[data-app-scroll]').evaluate(scroller => scroller.clientWidth);
  assert.ok(positionBeforeMenu > 0);
  await menuButton.tap();
  const menu = page.getByRole('dialog');
  await menu.waitFor();
  await page.waitForFunction(() => document.querySelector('.app-header').getBoundingClientRect().bottom >= innerHeight - 1);
  assert.equal(await menu.evaluate((element) => {
    const header = element.querySelector('.app-header').getBoundingClientRect();
    const panel = element.querySelector('.app-layout__mobile-menu').getBoundingClientRect();
    const site = document.querySelector('[data-app-scroll]');
    const bottomNav = document.querySelector('.app-bottom-nav');
    return Math.abs(panel.top) < 1 && Math.abs(panel.bottom - header.top) < 1
      && Math.abs(header.bottom - innerHeight) < 1 && Math.abs(panel.right - innerWidth) < 1
      && site.inert && site.getBoundingClientRect().top >= innerHeight - 1
      && bottomNav.inert && bottomNav.getBoundingClientRect().top >= innerHeight;
  }), true, 'Only the menu and the original header should remain in the viewport');
  await noHorizontalOverflow();
  assert.equal(await page.evaluate(() => getComputedStyle(document.body).overflow), 'hidden');
  assert.deepEqual(await page.locator('[data-app-scroll]').evaluate(scroll => [
    getComputedStyle(scroll).overflowY,
    scroll.clientWidth,
    scroll.hasAttribute('data-app-scroll-locked'),
  ]), ['auto', widthBeforeMenu, true], 'Locking the page keeps the app scrollbar and its layout');
  assert.equal(
    await page.evaluate(() => Boolean(document.activeElement?.closest('[role="dialog"]'))),
    true,
    'focus did not move into the mobile menu',
  );
  for (const key of ['Tab', 'Shift+Tab']) {
    for (let index = 0; index < 12; index++) {
      await page.keyboard.press(key);
      assert.equal(
        await page.evaluate(() => Boolean(document.activeElement?.closest('[role="dialog"]'))),
        true,
        `focus escaped the mobile menu with ${key}`,
      );
    }
  }
  await page.keyboard.press('Escape');
  await menu.waitFor({ state: 'detached' });
  await page.waitForFunction(() => Math.abs(document.querySelector('.app-header').getBoundingClientRect().top) < 1);
  assert.equal(await page.locator('[data-app-scroll]').evaluate((scroller) => scroller.scrollTop), positionBeforeMenu);
  assert.equal(await page.evaluate(() => getComputedStyle(document.body).overflow), 'visible');
  assert.equal(await page.locator('[data-app-scroll]').evaluate(scroll => getComputedStyle(scroll).overflowY), 'auto');
  assert.equal(
    await menuButton.evaluate((element) => element === document.activeElement),
    true,
    'focus was not restored to the menu button',
  );

  await menuButton.tap();
  await menu.waitFor();
  await menu.getByRole('button', { name: 'Тёмная тема' }).click();
  await page.waitForFunction(() => document.documentElement.dataset.theme === 'dark');
  assert.equal(await menu.isVisible(), true, 'theme changes must preserve the menu');
  await menu.getByRole('button', { name: /^Язык RU/ }).click();
  await menu.getByRole('button', { name: /^Language EN/ }).waitFor();
  await menu.getByRole('button', { name: /^Language EN/ }).click();
  await menu.getByRole('button', { name: 'Светлая тема' }).click();
  await page.waitForFunction(() => document.documentElement.dataset.theme === 'light');
  await page.setViewportSize({ width: 568, height: 320 });
  await page.waitForFunction(() => {
    const header = document.querySelector('.app-header')?.getBoundingClientRect();
    const menu = document.querySelector('.app-layout__mobile-menu')?.getBoundingClientRect();
    const footer = document.querySelector('.mobile-menu__footer')?.getBoundingClientRect();
    const scroll = document.querySelector('.mobile-menu__scroll');
    return header && menu && footer && scroll && Math.abs(menu.bottom - header.top) < 1
      && Math.abs(header.bottom - innerHeight) < 1 && footer.bottom <= menu.bottom
      && scroll.scrollHeight > scroll.clientHeight;
  });
  await noHorizontalOverflow();
  await menu.getByRole('button', { name: 'Закрыть', exact: true }).tap();
  await menu.waitFor({ state: 'detached' });
  await page.setViewportSize({ width: 320, height: 568 });
  await page.evaluate(() => document.documentElement.style.removeProperty('--ui-font-scale'));

  await menuButton.click();
  await menu.waitFor();
  assert.equal(await menu.getByRole('link', { name: 'Тарифы', exact: true }).count(), 1);
  assert.equal(await menu.getByRole('link', { name: 'Настройки', exact: true }).getAttribute('aria-current'), 'page');
  await menu.getByRole('link', { name: 'Войти', exact: true }).click();
  await page.waitForURL(`${base}/login`);
  await menu.waitFor({ state: 'detached' });
  assert.equal(await page.evaluate(() => getComputedStyle(document.body).overflow), 'visible');
  assert.equal(
    await page.evaluate(() => document.activeElement?.id),
    'login-email',
    'route focus did not move to the first field',
  );
  await page.goto(`${base}/settings`);
  await page.locator('.app-bottom-nav a[href="/"]').click();
  await page.waitForURL(`${base}/`);

  await menuButton.click();
  await menu.waitFor();
  await page.setViewportSize({ width: 768, height: 900 });
  await menu.waitFor({ state: 'detached' });
  await page.waitForTimeout(300);
  await noHorizontalOverflow();
  assert.equal(await page.locator('.app-bottom-nav').isVisible(), false);
  assert.equal(await page.locator('.app-layout__menu-button').isVisible(), false);
  assert.equal(await page.locator('.app-workspace-sidebar__nav').isVisible(), true);
    assert.equal(await page.locator('.app-header nav').count(), 0);

  await page.setViewportSize({ width: 320, height: 568 });
  await page.waitForTimeout(300);
  await noHorizontalOverflow();
  assert.equal(await page.locator('.app-bottom-nav').isVisible(), true);
  assert.equal(await page.locator('.app-layout__menu-button').isVisible(), true);

  await page.setViewportSize({ width: 390, height: 768 });
  await page.goto(`${base}/__dev/components`, { waitUntil: 'domcontentloaded' });
  await page.locator('#demo-time').waitFor();
  const scroller = page.locator('[data-app-scroll]');
  await scroller.evaluate((element) => { element.scrollTop = 420; });
  const initialScroll = await scroller.evaluate((element) => element.scrollTop);
  assert.ok(initialScroll > 0, 'inner page did not scroll');
  assert.equal(await page.evaluate(() => window.scrollY), 0, 'document scrolled instead of the inner page');
  await page.evaluate(() => {
    const nav = document.querySelector('.app-bottom-nav');
    const header = document.querySelector('.app-header');
    if (!nav || !header || nav.parentElement !== document.body) throw new Error('Navigation is not pinned outside the scroll container');
    const trace = { frames: [], stableMount: true, blank: [], done: false };
    window.__platformNavTrace = trace;
    const started = performance.now();
    const read = () => {
      const a = nav.getBoundingClientRect();
      const b = header.getBoundingClientRect();
      trace.frames.push([a.x, a.y, a.width, a.height, b.x, b.y, b.width, b.height]);
      const route = document.querySelector('.app-layout__route');
      if (!route || !route.childElementCount || route.getBoundingClientRect().height < 1 ||
          Number(getComputedStyle(route).opacity) < 0.99) trace.blank.push(trace.frames.length);
      trace.stableMount &&= nav === document.querySelector('.app-bottom-nav');
      if (performance.now() - started < 850) requestAnimationFrame(read);
      else trace.done = true;
    };
    read();
  });
  await page.locator('.app-bottom-nav a[href="/settings"]').click();
  await page.waitForURL(`${base}/settings`);
  await page.locator('.app-settings-page__directory').waitFor();
  await page.waitForFunction(() => window.__platformNavTrace.done);
  assert.equal(await scroller.evaluate((element) => element.scrollTop), 0, 'new route did not reset inner scroll');
  const trace = await page.evaluate(() => window.__platformNavTrace);
  assert.ok(trace.stableMount && trace.frames.length > 5);
  assert.deepEqual(trace.blank, [], 'A navigation click must not flash an empty page between routes');
  const firstFrame = trace.frames[0];
  assert.ok(trace.frames.every((frame) => frame.every((value, index) => Math.abs(value - firstFrame[index]) < 1)),
    'Navigation moved during the route transition');
  await scroller.evaluate((element, target) => {
    window.__platformScrollBackTrace = [];
    const started = performance.now();
    const record = () => {
      window.__platformScrollBackTrace.push(element.scrollTop);
      if (Math.abs(element.scrollTop - target) > 1 && performance.now() - started < 3000)
        requestAnimationFrame(record);
    };
    requestAnimationFrame(record);
  }, initialScroll);
  await page.goBack();
  await page.waitForURL(`${base}/__dev/components`);
  await page.waitForFunction((expected) => Math.abs(document.querySelector('[data-app-scroll]').scrollTop - expected) < 1, initialScroll);
  assert.ok(
    (await scroller.evaluate((element) => element.scrollTop)) === initialScroll,
    'Back did not restore the inner scroll position',
  );
  assert.ok(await page.evaluate(target =>
    window.__platformScrollBackTrace.some(top => top > 2 && top < target - 2), initialScroll,
  ), 'Back jumps instead of smoothly restoring the saved vertical position');

  await page.addStyleTag({ content: '.app-settings-page { min-block-size: 1500px; }' });
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-motion-scale', '3'));
  await page.locator('.app-bottom-nav a[href="/settings"]').click();
  await page.waitForFunction(() => {
    const viewport = document.querySelector('[data-app-scroll]');
    if (!viewport?.querySelector('[data-app-page-transition] .app-settings-page__directory'))
      return false;
    viewport.scrollTop = 320;
    return viewport.scrollTop === 320;
  });
  await page.locator('[data-app-page-transition]').waitFor({ state: 'detached' });
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  assert.equal(await scroller.evaluate(element => element.scrollTop), 320,
    'Finishing the page transition must preserve the first scroll on the incoming page');

  await verifyBarScrub();
  await verifyBottomPages();
  await verifySignInPresentation();
  await verifyOperatorShell();
  assert.deepEqual(errors, [], `page errors: ${errors.join('; ')}`);
  await verifyRouteMotion();
  await verifyWideCanvas();
  console.log('RESPONSIVE NAVIGATION CHECKS PASSED');
} finally {
  await context.close();
  await browser.close();
}
