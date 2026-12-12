import { mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { guard } from './acceptance-support.mjs';
import {
  holdBrowserResponse,
  launchBrowser,
  registerAndVerify,
  submitLogin,
  waitForMailToken,
  waitForVerificationToken,
} from './e2e-support.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const outDir = process.env.PLATFORM_VERIFY_OUTPUT ?? join(root, 'screenshots');

const APP = process.env.APP_URL ?? '';
const API = process.env.CONTROL_API_URL ?? '';
const MAILPIT = process.env.MAILPIT_URL ?? '';
const PASSWORD = process.env.E2E_PASSWORD ?? '';
const NEW_PASSWORD = `${PASSWORD}-reset`;
const failures = [];
const check = (condition, message) => {
  if (!condition) failures.push(message);
};

async function registerPending(email) {
  const response = await fetch(`${API}/api/control/auth/register`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email, password: PASSWORD }),
  });
  if (response.status !== 202) throw new Error(`Register ${email} failed: HTTP ${response.status}`);
}

async function loginStatus(email, password) {
  const response = await fetch(`${API}/api/control/auth/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email, password }),
  });
  return response.status;
}

async function verifyStatus(token) {
  const response = await fetch(`${API}/api/control/auth/verify`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token }),
  });
  return response.status;
}

async function fillResetForm(page, password) {
  await page.locator('#reset-password').fill(password);
  await page.locator('#reset-password-confirm').fill(password);
  await page.getByRole('button', { name: 'Update password' }).click();
}

async function main() {
  await guard();
  mkdirSync(outDir, { recursive: true });

  const runId = `${Date.now().toString(36)}-${process.pid}`;
  const resendEmail = `e2e-resend-${runId}@example.test`;
  const resetEmail = `e2e-reset-${runId}@example.test`;
  const oldPassword = `${PASSWORD}-old`;
  const browser = await launchBrowser(
    process.env.E2E_LOOPBACK_ALIAS === '1'
      ? { args: ['--host-resolver-rules=MAP e2e.platform.test 127.0.0.1'] }
      : {},
  );
  const pageErrors = [];
  const context = await browser.newContext({ viewport: { width: 393, height: 852 }, ignoreHTTPSErrors: true });
  await context.addInitScript(() => localStorage.setItem('platform.locale', 'en'));

  try {
    await registerPending(resendEmail);
    const initialToken = await waitForVerificationToken(MAILPIT, resendEmail);

    const resendPage = await context.newPage();
    resendPage.on('pageerror', error => pageErrors.push(String(error)));
    await resendPage.goto(`${APP}/verify-email?token=invalid-token`, { waitUntil: 'networkidle' });
    await resendPage.getByRole('heading', { name: 'Could not confirm email' }).waitFor({ timeout: 20_000 });
    await resendPage.getByRole('link', { name: 'Resend confirmation' }).click();
    await resendPage.waitForURL('**/resend-verification', { timeout: 20_000 });
    await resendPage.getByRole('heading', { name: 'Resend confirmation email' }).waitFor({ timeout: 20_000 });
    await resendPage.locator('#resend-email').fill(resendEmail);
    await resendPage.getByRole('button', { name: 'Send confirmation email' }).click();
    await resendPage.getByRole('heading', { name: 'Check your email' }).waitFor({ timeout: 20_000 });
    const resendNotice = resendPage.getByRole('main').getByRole('status').filter({ hasText: /^If this email is awaiting confirmation,/ });
    await resendNotice.waitFor();
    check(!(await resendNotice.innerText()).includes(resendEmail), 'resend acknowledgement is generic');
    const resentToken = await waitForMailToken(MAILPIT, resendEmail, {
      exclude: initialToken,
      pattern: /verify-email\?token=([^\s"'<>&]+)/,
      timeout: 60_000,
    });
    check(resentToken !== initialToken, 'resend rotates the verification token');
    check(await verifyStatus(initialToken) === 400, 'the superseded verification token is rejected');
    await resendPage.goto(`${APP}/verify-email?token=${encodeURIComponent(resentToken)}`, { waitUntil: 'networkidle' });
    await resendPage.getByRole('heading', { name: 'Your email has been confirmed. You can now sign in.' }).waitFor();
    check(await loginStatus(resendEmail, PASSWORD) === 200, 'the resent link confirms the account through the browser');
    await resendPage.close();

    await registerAndVerify({ api: API, mailpit: MAILPIT, email: resetEmail, password: oldPassword });

    const requestPage = await context.newPage();
    requestPage.on('pageerror', error => pageErrors.push(String(error)));
    await requestPage.goto(`${APP}/forgot-password`, { waitUntil: 'networkidle' });
    await requestPage.getByRole('heading', { name: 'Reset your password' }).waitFor({ timeout: 20_000 });
    await requestPage.locator('#reset-request-email').fill(resetEmail);
    await requestPage.getByRole('button', { name: 'Send reset link' }).click();
    await requestPage.getByRole('heading', { name: 'Check your email' }).waitFor({ timeout: 20_000 });
    const resetNotice = requestPage.getByRole('main').getByRole('status').filter({ hasText: /^If an account exists for this email,/ });
    await resetNotice.waitFor();
    check(!(await resetNotice.innerText()).includes(resetEmail), 'reset request acknowledgement is generic');
    const resetToken = await waitForMailToken(MAILPIT, resetEmail, {
      pattern: /reset-password\?token=([^\s"'<>&]+)/,
      timeout: 60_000,
    });
    await requestPage.close();

    const confirmPage = await context.newPage();
    confirmPage.on('pageerror', error => pageErrors.push(String(error)));
    await confirmPage.goto(`${APP}/reset-password?token=${encodeURIComponent(resetToken)}`, { waitUntil: 'networkidle' });
    await confirmPage.getByRole('heading', { name: 'Choose a new password' }).waitFor({ timeout: 20_000 });
    const tokenStored = await confirmPage.evaluate(token => [localStorage, sessionStorage].some(storage =>
      Object.keys(storage).some(key => `${key}=${storage.getItem(key)}`.includes(token))), resetToken);
    check(!tokenStored, 'the reset token is not written to browser storage');
    await fillResetForm(confirmPage, NEW_PASSWORD);
    await confirmPage.waitForURL(url => url.pathname === '/login' && url.searchParams.get('reset') === 'success', { timeout: 20_000 });
    await confirmPage.getByText('Your password has been updated. Sign in with your new password.').waitFor({ timeout: 20_000 });
    check(!confirmPage.url().includes(resetToken), 'the reset token is removed from the URL after success');
    check(await loginStatus(resetEmail, oldPassword) === 401, 'the old password is rejected after reset');
    check(await loginStatus(resetEmail, NEW_PASSWORD) === 200, 'the new password works after reset');
    await confirmPage.close();

    const reusePage = await context.newPage();
    reusePage.on('pageerror', error => pageErrors.push(String(error)));
    await reusePage.goto(`${APP}/reset-password?token=${encodeURIComponent(resetToken)}`, { waitUntil: 'networkidle' });
    await reusePage.getByRole('heading', { name: 'Choose a new password' }).waitFor({ timeout: 20_000 });
    await fillResetForm(reusePage, `${NEW_PASSWORD}-again`);
    await reusePage.getByText('This reset link is invalid, expired, or already used. Request a new link.').waitFor({ timeout: 20_000 });
    check((await reusePage.locator('main').count()) > 0, 'a used reset token shows a recoverable page');
    await reusePage.close();

    const invalidPage = await context.newPage();
    invalidPage.on('pageerror', error => pageErrors.push(String(error)));
    await invalidPage.goto(`${APP}/reset-password?token=invalid-token`, { waitUntil: 'networkidle' });
    await invalidPage.getByRole('heading', { name: 'Choose a new password' }).waitFor({ timeout: 20_000 });
    await fillResetForm(invalidPage, `${NEW_PASSWORD}-invalid`);
    await invalidPage.getByText('This reset link is invalid, expired, or already used. Request a new link.').waitFor({ timeout: 20_000 });
    check((await invalidPage.locator('main').count()) > 0, 'an invalid reset token shows a recoverable page');
    await invalidPage.close();

    const missingPage = await context.newPage();
    missingPage.on('pageerror', error => pageErrors.push(String(error)));
    await missingPage.goto(`${APP}/reset-password`, { waitUntil: 'networkidle' });
    await missingPage.getByRole('heading', { name: 'Could not reset password' }).waitFor({ timeout: 20_000 });
    check(await missingPage.getByRole('link', { name: 'Request a new link' }).isVisible(), 'a missing token offers a new reset link');
    await missingPage.close();

    const cabinet = await context.newPage();
    cabinet.on('pageerror', error => pageErrors.push(String(error)));
    await cabinet.goto(`${APP}/login?redirect=/cabinet`);
    const browserLogin = cabinet.waitForResponse('**/api/control/auth/browser/login');
    await submitLogin(cabinet, resetEmail, NEW_PASSWORD);
    const loginData = await (await browserLogin).json();
    check(loginData.status === 'authenticated' && Object.keys(loginData).length === 1,
      'browser login returns no access or refresh credential');
    await cabinet.waitForURL('**/cabinet');
    const cabinetHeading = cabinet.getByRole('heading', { name: 'Commercial accounts', exact: true });
    await cabinetHeading.waitFor();
    const cookies = await context.cookies(`${APP}/api/control/me`);
    const sessionCookie = cookies.find(cookie => cookie.name === '__Secure-platform-commercial-session');
    check(sessionCookie?.secure && sessionCookie?.httpOnly && sessionCookie?.sameSite === 'Strict' &&
      sessionCookie?.path === '/api/control', 'Commercial browser session cookie is secure, HttpOnly and scoped');
    check(!(await cabinet.evaluate(() => sessionStorage.getItem('platform.commercial.browser-tab'))),
      'the cabinet stores no tab selector in Web Storage');

    await cabinet.reload();
    await cabinetHeading.waitFor();
    check(new URL(cabinet.url()).pathname === '/cabinet', 'reload keeps the server session');

    const optionalFailure = route => route.abort('internetdisconnected');
    await cabinet.route('**/api/control/me', optionalFailure);
    await cabinet.reload();
    await cabinet.getByRole('heading', { name: 'Session check temporarily unavailable' }).waitFor();
    check(new URL(cabinet.url()).pathname === '/cabinet' && await cabinet.locator('#login-password').count() === 0,
      'network failure keeps the original route without asking for the password');
    await cabinet.unroute('**/api/control/me', optionalFailure);
    await cabinet.getByRole('button', { name: 'Restore session' }).click();
    await cabinetHeading.waitFor();

    const otherTab = await context.newPage();
    await otherTab.goto(`${APP}/cabinet`);
    await otherTab.getByRole('heading', { name: 'Commercial accounts', exact: true }).waitFor();
    const originCheck = await otherTab.evaluate(async () => {
      const headers = { 'X-Platform-Commercial-Session': '1' };
      const original = await fetch('/api/control/me', { headers });
      const user = await original.json();
      return { user, naked: (await fetch('/api/control/me')).status };
    });
    check(originCheck.user.email === resetEmail && originCheck.naked === 401, 'tabs share the server session but only its browser transport accepts the cookie');

    const anotherLogin = await otherTab.evaluate(async ({ email, password }) => (await fetch('/api/control/auth/browser/login', {
      method: 'POST', headers: { 'X-Platform-Commercial-Session': '1', 'Content-Type': 'application/json' },
      body: JSON.stringify({ email, password }),
    })).status, { email: resendEmail, password: PASSWORD });
    check(anotherLogin === 200, 'a new account can start its own server session');
    const switched = await otherTab.evaluate(async (previous) => {
      const headers = { 'X-Platform-Commercial-Session': '1' };
      const old = { ...headers, 'X-Platform-Expected-Control-User': previous };
      const stale = await fetch('/api/control/accounts', { headers: old });
      const staleLogout = await fetch('/api/control/auth/browser/logout', { method: 'POST', headers: old });
      const current = await fetch('/api/control/me', { headers });
      const me = await current.json();
      const logout = await fetch('/api/control/auth/browser/logout', {
        method: 'POST', headers: { ...headers, 'X-Platform-Expected-Control-User': me.id },
      });
      const revoked = await fetch('/api/control/me', { headers });
      return { stale: stale.status, staleLogout: staleLogout.status, current: me.email, logout: logout.status, revoked: revoked.status };
    }, originCheck.user.id);
    check(switched.stale === 401 && switched.staleLogout === 401 && switched.current === resendEmail,
      'a stale tab cannot use or revoke a different user session');
    check(switched.logout === 204 && switched.revoked === 401, 'logging out invalidates the server session');
    await cabinet.reload();
    await cabinet.waitForURL('**/login?redirect=/cabinet');
    await otherTab.close();
    await cabinet.close();

    const latePage = await context.newPage();
    latePage.on('pageerror', error => pageErrors.push(String(error)));
    await latePage.goto(`${APP}/login`, { waitUntil: 'networkidle' });
    await latePage.locator('#login-email').fill(resetEmail);
    await latePage.locator('#login-password').fill(NEW_PASSWORD);
    const delayedLogin = await holdBrowserResponse(
      latePage,
      '/api/control/auth/browser/login',
      () => latePage.getByRole('button', { name: 'Sign in', exact: true }).click(),
    );
    check(delayedLogin.status === 200, 'the real backend logged in before the response was released');
    await latePage.getByRole('link', { name: 'Sign up', exact: true }).click();
    await latePage.waitForURL('**/register', { timeout: 20_000 });
    await latePage.locator('#register-email').waitFor({ state: 'visible' });
    await delayedLogin.release();
    await latePage.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    check(new URL(latePage.url()).pathname === '/register', 'a late login response does not leave the new page');
    check(await latePage.locator('#register-email').isVisible(), 'the newer registration form remains intact');
    await latePage.close();
  } catch (error) {
    failures.push(`account recovery flow: ${String(error)}`);
    for (const [index, page] of context.pages().entries()) {
      const path = new URL(page.url()).pathname;
      const text = await page.locator('main').innerText().catch(() => 'Main content unavailable');
      failures.push(`page ${path}: ${text.slice(0, 1400)}`);
      await page.screenshot({ path: join(outDir, `recovery-failure-${index}.png`), animations: 'disabled' }).catch(() => undefined);
    }
  }

  if (pageErrors.length > 0) failures.push(`browser errors: ${pageErrors.join(' | ')}`);
  await context.close();
  await browser.close();
}

await main();

if (failures.length > 0) {
  console.error('ACCOUNT RECOVERY E2E FAILED:');
  for (const failure of failures) console.error(`  ${failure}`);
  process.exit(1);
}

console.log(
  'ACCOUNT RECOVERY E2E PASSED: email recovery, single-use tokens, and server sessions without browser tokens, network recovery, stale-tab isolation and revocation.',
);
