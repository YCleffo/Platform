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
  waitForStableAppearance,
  waitForVerificationToken,
} from './e2e-support.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const outDir = process.env.PLATFORM_VERIFY_OUTPUT ?? join(root, 'screenshots');

const APP = process.env.APP_URL ?? '';
const API = process.env.CONTROL_API_URL ?? '';
const MAILPIT = process.env.MAILPIT_URL ?? '';
const PASSWORD = process.env.E2E_PASSWORD ?? '';
const OWNER_PASSWORD = `${PASSWORD}-confirmed`;
const NEW_PASSWORD = `${PASSWORD}-reset`;
const failures = [];
const check = (condition, message) => {
  if (!condition) failures.push(message);
};

async function registerPending(page, email) {
  await page.goto(`${APP}/register`, { waitUntil: 'networkidle' });
  check(await page.locator('main form input').count() === 1, 'registration only requests an email address');
  await page.locator('#register-email').fill(email);
  const pending = page.waitForResponse('**/api/control/auth/register');
  await page.getByRole('button', { name: 'Register', exact: true }).click();
  const response = await pending;
  const body = response.request().postDataJSON();
  check(Object.keys(body).length === 2 && body.email === email && body.locale === 'en',
    'registration only sends the address and locale');
  if (response.status() !== 202) throw new Error(`Register failed: HTTP ${response.status()}`);
  await page.getByRole('heading', { name: 'Check your email' }).waitFor({ timeout: 20_000 });
  const notice = page.getByRole('main').getByRole('status').filter({
    hasText: /^If you’re registering for the first time, follow the link in the email to set your password\./,
  });
  check(!(await notice.innerText()).includes(email), 'registration acknowledgement does not disclose the address');
}

async function loginStatus(email, password) {
  const response = await fetch(`${API}/api/control/auth/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email, password }),
  });
  return response.status;
}

async function verifyStatus(token, password) {
  const response = await fetch(`${API}/api/control/auth/verify`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token, password }),
  });
  return response.status;
}

async function submitPasswordLink(page, password, purpose) {
  await page.locator(`#${purpose}-password`).fill(password);
  await page.locator(`#${purpose}-password-confirm`).fill(password);
  const name = purpose === 'verify' ? 'Confirm' : 'Update password';
  await page.getByRole('button', { name, exact: true }).click();
}

async function checkStorage(page, ...secrets) {
  const stored = await page.evaluate(values => [localStorage, sessionStorage].some(storage =>
    Object.keys(storage).some(key => values.some(secret => `${key}=${storage.getItem(key)}`.includes(secret)))), secrets);
  check(!stored, 'passwords and link tokens are not written to browser storage');
}

async function checkCompactVerification(browser, token, pageErrors) {
  for (const [locale, name] of [['ru', 'Подтвердить'], ['en', 'Confirm']]) {
    const page = await browser.newPage({
      viewport: { width: 320, height: 680 }, ignoreHTTPSErrors: true, reducedMotion: 'reduce',
    });
    try {
      let posts = 0;
      page.on('pageerror', error => pageErrors.push(String(error)));
      page.on('request', request => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/control/auth/verify') posts++;
      });
      await page.addInitScript(language => {
        localStorage.setItem('platform.locale', language);
        localStorage.setItem('platform.appearance.v1', JSON.stringify({ fontScale: 1.4, animations: false }));
      }, locale);
      await page.goto(`${APP}/verify-email?token=${encodeURIComponent(token)}`, { waitUntil: 'networkidle' });
      const short = '🔑'.repeat(11);
      await page.locator('#verify-password').fill(short);
      const confirmation = page.locator('#verify-password-confirm');
      await confirmation.fill(short);
      await confirmation.press('Enter');
      await page.locator('#verify-password[aria-invalid="true"]').waitFor();
      await waitForStableAppearance(page);
      const fits = await page.getByRole('button', { name, exact: true }).evaluate(async button => {
        await document.fonts.ready;
        const root = document.documentElement;
        const walker = document.createTreeWalker(button, NodeFilter.SHOW_TEXT);
        const rows = new Set();
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
          if (!node.textContent.trim()) continue;
          const range = document.createRange();
          range.selectNodeContents(node);
          for (const rect of range.getClientRects()) rows.add(Math.round(rect.top));
        }
        return Number(getComputedStyle(root).getPropertyValue('--ui-font-scale')) === 1.4 &&
          root.scrollWidth === root.clientWidth && button.scrollWidth <= button.clientWidth && rows.size === 1;
      });
      check(fits, `${locale}: verification action fits one line at 320px and 140% text size`);
      check(posts === 0, `${locale}: eleven Unicode characters cannot submit the verification form`);
    } finally {
      await page.close();
    }
  }
}

async function confirmEmail(page, token, password) {
  let posts = 0;
  const observe = request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/control/auth/verify') posts++;
  };
  page.on('request', observe);
  await page.goto(`${APP}/verify-email?token=${encodeURIComponent(token)}`, { waitUntil: 'networkidle' });
  await page.getByRole('heading', { name: 'Confirm your email', exact: true }).waitFor({ timeout: 20_000 });
  check(posts === 0, 'opening a verification link never confirms the email');
  await checkStorage(page, token);
  const response = page.waitForResponse('**/api/control/auth/verify');
  await submitPasswordLink(page, password, 'verify');
  const body = (await response).request().postDataJSON();
  check(posts === 1 && body.token === token && body.password === password && Object.keys(body).length === 2,
    'the owner confirms with a single explicit password submission');
  page.off('request', observe);
}

async function main() {
  await guard();
  mkdirSync(outDir, { recursive: true });

  const runId = `${Date.now().toString(36)}-${process.pid}`;
  const resendEmail = `e2e-resend-${runId}@example.test`;
  const resetEmail = `e2e-reset-${runId}@example.test`;
  const oldPassword = `${PASSWORD}-old`;
  const browser = await launchBrowser();
  const pageErrors = [];
  const options = { viewport: { width: 393, height: 852 }, ignoreHTTPSErrors: true };
  const context = await browser.newContext(options);
  const ownerContext = await browser.newContext(options);
  for (const profile of [context, ownerContext])
    await profile.addInitScript(() => localStorage.setItem('platform.locale', 'en'));

  try {
    const resendPage = await context.newPage();
    resendPage.on('pageerror', error => pageErrors.push(String(error)));
    await registerPending(resendPage, resendEmail);
    const initialToken = await waitForVerificationToken(MAILPIT, resendEmail);
    await confirmEmail(resendPage, 'invalid-token', PASSWORD);
    await resendPage.getByRole('heading', { name: 'Could not confirm email' }).waitFor({ timeout: 20_000 });
    await resendPage.getByRole('link', { name: 'Resend email', exact: true }).click();
    await resendPage.waitForURL('**/resend-verification', { timeout: 20_000 });
    await resendPage.getByRole('heading', { name: 'New confirmation link', exact: true }).waitFor({ timeout: 20_000 });
    await resendPage.locator('#resend-email').fill(resendEmail);
    await resendPage.getByRole('button', { name: 'Send link', exact: true }).click();
    await resendPage.getByRole('heading', { name: 'Check your email' }).waitFor({ timeout: 20_000 });
    const resendNotice = resendPage.getByRole('main').getByRole('status').filter({
      hasText: /^If your email still needs verification, check your inbox for a new link\.$/,
    });
    await resendNotice.waitFor();
    check(!(await resendNotice.innerText()).includes(resendEmail), 'resend acknowledgement is generic');
    const resentToken = await waitForMailToken(MAILPIT, resendEmail, {
      exclude: initialToken,
      pattern: /verify-email\?token=([^\s"'<>&]+)/,
      timeout: 60_000,
    });
    check(resentToken !== initialToken, 'resend rotates the verification token');
    check(await verifyStatus(initialToken, PASSWORD) === 400, 'the superseded verification token is rejected');
    await resendPage.close();

    await checkCompactVerification(browser, resentToken, pageErrors);
    const ownerPage = await ownerContext.newPage();
    ownerPage.on('pageerror', error => pageErrors.push(String(error)));
    await confirmEmail(ownerPage, resentToken, OWNER_PASSWORD);
    await ownerPage.getByRole('heading', { name: 'Your email has been confirmed. You can now sign in.' }).waitFor();
    await ownerPage.waitForURL(url => url.pathname === '/verify-email' && !url.searchParams.has('token'));
    await checkStorage(ownerPage, resentToken, OWNER_PASSWORD);
    check(await verifyStatus(resentToken, PASSWORD) === 400, 'a reused token cannot set another password');
    check(await loginStatus(resendEmail, PASSWORD) === 401, 'no password from a rejected link works');
    check(await loginStatus(resendEmail, OWNER_PASSWORD) === 200, 'only the password set in the owner browser works');
    await ownerPage.close();

    await registerAndVerify({ api: API, mailpit: MAILPIT, email: resetEmail, password: oldPassword });

    const requestPage = await context.newPage();
    requestPage.on('pageerror', error => pageErrors.push(String(error)));
    await requestPage.goto(`${APP}/forgot-password`, { waitUntil: 'networkidle' });
    await requestPage.getByRole('heading', { name: 'Reset your password' }).waitFor({ timeout: 20_000 });
    await requestPage.locator('#reset-request-email').fill(resetEmail);
    await requestPage.getByRole('button', { name: 'Send link', exact: true }).click();
    await requestPage.getByRole('heading', { name: 'Check your email' }).waitFor({ timeout: 20_000 });
    const resetNotice = requestPage.getByRole('main').getByRole('status').filter({
      hasText: /^If an account exists for this email, we sent a password reset link\.$/,
    });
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
    await checkStorage(confirmPage, resetToken);
    await submitPasswordLink(confirmPage, NEW_PASSWORD, 'reset');
    await confirmPage.waitForURL(url => url.pathname === '/login' && url.searchParams.get('reset') === 'success', { timeout: 20_000 });
    await confirmPage.getByText('Your password has been updated. Sign in with your new password.').waitFor({ timeout: 20_000 });
    check(!confirmPage.url().includes(resetToken), 'the reset token is removed from the URL after success');
    await checkStorage(confirmPage, resetToken, NEW_PASSWORD);
    check(await loginStatus(resetEmail, oldPassword) === 401, 'the old password is rejected after reset');
    check(await loginStatus(resetEmail, NEW_PASSWORD) === 200, 'the new password works after reset');
    await confirmPage.close();

    const reusePage = await context.newPage();
    reusePage.on('pageerror', error => pageErrors.push(String(error)));
    await reusePage.goto(`${APP}/reset-password?token=${encodeURIComponent(resetToken)}`, { waitUntil: 'networkidle' });
    await reusePage.getByRole('heading', { name: 'Choose a new password' }).waitFor({ timeout: 20_000 });
    await submitPasswordLink(reusePage, `${NEW_PASSWORD}-again`, 'reset');
    await reusePage.getByText('This reset link is invalid, expired, or already used. Request a new link.').waitFor({ timeout: 20_000 });
    check((await reusePage.locator('main').count()) > 0, 'a used reset token shows a recoverable page');
    await reusePage.close();

    const invalidPage = await context.newPage();
    invalidPage.on('pageerror', error => pageErrors.push(String(error)));
    await invalidPage.goto(`${APP}/reset-password?token=invalid-token`, { waitUntil: 'networkidle' });
    await invalidPage.getByRole('heading', { name: 'Choose a new password' }).waitFor({ timeout: 20_000 });
    await submitPasswordLink(invalidPage, `${NEW_PASSWORD}-invalid`, 'reset');
    await invalidPage.getByText('This reset link is invalid, expired, or already used. Request a new link.').waitFor({ timeout: 20_000 });
    check((await invalidPage.locator('main').count()) > 0, 'an invalid reset token shows a recoverable page');
    await invalidPage.close();

    const missingPage = await context.newPage();
    missingPage.on('pageerror', error => pageErrors.push(String(error)));
    await missingPage.goto(`${APP}/reset-password`, { waitUntil: 'networkidle' });
    await missingPage.getByRole('heading', { name: 'Could not reset password' }).waitFor({ timeout: 20_000 });
    check(await missingPage.getByRole('link', { name: 'New link', exact: true }).isVisible(), 'a missing token offers a new reset link');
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
    })).status, { email: resendEmail, password: OWNER_PASSWORD });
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
    for (const [index, page] of [...context.pages(), ...ownerContext.pages()].entries()) {
      const path = new URL(page.url()).pathname;
      const text = await page.locator('main').innerText().catch(() => 'Main content unavailable');
      failures.push(`page ${path}: ${text.slice(0, 1400)}`);
      await page.screenshot({
        path: join(outDir, `recovery-failure-${index}.png`),
        animations: 'disabled',
        mask: [page.locator('input')],
      }).catch(() => undefined);
    }
  }

  if (pageErrors.length > 0) failures.push(`browser errors: ${pageErrors.join(' | ')}`);
  await ownerContext.close();
  await context.close();
  await browser.close();
}

await main();

if (failures.length > 0) {
  console.error('ACCOUNT RECOVERY E2E FAILED:');
  for (const failure of failures) {
    const message = failure.replaceAll(PASSWORD, '[redacted]').replace(/([?#&]token=)[^\s&"']+/gi, '$1[redacted]');
    console.error(`  ${message}`);
  }
  process.exit(1);
}

console.log(
  'ACCOUNT RECOVERY E2E PASSED: email recovery, single-use tokens, and server sessions without browser tokens, network recovery, stale-tab isolation and revocation.',
);
