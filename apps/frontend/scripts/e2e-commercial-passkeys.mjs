// Browser, SMTP, Commercial and PostgreSQL. Only the device is virtual.
import assert from 'node:assert/strict';
import { browserApi, env, guard, suffix } from './acceptance-support.mjs';
import {
  virtualPasskey,
  launchBrowser,
  registerAndVerify,
  setupAuthenticator,
} from './e2e-support.mjs';

await guard();
const email = `passkey-${suffix}@example.test`;
await registerAndVerify({
  api: env.CONTROL_API_URL,
  mailpit: env.MAILPIT_URL,
  email,
  password: env.E2E_PASSWORD,
});
const browser = await launchBrowser();
try {
  const ctx = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 1280, height: 920 },
  });
  await ctx.addInitScript(() => localStorage.setItem('platform.locale', 'en'));
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.name));
  page.on('console', (e) => {
    if (/message channel closed|\[Vue warn\]|\[intlify\]/i.test(e.text())) errors.push(e.type());
  });
  await virtualPasskey(page);
  const button = (name) => page.getByRole('button', { name, exact: true });
  const response = (path) =>
    page.waitForResponse((r) => new URL(r.url()).pathname === '/api/control' + path);
  const login = env.APP_URL + '/login?redirect=/settings/security';
  await page.goto(login);
  await page.locator('#login-email').fill(email);
  await page.locator('#login-password').fill(env.E2E_PASSWORD);
  const [me] = await Promise.all([
    response('/me'),
    page.locator('form button[type=submit]').click(),
  ]);
  const user = await me.json();
  assert.ok(user.id && user.email === email);
  const logout = async () => {
    await browserApi(page, user, '/api/control/auth/browser/logout', {
      method: 'POST',
      expected: 204,
    });
    await page.goto(login);
  };
  async function signIn() {
    const [result] = await Promise.all([
      response('/auth/browser/passkeys/authentication/complete'),
      button('Sign in with a passkey').click(),
    ]);
    return result;
  }
  const security = async () => {
    await page.waitForURL((url) => url.pathname === '/settings/security');
    assert.equal((await browserApi(page, user, '/api/control/me')).id, user.id);
  };
  await security();
  await button('Add a passkey').click();
  await page.locator('#core-passkey-label').fill('Test device');
  const [created] = await Promise.all([
    response('/auth/passkeys/registration/complete'),
    button('Continue on this device').click(),
  ]);
  assert.equal(created.status(), 201);
  await button('Rename Test device').click();
  await page.locator('#core-passkey-label').fill('Renamed device');
  await page.getByRole('dialog').getByRole('button', { name: 'Save', exact: true }).click();
  await button('Rename Renamed device').waitFor();
  await logout();
  assert.deepEqual(await (await signIn()).json(), { status: 'authenticated' });
  await security();
  const nextCode = await setupAuthenticator(page);
  await logout();
  await page.setViewportSize({ width: 320, height: 740 });
  const challenge = await (await signIn()).json();
  assert.deepEqual(Object.keys(challenge).sort(), ['expires_in', 'status']);
  assert.equal(challenge.status, 'mfa_required');
  await page.locator('#mfa-code').waitFor();
  await browserApi(page, user, '/api/control/me', { expected: 401 });
  const code = await nextCode();
  const [verification] = await Promise.all([
    response('/auth/browser/mfa/login/verify'),
    page.locator('#mfa-code').fill(code),
  ]);
  assert.equal(verification.status(), 200, 'Passkey login must complete the second factor');
  assert.deepEqual(await verification.json(), { status: 'authenticated' });
  await security();
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  await button('Remove passkey Renamed device').click();
  await page
    .getByRole('dialog')
    .getByRole('button', { name: 'Remove passkey', exact: true })
    .click();
  await page.getByText('Passkey removed.', { exact: true }).waitFor();
  await logout();
  assert.equal((await signIn()).status(), 401);
  await page.getByRole('alert').first().waitFor();
  assert.equal(new URL(page.url()).pathname, '/login');
  assert.deepEqual(errors, []);
  console.log(
    'Commercial passkeys passed: registration, rename, login, MFA gate, revoke and denial.',
  );
} finally {
  await browser.close();
}
