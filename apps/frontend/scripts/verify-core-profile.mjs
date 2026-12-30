// UI contract/UX tests with explicit HTTP fixtures; no working account is changed.
import assert from 'node:assert/strict';
import { createHash, randomUUID } from 'node:crypto';
import { mkdirSync, writeFileSync } from 'node:fs';
import AxeBuilder from '@axe-core/playwright';
import { shellAction,
  launchBrowser,
  navigateClientSide,
  selectDropdown,
  stableScreenshot,
} from './e2e-support.mjs';
const base = process.env.BASE_URL ?? 'http://127.0.0.1:5173';
const artifacts = process.env.PLATFORM_VERIFY_OUTPUT ?? 'screenshots';
const browser = await launchBrowser();
const context = await browser.newContext({ viewport: { width: 1440, height: 1100 } });
await context.addInitScript(() => {
  localStorage.setItem('platform.locale', 'en');
  localStorage.setItem('platform.theme', 'dark');
});
const page = await context.newPage();
const errors = [];
const states = [];
const patches = [];
let identityReads = 0;
let settingsReads = 0;
page.on('pageerror', (error) => errors.push(error.message));
const defaults = {
  interface: { animations: true, transparency: true },
  notifications: { browser: true, sound: true, email: false },
  privacy: { show_online_status: false },
};
let effective = structuredClone(defaults);
const preferences = { locale: null, timezone: null };
const ownProfile = {
  person: {
    id: 'fixture-person', familyName: 'Person', givenName: 'Fixture', middleName: null,
    displayName: null, birthDate: '1990-04-03', jobTitle: 'Department lead',
  },
  avatarBase64: null,
};
let failSettings = false;
let failWithdraw = false;
const sha = (text) => createHash('sha256').update(text).digest('hex');
const definition = (code, withdrawable = true) => ({
  code,
  purpose_code: code,
  current_document_version: 'v1',
  current_document_sha256: sha('Editable document version 1'),
  withdrawable,
  representative_allowed: false,
  document: {
    title: code === 'updates' ? 'Optional product updates' : 'Required document',
    text: 'Editable document version 1',
  },
});
let definitions = [definition('updates'), definition('required', false)];
const consent = (code) => {
  const d = definitions.find((item) => item.code === code);
  return {
    id: randomUUID(),
    consent_code: code,
    purpose_code: code,
    document_version: d.current_document_version,
    document_sha256: d.current_document_sha256,
    locale: 'en-US',
    source: 'self_api',
    granted_at: '2026-11-03T00:00:00Z',
    withdrawn_at: null,
    current: true,
  };
};
let consents = [consent('required')];
const grants = [];
const notice = (index) => ({
  id: randomUUID(), source: 'administrator_update', purpose: 'fixture.purpose', basis: 'contract',
  collectedAt: `2026-11-0${index}T09:00:00Z`, version: `n${index}`,
  sha256: sha(`Fixture notice ${index}`), text: `Fixture notice ${index}\n\nSecond paragraph ${index}`,
});
let notices = [];
const acknowledged = [];
let failAcknowledge = false;
let authorities = [];
const childGrants = [];
await context.route('**/api/**', async (route) => {
  const request = route.request();
  const path = new URL(request.url()).pathname;
  if (!path.startsWith('/api/')) return route.continue();
  const respond = (status, body) =>
    route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
  let data = { items: [], pagination: { total: 0, limit: 25, offset: 0 } };
  if (path === '/api/auth/login')
    data = {
      status: 'authenticated',
      accessToken: 'fixture',
      refreshToken: 'fixture-refresh',
      sessionId: 'fixture-session',
      accessExpiresAt: '2099-01-01T00:00:00Z',
      sessionExpiresAt: '2099-01-01T00:00:00Z',
    };
  else if (path === '/api/auth/logout') return route.fulfill({ status: 204 });
  else if (path === '/api/auth/providers') data = { items: [] };
  else if (path === '/api/auth/me') {
    identityReads += 1;
    data = {
      account: { id: 'fixture-account', personId: 'fixture-person' },
      roles: [],
      permissions: [],
      ...preferences,
      sessionId: 'fixture-session',
    };
  } else if (path === '/api/auth/me/profile') {
    if (request.method() === 'PATCH') {
      const { avatarBase64, ...person } = request.postDataJSON();
      assert.equal('jobTitle' in person, false);
      assert.equal('id' in person, false);
      Object.assign(ownProfile.person, person);
      if (avatarBase64 !== undefined) ownProfile.avatarBase64 = avatarBase64;
    }
    data = ownProfile;
  } else if (path === '/api/auth/me/preferences') {
    const body = request.postDataJSON();
    patches.push({ path, body });
    Object.assign(preferences, body);
    data = preferences;
  } else if (path === '/api/auth/me/settings') {
    if (request.method() === 'GET') settingsReads += 1;
    if (request.method() === 'PATCH') {
      if (failSettings)
        return respond(503, { status: 'error', error: { code: 'http.unavailable' } });
      const body = request.postDataJSON();
      patches.push({ path, body });
      for (const group of Object.keys(body))
        for (const [key, value] of Object.entries(body[group]))
          effective[group][key] = value === null ? defaults[group][key] : value;
    }
    data = { schema_version: 2, settings: effective };
  } else if (path === '/api/auth/me/privacy/collection-notices') data = { items: notices };
  else if (path.startsWith('/api/auth/me/privacy/collection-notices/')) {
    if (failAcknowledge) return respond(503, { status: 'error', error: { code: 'http.unavailable' } });
    const item = notices.find(({ id }) => path.endsWith(`/${id}/acknowledge`));
    assert.deepEqual(request.postDataJSON(), { version: item.version, sha256: item.sha256 });
    acknowledged.push(item.id);
    notices = notices.filter(({ id }) => id !== item.id);
    data = { acknowledged: true };
  } else if (path === '/api/auth/me/privacy/representations') data = { items: authorities };
  else if (path.startsWith('/api/auth/me/privacy/representations/')) {
    assert.equal(new URL(request.url()).searchParams.get('purpose'), 'child-consent');
    childGrants.push({ path, method: request.method(), body: request.postDataJSON() });
    data = consent(decodeURIComponent(path.split('/').at(-1)));
  } else if (path === '/api/auth/me/consents') data = { definitions, consents };
  else if (path.startsWith('/api/auth/me/consents/') || path.startsWith('/api/v2/auth/me/consents/')) {
    const code = decodeURIComponent(path.split('/').at(-1));
    const d = definitions.find((item) => item.code === code);
    if (request.method() === 'POST') {
      const body = request.postDataJSON();
      assert.ok(d?.document, 'Only published consent documents may be submitted');
      grants.push({ code, ...body });
      if (
        body.document_version !== d.current_document_version ||
        body.document_sha256 !== d.current_document_sha256
      )
        return respond(409, { status: 'error', error: { code: 'http.conflict' } });
      data = consent(code);
      consents = consents.filter((item) => item.consent_code !== code).concat(data);
    } else {
      if (failWithdraw)
        return respond(503, { status: 'error', error: { code: 'http.unavailable' } });
      assert.equal(d.withdrawable, true);
      const row = consents.find((item) => item.consent_code === code);
      row.current = false;
      row.withdrawn_at = '2026-11-03T00:05:00Z';
      data = null;
    }
  }
  return respond(200, { status: 'success', data });
});
mkdirSync(artifacts, { recursive: true });
async function inspect(label) {
  assert.equal(
    await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1),
    false,
    label + ' overflow',
  );
  const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze();
  assert.deepEqual(
    axe.violations.map((v) => ({ id: v.id, targets: v.nodes.map((n) => n.target) })),
    [],
    label + ' axe',
  );
  states.push(label);
}
async function login() {
  await page.goto(base + '/admin/login?redirect=/admin/profile');
  await page.locator('#admin-identifier').fill('scaffold@example.test');
  await page.locator('#admin-password').fill('Synthetic-scaffold-password');
  await page.locator('form button[type=submit]').click();
  await page.waitForURL((url) => url.pathname === '/admin/profile');
  await page.locator('#core-profile-givenName').waitFor();
  const controlHeights = await page.locator('.core-personal__fields .app-input__control').evaluateAll(
    (controls) => controls.map((control) => control.getBoundingClientRect().height),
  );
  assert.equal(controlHeights.length, 6);
  assert.ok(Math.max(...controlHeights) - Math.min(...controlHeights) < 1, `Personal fields differ in height: ${controlHeights}`);
}

async function inspectAdminDrawer() {
  const sidebar = page.locator('.app-workspace-sidebar');
  const desktopLinks = await sidebar.locator('.app-workspace-sidebar__nav a').evaluateAll((links) =>
    links.map((link) => link.getAttribute('href')),
  );
  assert.ok(desktopLinks.includes('/settings'));
  assert.ok(!desktopLinks.includes('/admin') && !desktopLinks.includes('/admin/accounts'));
  const toggle = sidebar.getByRole('button', { name: 'Collapse sidebar', exact: true });
  await page.locator('header [data-shell-profile]').click();
  const preferences = page.locator('[role="menu"] [data-menu-id="interface"]');
  await preferences.waitFor();
  const profileSpacing = await page.locator('.app-menu__heading').evaluate(heading => {
    const first = heading.parentElement.querySelector('[data-menu-id]');
    return first.getBoundingClientRect().top - heading.getBoundingClientRect().bottom;
  });
  assert.ok(profileSpacing > 0, 'Profile heading and first menu item must be separated');
  const appearance = await preferences.getAttribute('href');
  assert.equal(appearance, '/settings/appearance');
  await page.keyboard.press('Escape');
  await preferences.waitFor({ state: 'hidden' });
  await page.setViewportSize({ width: 320, height: 800 });
  const skip = page.locator('a[href="#admin-main"]');
  await skip.focus();
  await skip.press('Enter');
  await page.waitForFunction(() => document.activeElement?.id === 'admin-main');
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1), false);
  assert.ok(await page.locator('header [data-shell-profile]').isVisible());
  const trigger = page.locator('.app-layout__menu-button');
  const drawer = page.getByRole('dialog', { name: 'Menu', exact: true });
  await trigger.click();
  const mobilePreferences = drawer.locator('.mobile-menu__preferences a');
  assert.equal(
    await mobilePreferences.getAttribute('href'),
    appearance,
    'On the profile page, the mobile menu and avatar must open the same settings',
  );
  await drawer.locator('nav a[href="/settings"]').click();
  await page.waitForURL((url) => url.pathname === '/settings');
  await drawer.waitFor({ state: 'hidden' });
  await page.setViewportSize({ width: 1440, height: 1100 });
  // Profile links live under the avatar. Settings is a shared destination on both menus.
  const desktopCurrent = sidebar.locator('a[href="/settings"]');
  await desktopCurrent.waitFor();
  assert.equal(await desktopCurrent.getAttribute('aria-current'), 'page');
  const marker = sidebar.locator('.app-nav-rail__marker');
  assert.ok(await marker.isVisible());
  const defaultMarker = await marker.getAttribute('style');
  await page.locator('.app-layout__section-title').click();
  assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
  assert.equal(await marker.getAttribute('style'), defaultMarker);
  await toggle.click();
  assert.equal(await sidebar.getByRole('button', { name: 'Expand sidebar', exact: true }).getAttribute('aria-expanded'), 'false');
  await page.setViewportSize({ width: 393, height: 852 });
  const close = drawer.getByRole('button', { name: 'Close', exact: true });
  const current = drawer.locator('nav a[href="/settings"]');
  const first = drawer.locator('.mobile-menu nav a').first();

  await trigger.waitFor({ state: 'visible' });
  await trigger.press('Enter');
  await drawer.waitFor();
  assert.deepEqual(await drawer.locator('.mobile-menu__content > nav a, .mobile-menu__section nav a, .mobile-menu__preferences a').evaluateAll((links) =>
    links.map((link) => link.getAttribute('href')).sort(),
  ), [...desktopLinks, appearance].sort(), 'the mobile menu matches the desktop rail and profile preferences');
  assert.ok(await mobilePreferences.isVisible());
  assert.equal(await mobilePreferences.getAttribute('href'), appearance);
  await page.waitForFunction(() => document.querySelector('.app-header').getBoundingClientRect().bottom >= innerHeight - 1);
  assert.ok((await close.boundingBox()).y < 100, 'the same close control stays at the top');
  assert.equal(
    await first.evaluate((node) => node === document.activeElement),
    true,
    'focus enters the admin drawer',
  );
  assert.equal(await trigger.getAttribute('aria-expanded'), 'true');
  assert.equal(await current.getAttribute('aria-current'), 'page');
  await page.keyboard.press('Shift+Tab');
  assert.equal(
    await close.evaluate((node) => node === document.activeElement),
    true,
    'reverse Tab wraps inside the drawer',
  );
  await page.keyboard.press('Tab');
  assert.equal(
    await first.evaluate((node) => node === document.activeElement),
    true,
    'Tab wraps inside the drawer',
  );
  await page.keyboard.press('Escape');
  await drawer.waitFor({ state: 'hidden' });
  assert.equal(await trigger.getAttribute('aria-expanded'), 'false');
  assert.equal(
    await trigger.evaluate((node) => node === document.activeElement),
    true,
    'Escape returns focus to the trigger',
  );

  await trigger.click();
  await current.click();
  await drawer.waitFor({ state: 'hidden' });
  await page.waitForURL((url) => url.pathname === '/settings');

  const previousOverflow = await page.evaluate(() => document.body.style.overflow);
  await trigger.click();
  await drawer.waitFor();
  await page.setViewportSize({ width: 1440, height: 1100 });
  await page.waitForFunction(
    (expected) => document.body.style.overflow === expected,
    previousOverflow,
  );
  await drawer.waitFor({ state: 'detached', timeout: 2_000 });
  assert.equal(await drawer.count(), 0, 'desktop removes the mobile drawer and releases scroll');
  await shellAction(page, 'profile');
  await page.waitForURL((url) => url.pathname === '/admin/profile');
  await page.locator('#core-profile-givenName').waitFor();
  states.push(
    'Mobile Core drawer traps Tab, marks the active link, restores focus, closes on current link and releases scroll on desktop',
  );
}

try {
  await login();
  await page.locator('.core-profile-layout a[href="/admin/profile/consents"]').click();
  await page.waitForURL((url) => url.pathname === '/admin/profile/consents');
  await page.locator('.app-layout__page--transitioning').waitFor({ state: 'detached' });
  const profileLink = page.locator('header [data-shell-profile]');
  await profileLink.waitFor();
  assert.equal((await profileLink.innerText()).trim(), '', 'The profile link displays an avatar');
  assert.match(await profileLink.getAttribute('aria-label'), /Fixture Person/);
  await profileLink.press('Enter');
  const addAccount = page.locator('[role="menu"] [data-menu-id="add-account"]');
  await addAccount.waitFor();
  assert.equal(await addAccount.getAttribute('target'), '_blank');
  assert.match(await addAccount.getAttribute('rel'), /noopener/);
  assert.match(await addAccount.getAttribute('href'), /login/);
  await page.keyboard.press('Escape');
  await addAccount.waitFor({ state: 'hidden' });
  await page.waitForFunction(() => document.activeElement?.hasAttribute('data-shell-profile'));
  await shellAction(page, 'switch-account', 'Switch account');
  await page.getByRole('dialog').waitFor();
  await page.keyboard.press('Escape');
  await page.getByRole('dialog').waitFor({ state: 'hidden' });
  await profileLink.press('Enter');
  await page.locator('[role="menu"] a[href="/admin/profile"]').click();
  await page.waitForURL((url) => url.pathname === '/admin/profile');
  await page.locator('#core-profile-givenName').waitFor();
  await page.locator('#core-profile-givenName').fill('Updated');
  await page.locator('#core-profile-birthDate').fill('1991-04-05');
  assert.equal(await page.locator('#core-profile-job-title').getAttribute('readonly'), '');
  const png = await page.evaluate(() => {
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 32;
    const drawing = canvas.getContext('2d');
    drawing.fillStyle = '#513A2A';
    drawing.fillRect(0, 0, 32, 32);
    return canvas.toDataURL().split(',')[1];
  });
  await page.locator('.core-personal__form input[type=file]').setInputFiles({
    name: 'portrait.png', mimeType: 'image/png', buffer: Buffer.from(png, 'base64'),
  });
  await page.locator('.core-personal__avatar .app-avatar img').waitFor();
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await profileLink.locator('img').waitFor();
  assert.equal(ownProfile.person.givenName, 'Updated');
  assert.equal(ownProfile.person.birthDate, '1991-04-05');
  assert.match(ownProfile.avatarBase64, /^\/9j\//);
  assert.equal(ownProfile.person.jobTitle, 'Department lead');
  await page.getByRole('button', { name: 'Remove avatar' }).click();
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await profileLink.locator('img').waitFor({ state: 'detached' });
  assert.equal(ownProfile.avatarBase64, null);
  states.push('Header avatar, upload and removal, personal fields and protected job title');
  await page.locator('#core-profile-givenName').fill('Unsaved');
  const consentsLink = page.locator('.core-profile-layout a[href="/admin/profile/consents"]');
  await consentsLink.click();
  const discardDialog = page.getByRole('dialog');
  await discardDialog.getByRole('button', { name: 'Keep editing' }).click();
  assert.equal(await page.locator('#core-profile-givenName').inputValue(), 'Unsaved');
  await consentsLink.click();
  await discardDialog.getByRole('button', { name: 'Discard changes' }).click();
  await page.waitForURL((url) => url.pathname === '/admin/profile/consents');
  await shellAction(page, 'profile');
  await page.locator('#core-profile-givenName').waitFor();
  assert.equal(await page.locator('#core-profile-givenName').inputValue(), 'Updated');
  states.push('Personal profile protects unsaved edits on navigation');
  await inspectAdminDrawer();
  const readsBeforePreferences = identityReads;
  const settingsBeforePreferences = settingsReads;
  await page.locator('.core-profile-layout a[href="/admin/profile/preferences"]').click();
  await page.locator('#core-profile-email').waitFor();
  await inspect('account settings loaded without platform administration permissions');
  await page.locator('#core-profile-email').check();
  await consentsLink.click();
  await discardDialog.getByRole('button', { name: 'Keep editing' }).click();
  assert.equal(await page.locator('#core-profile-email').isChecked(), true);
  await consentsLink.click();
  await discardDialog.getByRole('button', { name: 'Discard changes' }).click();
  await page.waitForURL((url) => url.pathname === '/admin/profile/consents');
  await page.locator('.core-profile-layout a[href="/admin/profile/preferences"]').click();
  await page.locator('#core-profile-email').waitFor();
  assert.equal(await page.locator('#core-profile-email').isChecked(), false);
  assert.equal(identityReads, readsBeforePreferences, 'Preferences reuse the authenticated identity');
  assert.equal(settingsReads, settingsBeforePreferences, 'Preferences reuse the account settings loaded by the shell');
  states.push('Account settings protect unsaved edits on navigation');
  const browserAppearance = await page.evaluate(() =>
    localStorage.getItem('platform.appearance.v1'),
  );
  const languageForm = page.locator('form').filter({ has: page.locator('#core-profile-locale') });
  await selectDropdown(page, 'core-profile-timezone', 'UTC');
  await languageForm.getByRole('button', { name: 'Discard changes', exact: true }).click();
  await languageForm.locator('#core-profile-timezone').getByText('Use service default').waitFor();
  assert.equal(patches.filter(({ path }) => path.endsWith('/preferences')).length, 0);
  await selectDropdown(page, 'core-profile-locale', 'ru-RU');
  await selectDropdown(page, 'core-profile-timezone', 'Asia/Yekaterinburg');
  await languageForm.getByRole('button', { name: 'Save', exact: true }).click();
  await page.getByText('Changes saved.', { exact: true }).waitFor();
  assert.deepEqual(preferences, { locale: 'ru-RU', timezone: 'Asia/Yekaterinburg' });
  assert.equal(await page.evaluate(() => document.documentElement.lang), 'en');
  await selectDropdown(page, 'core-profile-locale', 'default');
  await languageForm.getByRole('button', { name: 'Save', exact: true }).click();
  await languageForm.getByRole('status').filter({ hasText: 'Changes saved.' }).waitFor();
  assert.deepEqual(patches.filter(({ path }) => path.endsWith('/preferences')).at(-1).body, {
    locale: null,
  });
  states.push('Language form reuses the authenticated read, discards locally, and saves only changed account fields');
  await page.locator('#core-profile-email').check();
  await page.getByRole('button', { name: 'Save settings', exact: true }).click();
  await page
    .locator('.core-preferences__settings')
    .getByText('Changes saved.', { exact: true })
    .waitFor();
  assert.deepEqual(patches.filter((item) => item.path.endsWith('/settings')).at(-1).body, {
    notifications: { email: true },
  });
  failSettings = true;
  await page.locator('#core-profile-sound').uncheck();
  await page.getByRole('button', { name: 'Save settings', exact: true }).click();
  await page.locator('.core-preferences__settings [role=alert]').waitFor();
  assert.equal(await page.locator('#core-profile-sound').isChecked(), false);
  assert.equal(effective.notifications.sound, true);
  failSettings = false;
  await page.getByRole('button', { name: 'Save settings', exact: true }).click();
  await page.locator('.core-preferences__settings [role=alert]').waitFor({ state: 'hidden' });
  await page.locator('#core-profile-animations').uncheck();
  await page.locator('#core-profile-transparency').uncheck();
  await page.getByRole('button', { name: 'Save settings', exact: true }).click();
  await page.waitForFunction(
    () =>
      document.documentElement.dataset.motion === 'reduced' &&
      document.documentElement.dataset.transparency === 'opaque',
  );
  assert.equal(
    await page.evaluate(() => localStorage.getItem('platform.appearance.v1')),
    browserAppearance,
  );
  states.push(
    'sparse saves; failed save preserves edits; account motion/transparency apply without writing browser preferences',
  );
  await page.getByRole('button', { name: 'Restore defaults', exact: true }).click();
  await page
    .getByRole('dialog')
    .getByRole('button', { name: 'Restore defaults', exact: true })
    .click();
  await page.getByText('Default preferences restored.', { exact: true }).waitFor();
  assert.deepEqual(effective, defaults);
  assert.equal(preferences.timezone, 'Asia/Yekaterinburg');
  for (const width of [320, 393, 768, 1440]) {
    await page.setViewportSize({ width, height: 1100 });
    await inspect('preferences EN dark width ' + width);
  }
  await stableScreenshot(page, `${artifacts}/core-profile-preferences-desktop.png`);
  await navigateClientSide(page, '/admin/profile/consents');
  await page.getByText('Optional product updates', { exact: true }).waitFor();
  const card = page.locator('.core-consents__grid .app-card').first();
  await card.getByRole('button', { name: 'Read document', exact: true }).click();
  const review = page.getByRole('dialog', { name: 'Optional product updates', exact: true });
  assert.equal(await review.locator('.core-consents__document').textContent(), definitions[0].document.text);
  assert.equal(
    await page.getByRole('button', { name: 'Give consent', exact: true }).isDisabled(),
    true,
  );
  await page.locator('#core-consent-accepted').check();
  definitions[0] = {
    ...definitions[0],
    current_document_version: 'v2',
    current_document_sha256: sha('Editable document version 2'),
    document: { title: 'Optional product updates', text: 'Editable document version 2' },
  };
  await page.getByRole('button', { name: 'Give consent', exact: true }).click();
  await page
    .getByText('The document changed. Read the current version and confirm your choice again.', {
      exact: true,
    })
    .waitFor();
  assert.equal(consents.length, 1);
  await card.getByRole('button', { name: 'Read document', exact: true }).click();
  assert.equal(await review.locator('.core-consents__document').textContent(), definitions[0].document.text);
  assert.equal(await page.locator('#core-consent-accepted').isChecked(), false);
  await page.locator('#core-consent-accepted').check();
  await page.getByRole('button', { name: 'Give consent', exact: true }).click();
  await page.getByText('Consent recorded.', { exact: true }).waitFor();
  assert.equal(consents.find((item) => item.consent_code === 'updates').document_version, 'v2');
  assert.deepEqual(grants.map((item) => item.document_version), ['v1', 'v2']);
  assert.equal(
    await page
      .locator('.core-consents__grid .app-card')
      .nth(1)
      .getByRole('button', { name: 'Withdraw consent', exact: true })
      .count(),
    0,
  );
  await card.getByRole('button', { name: 'Withdraw consent', exact: true }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click();
  assert.equal(consents.find((item) => item.consent_code === 'updates').current, true);
  await card.getByRole('button', { name: 'Withdraw consent', exact: true }).click();
  failWithdraw = true;
  await page
    .getByRole('dialog')
    .getByRole('button', { name: 'Withdraw consent', exact: true })
    .click();
  await page.getByRole('dialog').getByRole('alert').waitFor();
  failWithdraw = false;
  await page
    .getByRole('dialog')
    .getByRole('button', { name: 'Withdraw consent', exact: true })
    .click();
  await page.getByText('Consent withdrawn.', { exact: true }).waitFor();
  await inspect(
    'consent review/version conflict/review again/grant/withdraw retry and protected definition',
  );
  await page.setViewportSize({ width: 1440, height: 1100 });
  await shellAction(page, 'theme', 'Light theme');
  await shellAction(page, 'locale');
  await page.getByText('Согласие отозвано.', { exact: true }).waitFor();
  assert.equal(await page.getByText('Consent withdrawn.', { exact: true }).count(), 0);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '1.4'));
  for (const width of [320, 393, 1440]) {
    await page.setViewportSize({ width, height: 1100 });
    await inspect('consents RU light 140% reduced motion width ' + width);
  }
  await stableScreenshot(page, `${artifacts}/core-profile-consents-desktop-ru.png`);
  await navigateClientSide(page, '/admin/profile');
  await page.locator('#core-profile-givenName').waitFor();
  for (const width of [320, 1440]) {
    await page.setViewportSize({ width, height: 1100 });
    await inspect('personal profile RU light 140% reduced motion width ' + width);
  }
  const reopenConsents = async () => {
    await navigateClientSide(page, '/admin/profile/preferences');
    await page.locator('#core-profile-email').waitFor();
    await navigateClientSide(page, '/admin/profile/consents');
  };
  notices = [notice(1), notice(2)];
  authorities = [{
    id: randomUUID(), subjectPersonId: randomUUID(), subjectName: 'Имя Ребёнка', validUntil: null,
    scopes: ['privacy.consent.grant'],
  }];
  definitions[0] = { ...definitions[0], representative_allowed: true };
  await reopenConsents();
  const section = page.locator('.app-settings-section').filter({ has: page.getByRole('heading', { name: 'Сбор данных', exact: true }) });
  const acknowledge = section.getByRole('button', { name: 'Подтверждаю', exact: true });
  await acknowledge.nth(1).waitFor();
  const text = section.locator('.app-multiline').first();
  assert.equal(await text.textContent(), notices[0].text);
  assert.ok(await text.evaluate((el) => {
    const line = Number.parseFloat(getComputedStyle(el).lineHeight);
    return el.getBoundingClientRect().height >= line * 2.9;
  }), 'Paragraphs of the approved notice must stay separate');
  for (const width of [320, 1440]) {
    await page.setViewportSize({ width, height: 1100 });
    await inspect('collection notices and child selector RU light 140% reduced motion width ' + width);
  }
  await page.setViewportSize({ width: 320, height: 1100 });
  await stableScreenshot(page, `${artifacts}/core-profile-notices-mobile.png`);
  failAcknowledge = true;
  await acknowledge.first().focus();
  await page.keyboard.press('Enter');
  await section.getByRole('alert').waitFor();
  assert.deepEqual(acknowledged, [], 'A failed acknowledgement must keep the notice');
  failAcknowledge = false;
  const [first, second] = notices;
  await reopenConsents();
  const version = (notice) => section.getByRole('heading', { name: `Версия ${notice.version}`, exact: true });
  await version(first).waitFor();
  await version(second).waitFor();
  await acknowledge.first().focus();
  await page.keyboard.press('Enter');
  await version(first).waitFor({ state: 'detached' });
  await version(second).waitFor();
  await acknowledge.focus();
  await page.keyboard.press('Space');
  await section.waitFor({ state: 'detached' });
  assert.deepEqual(acknowledged, [first.id, second.id]);
  states.push('collection notices: failure keeps the record, keyboard acknowledges the displayed version');
  await selectDropdown(page, 'core-consent-subject', authorities[0].id);
  const childCard = page.locator('.core-consents__grid .app-card');
  assert.equal(await childCard.count(), 1, 'Only documents approved for representatives are offered');
  await childCard.getByRole('button', { name: 'Прочитать документ', exact: true }).click();
  const childReview = page.getByRole('dialog', { name: 'Optional product updates', exact: true });
  await childReview.getByText('Имя Ребёнка').waitFor();
  await inspect('child consent review RU light 140% width 320');
  await page.locator('#core-consent-accepted').check();
  await childReview.getByRole('button', { name: 'Дать согласие', exact: true }).click();
  await childReview.waitFor({ state: 'hidden' });
  assert.deepEqual(childGrants.map(({ method, body }) => ({ method, version: body.document_version })), [{ method: 'POST', version: 'v2' }]);
  assert.ok(childGrants[0].path.startsWith(`/api/auth/me/privacy/representations/${authorities[0].id}/consents/`));
  assert.equal(grants.length, 2, 'Consent for a child must not touch own consents');
  states.push('child consent uses the verified authority and the displayed document');
  authorities = [];
  definitions[0] = { ...definitions[0], representative_allowed: false };
  definitions.push({ ...definition('unavailable'), document: null });
  consents.push(consent('unavailable'));
  await reopenConsents();
  await page.setViewportSize({ width: 393, height: 1100 });
  const consentCards = page.locator('.core-consents__grid .app-card');
  const required = consentCards.filter({ has: page.getByText('Required document', { exact: true }) });
  await required.getByRole('button', { name: 'Прочитать документ', exact: true }).click();
  const activeReview = page.getByRole('dialog', { name: 'Required document', exact: true });
  assert.equal(await activeReview.locator('.core-consents__document').textContent(), definitions[1].document.text);
  assert.equal(await page.getByRole('button', { name: 'Дать согласие', exact: true }).count(), 0);
  await inspect('published document remains readable after consent without another grant');
  await stableScreenshot(page, `${artifacts}/core-profile-consent-mobile.png`);
  await activeReview.getByRole('button', { name: 'Закрыть документ', exact: true }).click();
  await activeReview.waitFor({ state: 'hidden' });
  const unavailable = consentCards.filter({ has: page.getByText('unavailable', { exact: true }) });
  await unavailable.getByText('Текст документа недоступен. Дать согласие сейчас нельзя.', { exact: true }).waitFor();
  assert.deepEqual(await unavailable.getByRole('button').allTextContents().then((items) => items.map((text) => text.trim())), ['Отозвать согласие']);
  await unavailable.getByRole('button', { name: 'Отозвать согласие', exact: true }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Отозвать согласие', exact: true }).click();
  await page.getByText('Согласие отозвано.', { exact: true }).waitFor();
  assert.ok(consents.find((item) => item.consent_code === 'unavailable').withdrawn_at);
  await unavailable.getByRole('button').waitFor({ state: 'detached' });
  await inspect('missing document blocks review and grant while preserving permitted withdrawal');
  definitions = [];
  consents = consents.map((item) => ({ ...item, current: false }));
  await reopenConsents();
  const history = page.locator('.core-consents li');
  await history.first().waitFor();
  assert.equal(await history.count(), consents.length);
  for (const item of consents) await history.getByText(item.consent_code, { exact: true }).waitFor();
  assert.equal(await page.locator('.core-consents button, .core-consents .app-empty').count(), 0);
  await inspect('retired consent definitions retain all returned history');
  consents = [];
  await reopenConsents();
  await page.locator('.core-consents .app-empty').getByText('Документов для согласия пока нет.', { exact: true }).waitFor();
  assert.equal(await page.locator('.core-consents button, .core-consents .app-card').count(), 0);
  assert.equal(grants.length, 2);
  await inspect('empty consent registry and history render the shared empty state');
  await navigateClientSide(page, '/settings/developer');
  await page.waitForURL((url) => url.pathname === '/admin/accounts');
  await page.getByRole('alert').getByText('Нет прав на этот раздел.', { exact: true }).waitFor();
  assert.equal(await page.getByRole('table').count(), 0);
  states.push('Developer settings respects the Core Accounts read permission');
  await page.locator('.app-layout__menu-button').click();
  await page
    .getByRole('dialog', { name: 'Меню', exact: true })
    .getByRole('button', { name: 'Выйти', exact: true })
    .click();
  await page.waitForURL((url) => url.pathname === '/admin/login');
  assert.equal(await page.locator('.core-preferences').count(), 0);
  assert.deepEqual(errors, []);
  writeFileSync(
    `${artifacts}/core-profile-ui-results.json`,
    JSON.stringify({ passed: true, fixtureOnly: true, states }, null, 2),
  );
  console.log(JSON.stringify({ passed: true, fixtureOnly: true, states }));
} catch (error) {
  await stableScreenshot(page, `${artifacts}/core-profile-failure.png`);
  throw error;
} finally {
  await context.close();
  await browser.close();
}
