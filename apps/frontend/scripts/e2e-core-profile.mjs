// Real Core/PG/Redis profile lifecycle; every mutation requires proof from API and frontend proxy.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { request as playwrightRequest } from 'playwright';
import { evaluateCoreMutationGate } from './core-e2e-guard.mjs';
import { shellAction,
  launchBrowser,
  navigateClientSide,
  selectDropdown,
  stableScreenshot,
} from './e2e-support.mjs';
const env = process.env;
if (process.argv.includes('--check-guard')) {
  const gate = await evaluateCoreMutationGate(env);
  assert.equal(gate.allowed, false);
  console.log('Core profile mutations refuse without disposable runtime proof.');
  process.exit(0);
}
const proof = await playwrightRequest.newContext({ ignoreHTTPSErrors: true });
let gate;
try {
  gate = await evaluateCoreMutationGate(env, async (url) => {
    const response = await proof.get(url);
    return { status: response.status(), json: () => response.json() };
  });
} finally {
  await proof.dispose();
}
assert.equal(gate.allowed, true, gate.reasons.join('; '));
function fixture(command, email) {
  assert.ok(env.CORE_TEST_CONTAINER);
  try {
    return JSON.parse(
      execFileSync(
        'docker',
        [
          'exec',
          env.CORE_TEST_CONTAINER,
          'php',
          'tests/e2e/core-auth-fixture.php',
          command,
          ...(email ? [email] : []),
        ],
        { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] },
      ),
    );
  } catch {
    throw new Error('Disposable fixture failed; private output suppressed.');
  }
}
const actor = fixture('seed').accounts.reset;
const browser = await launchBrowser();
const context = await browser.newContext({
  ignoreHTTPSErrors: true,
  viewport: { width: 1440, height: 1100 },
});
await context.addInitScript(() => {
  localStorage.setItem('platform.locale', 'en');
  localStorage.setItem('platform.theme', 'dark');
  localStorage.setItem('platform.appearance.v1', JSON.stringify({ animations: true }));
});
const page = await context.newPage();
const errors = [];
const states = [];
let access;
page.on('pageerror', (error) => errors.push(error.message));
page.on('response', async (response) => {
  if (/\/api\/auth\/(login|refresh)$/.test(new URL(response.url()).pathname) && response.ok()) {
    const result = await response.json().catch(() => null);
    if (result?.data?.accessToken) access = result.data.accessToken;
  }
});
async function api(path, method = 'GET', data, status = 200) {
  assert.ok(access, 'Core login must establish an access token before a direct API check');
  let response;
  try {
    response = await context.request.fetch(env.CORE_API_URL + '/api' + path, {
      method,
      headers: { Authorization: `Bearer ${access}` },
      data,
      timeout: 10000,
    });
  } catch {
    throw new Error('Isolated profile API unavailable; private output suppressed.');
  }
  assert.equal(response.status(), status, path + ': unexpected HTTP status');
  return (await response.json()).data;
}
const personalPath = '/admin/profile';
const preferencesPath = '/admin/profile/preferences';
async function login(path) {
  await page.goto(env.APP_URL + '/admin/login?redirect=' + encodeURIComponent(path));
  await page.locator('#admin-identifier').fill(actor.email);
  try {
    await page.locator('#admin-password').fill(actor.password);
  } catch {
    throw new Error('Could not enter the synthetic password; private output suppressed.');
  }
  await page.locator('form button[type=submit]').click();
  await page.waitForURL((url) => url.pathname === path);
}
async function preferencesPage() {
  await navigateClientSide(page, preferencesPath);
  await page.locator('#core-profile-email').waitFor();
}
async function verifyPersonalProfile() {
  await login(personalPath);
  const name = page.locator('#core-profile-givenName');
  await name.waitFor();
  const original = await api('/auth/me/profile');
  assert.equal(await name.inputValue(), original.person.givenName);
  assert.equal(
    (await page.locator('#core-profile-job-title').getAttribute('readonly')) !== null,
    true,
  );

  await name.fill('Synthetic given name');
  await page.locator('#core-profile-displayName').fill('Synthetic display name');
  await page.locator('#core-profile-birthDate').fill('1992-04-05');
  const png = await page.evaluate(() => {
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 32;
    const context = canvas.getContext('2d');
    context.fillStyle = '#513A2A';
    context.fillRect(0, 0, 32, 32);
    return canvas.toDataURL().split(',')[1];
  });
  await page.locator('.core-personal__form input[type=file]').setInputFiles({
    name: 'synthetic-profile.png',
    mimeType: 'image/png',
    buffer: Buffer.from(png, 'base64'),
  });
  await page.locator('.core-personal__avatar .app-avatar img').waitFor();
  const saved = page.waitForResponse(
    (response) =>
      new URL(response.url()).pathname === '/api/auth/me/profile' &&
      response.request().method() === 'PATCH',
  );
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  assert.equal((await saved).status(), 200);
  await page.getByText('Changes saved.', { exact: true }).waitFor();

  await page.reload();
  await name.waitFor();
  assert.equal(await name.inputValue(), 'Synthetic given name');
  assert.equal(
    await page.locator('#core-profile-displayName').inputValue(),
    'Synthetic display name',
  );
  assert.equal(await page.locator('#core-profile-birthDate').inputValue(), '04/05/1992');
  const reloaded = await api('/auth/me/profile');
  assert.equal(reloaded.person.birthDate, '1992-04-05');
  assert.match(reloaded.avatarBase64, /^\/9j\//);

  await api('/auth/me/profile', 'PATCH', { jobTitle: 'Restricted field' }, 422);
  assert.equal((await api('/auth/me/profile')).person.jobTitle, original.person.jobTitle);
  await api('/core/accounts', 'GET', undefined, 403);
  await navigateClientSide(page, '/settings/developer');
  await page.waitForURL((url) => url.pathname === '/admin/accounts');
  await page.getByRole('alert').getByText('Access denied', { exact: true }).waitFor();
  states.push(
    'personal data and avatar saved through UI, reload restored the Core session and profile, protected job title and account directory denied',
  );
}
mkdirSync('screenshots', { recursive: true });
try {
  await verifyPersonalProfile();
  await preferencesPage();
  await selectDropdown(page, 'core-profile-locale', 'ru-RU');
  await selectDropdown(page, 'core-profile-timezone', 'Asia/Yekaterinburg');
  const languageForm = page.locator('form').filter({ has: page.locator('#core-profile-locale') });
  await languageForm.getByRole('button', { name: 'Save', exact: true }).click();
  await page.getByText('Changes saved.', { exact: true }).waitFor();
  await page.locator('#core-profile-email').check();
  await page.locator('#core-profile-animations').uncheck();
  await page.locator('#core-profile-transparency').uncheck();
  await page.getByRole('button', { name: 'Save settings', exact: true }).click();
  await page.waitForFunction(
    () =>
      document.documentElement.dataset.motion === 'reduced' &&
      document.documentElement.dataset.transparency === 'opaque',
  );
  const persisted = fixture('profile-state', actor.email);
  assert.deepEqual(persisted.preferences, { locale: 'ru-RU', timezone: 'Asia/Yekaterinburg' });
  assert.equal(JSON.parse(persisted.settings.settings).notifications.email, true);
  assert.equal(persisted.settings.schema_version, 2);
  states.push(
    'preferences and sparse schema-v2 settings saved through UI and verified in PostgreSQL',
  );
  await navigateClientSide(page, '/settings/appearance');
  await page.locator('.appearance-view').waitFor();
  assert.equal(await page.locator('#appearance-animations').isChecked(), true);
  assert.equal(await page.evaluate(() => document.documentElement.dataset.motion), 'reduced');
  assert.equal(await page.evaluate(() => document.documentElement.dataset.transparency), 'opaque');
  await preferencesPage();
  assert.equal(await page.locator('#core-profile-email').isChecked(), true);
  assert.equal(await page.evaluate(() => document.documentElement.dataset.motion), 'reduced');
  await shellAction(page, 'logout', 'Sign out');
  await page.waitForURL((url) => url.pathname === '/admin/login');
  await page.waitForFunction(
    () =>
      document.documentElement.dataset.motion === 'full' &&
      !document.documentElement.dataset.transparency,
  );
  await login(preferencesPath);
  await page.waitForFunction(() => document.documentElement.dataset.motion === 'reduced');
  states.push('the Core shell applies account constraints without overwriting device preferences');
  await navigateClientSide(page, '/admin/profile/consents');
  const { definitions } = await api('/auth/me/consents');
  const published = definitions.find((item) => item.code === 'test.processing');
  const unavailable = definitions.find((item) => item.code === 'test.required');
  assert.ok(published?.document?.title && published.document.text);
  assert.equal(unavailable?.document, null);
  const cards = page.locator('.core-consents__grid .app-card');
  const missing = cards.filter({ has: page.getByText(unavailable.code, { exact: true }) });
  await missing.getByText('The document is unavailable. You cannot give consent at this time.', { exact: true }).waitFor();
  assert.equal(await missing.getByRole('button').count(), 0);
  const card = cards.filter({ has: page.getByText(published.document.title, { exact: true }) });
  await card.getByRole('button', { name: 'Read document', exact: true }).click();
  const review = page.getByRole('dialog', { name: published.document.title, exact: true });
  assert.equal(await review.locator('.core-consents__document').textContent(), published.document.text);
  assert.equal(await review.getByRole('button', { name: 'Give consent', exact: true }).isDisabled(), true);
  await page.locator('#core-consent-accepted').check();
  const [submitted] = await Promise.all([
    page.waitForRequest((request) =>
      request.method() === 'POST' && new URL(request.url()).pathname === '/api/v2/auth/me/consents/' + published.code,
    ),
    review.getByRole('button', { name: 'Give consent', exact: true }).click(),
  ]);
  assert.deepEqual(submitted.postDataJSON(), {
    document_version: published.current_document_version,
    document_sha256: published.current_document_sha256,
  });
  await page.getByText('Consent recorded.', { exact: true }).waitFor();
  const grant = fixture('profile-state', actor.email);
  assert.equal(grant.consents.length, 1);
  assert.equal(grant.consents[0].document_version, 'test-v1');
  assert.equal(grant.consents[0].withdrawn_at, null);
  await card.getByRole('button', { name: 'Withdraw consent', exact: true }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click();
  assert.equal(fixture('profile-state', actor.email).consents[0].withdrawn_at, null);
  await card.getByRole('button', { name: 'Withdraw consent', exact: true }).click();
  await page
    .getByRole('dialog')
    .getByRole('button', { name: 'Withdraw consent', exact: true })
    .click();
  await page.getByText('Consent withdrawn.', { exact: true }).waitFor();
  assert.ok(fixture('profile-state', actor.email).consents[0].withdrawn_at);
  states.push(
    'registered document review/grant/cancel withdrawal/withdraw and durable consent record verified',
  );
  await preferencesPage();
  await page.getByRole('button', { name: 'Restore defaults', exact: true }).click();
  await page
    .getByRole('dialog')
    .getByRole('button', { name: 'Restore defaults', exact: true })
    .click();
  await page.getByText('Default preferences restored.', { exact: true }).waitFor();
  const reset = fixture('profile-state', actor.email);
  assert.equal(reset.settings, null);
  assert.equal(reset.preferences.timezone, 'Asia/Yekaterinburg');
  assert.equal(await page.evaluate(() => document.documentElement.dataset.motion), 'full');
  await Promise.all([
    api('/auth/me/preferences', 'PATCH', { locale: 'en-US' }),
    api('/auth/me/preferences', 'PATCH', { timezone: 'Europe/Moscow' }),
  ]);
  const me = await api('/auth/me');
  assert.equal(me.locale, 'en-US');
  assert.equal(me.timezone, 'Europe/Moscow');
  await shellAction(page, 'logout', 'Sign out');
  await page.waitForURL((url) => url.pathname === '/admin/login');
  await login(preferencesPath);
  await page.locator('#core-profile-email').waitFor();
  assert.ok((await page.locator('#core-profile-timezone').textContent()).includes('Europe/Moscow'));
  assert.equal(await page.locator('#core-profile-email').isChecked(), false);
  states.push(
    'null reset removes sparse row; locale/timezone survive; concurrent partial updates and a fresh login restore authoritative values',
  );
  await stableScreenshot(page, 'screenshots/core-profile-real.png');
  assert.deepEqual(errors, []);
  writeFileSync(
    'screenshots/core-profile-real-results.json',
    JSON.stringify({ passed: true, realBackend: true, states }, null, 2),
  );
  console.log(JSON.stringify({ passed: true, realBackend: true, states }));
} catch (error) {
  await stableScreenshot(page, 'screenshots/core-profile-real-failure.png');
  throw error;
} finally {
  await context.close();
  await browser.close();
}
