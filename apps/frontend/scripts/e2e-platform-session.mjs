import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { actor, api, guard, APP, API, env, sql, suffix } from './acceptance-support.mjs';
import {
  launchBrowser,
  navigateClientSide,
  registerAndVerify,
  shellAction,
  verifyBottomNavigationSettings,
} from './e2e-support.mjs';

async function verifyNativeSession(member, browserIdentity, recoveryCode, clientHeaders = {}) {
  async function request(path, { body, token, headers = {}, expected = [200] } = {}) {
    const response = await fetch(APP + path, {
      method: body === undefined ? 'GET' : 'POST',
      headers: {
        Accept: 'application/json',
        ...(token && { Authorization: 'Bearer ' + token }),
        ...(body !== undefined && { 'Content-Type': 'application/json' }),
        ...clientHeaders,
        ...headers,
      },
      body: body === undefined ? undefined : JSON.stringify(body),
      redirect: 'error',
      signal: AbortSignal.timeout(25000),
    });
    assert.ok(expected.includes(response.status), path + ' returned HTTP ' + response.status);
    assert.ok(!response.headers.has('set-cookie'), path + ' must not set browser credentials');
    if (path.includes('/workspace-login/native') || path === '/api/auth/refresh') {
      assert.match(response.headers.get('cache-control') ?? '', /no-store/);
    }
    const result = await response.json();
    return { status: response.status, result };
  }

  const challenge = await api('/api/control/auth/login', {
    method: 'POST',
    headers: clientHeaders,
    body: { email: member.email, password: env.E2E_PASSWORD },
  });
  assert.ok(challenge.challenge_token && !challenge.access_token && !challenge.refresh_token);
  const primary = await api('/api/control/auth/mfa/login/verify', {
    method: 'POST',
    headers: clientHeaders,
    body: { challenge_token: challenge.challenge_token, recovery_code: recoveryCode },
  });
  assert.ok(primary.access_token && primary.refresh_token);
  const requestId = randomUUID();
  const { result: grant } = await request('/api/control/me/workspace-login/native', {
    token: primary.access_token,
    body: { request_id: requestId },
  });
  assert.equal(grant.user_id, member.id);
  assert.equal(grant.expires_in, 60);
  assert.ok(typeof grant.code === 'string' && grant.code.length === 43);
  const exchange = (id, expected) =>
    request('/api/auth/workspace-login/native', {
      body: { requestId: id, platformUserId: member.id, code: grant.code },
      expected,
    });
  await exchange(randomUUID(), [401]);
  const attempts = await Promise.all([
    exchange(requestId, [200, 401]),
    exchange(requestId, [200, 401]),
  ]);
  assert.deepEqual(attempts.map(({ status }) => status).sort(), [200, 401]);
  const session = attempts.find(({ status }) => status === 200).result.data;
  assert.equal(session.status, 'authenticated');
  assert.equal(session.tokenType, 'Bearer');
  assert.ok(session.accessToken && session.refreshToken);
  const token = session.accessToken;
  const { result: me } = await request('/api/auth/me', { token });
  assert.equal(me.data.account.platformUserId, member.id);
  assert.deepEqual(me.data.account, browserIdentity.account);
  assert.equal(me.data.sessionId, session.sessionId);
  assert.notEqual(me.data.sessionId, browserIdentity.sessionId);
  const { result: sessions } = await request('/api/auth/sessions', { token });
  const current = sessions.data.filter((row) => row.current);
  assert.deepEqual(
    current.map((row) => row.id),
    [session.sessionId],
  );
  if (clientHeaders['X-Client-Instance-ID']) {
    assert.ok(sessions.data.some((row) => row.id === browserIdentity.sessionId && !row.current));
    assert.equal(current[0].os.name, 'Android');
    assert.equal(current[0].timezone, clientHeaders['X-Client-Timezone']);
    assert.ok(!JSON.stringify(sessions.data).includes(clientHeaders['X-Client-Instance-ID']));
  }
  assert.deepEqual(me.data.roles, browserIdentity.roles);
  const { result: workspace } = await request('/api/workspace/context', { token });
  const organizationId = workspace.data.organizations[0]?.id;
  assert.ok(organizationId);
  const headers = { 'X-Platform-Organization': organizationId };
  for (const path of ['/api/notifications/summary', '/api/media', '/api/chat/rooms']) {
    await request(path, { token, headers });
    await request(path, {
      token,
      headers: { ...headers, 'X-Education-Organization': randomUUID() },
      expected: [400],
    });
  }
  const rotated = await api('/api/control/auth/refresh', {
    method: 'POST',
    headers: clientHeaders,
    body: { refresh_token: primary.refresh_token },
  });
  assert.ok(rotated.access_token && rotated.refresh_token !== primary.refresh_token);
  const { result: refreshed } = await request('/api/auth/refresh', {
    body: { refreshToken: session.refreshToken },
  });
  assert.ok(refreshed.data.accessToken && refreshed.data.refreshToken !== session.refreshToken);
  assert.equal(refreshed.data.tokenType, 'Bearer');
  await request('/api/auth/me', { token: refreshed.data.accessToken });
  await request('/api/control/auth/logout', {
    token: primary.access_token,
    body: {},
    expected: [401],
  });
  await request('/api/control/auth/logout', { body: {}, expected: [401] });
  await request('/api/auth/me', { token: refreshed.data.accessToken });
  await api('/api/control/auth/logout', {
    method: 'POST',
    headers: clientHeaders,
    token: rotated.access_token,
    expected: 204,
  });
  await request('/api/auth/me', { token: refreshed.data.accessToken, expected: [401] });
  await request('/api/auth/refresh', {
    body: { refreshToken: refreshed.data.refreshToken },
    expected: [401],
  });
}

await guard();
const email = 'workspace-' + suffix + '@example.test';
await registerAndVerify({ api: API, mailpit: env.MAILPIT_URL, email, password: env.E2E_PASSWORD });

const browser = await launchBrowser({ args: ['--renderer-process-limit=3'] });
try {
  const context = await browser.newContext({
    locale: 'en-US',
    viewport: { width: 1366, height: 840 },
  });
  const errors = [];
  let passwordSubmissions = 0;
  context.on('page', (tab) => tab.on('pageerror', () => errors.push('uncaught page error')));
  context.on('request', (request) => {
    const path = new URL(request.url()).pathname;
    if (
      ['/api/auth/login', '/api/control/auth/browser/login', '/api/control/auth/login'].includes(
        path,
      )
    )
      passwordSubmissions++;
  });
  const page = await context.newPage();
  const nav = page.locator('.app-workspace-sidebar__nav');
  const pathIs = (path) => (url) => url.pathname === path;
  const visit = async (path) => {
    await nav.locator('a[href="' + path + '"]').click();
    await page.waitForURL(pathIs(path));
    await page.locator('main h1').first().waitFor({ state: 'attached' });
    assert.equal(await page.locator('input[type="password"]').count(), 0);
  };
  await page.goto(APP + '/drive');
  await page.waitForURL(pathIs('/login'));
  assert.equal(new URL(page.url()).searchParams.get('redirect'), '/drive');
  const signedIn = page.waitForResponse(
    (response) =>
      new URL(response.url()).pathname === '/api/control/me' && response.status() === 200,
  );
  async function submitPassword(address) {
    await page.locator('#login-email:focus').waitFor();
    await page.keyboard.insertText(address);
    await page.keyboard.press('Tab');
    assert.equal(await page.locator('#login-password:focus').count(), 1);
    await page.keyboard.insertText(env.E2E_PASSWORD);
    await page.keyboard.press('Enter');
  }
  await submitPassword(email);
  await page.waitForURL(pathIs('/drive'));
  await page.locator('.cloud-drive').waitFor();
  const summary = page.locator('.app-header .app-layout__summary');
  await summary.getByTestId('drive-storage-summary').waitFor();
  assert.equal(await page.getByTestId('drive-storage-summary').count(), 1);
  await nav.waitFor();
  const sidebar = await nav.elementHandle();
  const links = await nav
    .locator('a')
    .evaluateAll((nodes) => nodes.map((node) => node.getAttribute('href')));
  for (const path of ['/cabinet', '/drive', '/chat', '/notifications-center', '/settings']) {
    assert.equal(links.filter((link) => link === path).length, 1, path);
  }
  assert.equal(
    links.some((path) => path.startsWith('/admin') || path.startsWith('/operator')),
    false,
  );

  const parentFolder = 'Team & projects ' + suffix;
  const emptyFolder = 'Drafts';
  const folderButton = (name) => page.getByRole('button', { name, exact: true });
  const folderRequest = (method) =>
    page.waitForResponse(
      (response) =>
        response.request().method() === method &&
        new URL(response.url()).pathname === '/api/media/folders',
    );
  async function createFolder(name, path) {
    await page.getByTestId('drive-new-folder-btn').click();
    const input = page.locator('[role="dialog"] input:focus');
    await input.waitFor();
    await page.keyboard.insertText(name);
    const [created] = await Promise.all([folderRequest('POST'), page.keyboard.press('Enter')]);
    assert.equal(created.status(), 200);
    assert.deepEqual(created.request().postDataJSON(), { folderPath: path });
    assert.equal((await created.json()).data.folderPath, path);
    await folderButton(name).waitFor();
  }
  await createFolder(parentFolder, parentFolder);
  await visit('/settings');
  await visit('/drive');
  await folderButton(parentFolder).click();
  await page.getByTestId('drive-delete-folder-btn').waitFor();
  await createFolder(emptyFolder, parentFolder + '/' + emptyFolder);
  await folderButton(emptyFolder).click();
  await page.getByTestId('drive-delete-folder-btn').click();
  const confirmEmpty = page
    .getByRole('dialog')
    .filter({ hasText: parentFolder + '/' + emptyFolder });
  const [removed] = await Promise.all([
    folderRequest('DELETE'),
    confirmEmpty.locator('.confirm__actions button:last-child').click(),
  ]);
  assert.equal(removed.status(), 200);
  assert.equal(
    new URL(removed.url()).searchParams.get('folderPath'),
    parentFolder + '/' + emptyFolder,
  );
  await page.getByTestId('drive-delete-folder-btn').waitFor();
  await page.locator('.app-breadcrumbs').getByText(parentFolder, { exact: true }).waitFor();
  assert.equal(await folderButton(emptyFolder).count(), 0);

  const searchFile = 'workspace-' + randomUUID() + '.txt';
  const fileContent = 'Private text opened through workspace search';
  const [published] = await Promise.all([
    page.waitForResponse(
      (response) =>
        response.request().method() === 'POST' &&
        /^\/api\/media\/[\da-f-]+\/confirm$/.test(new URL(response.url()).pathname),
    ),
    page.locator('.cloud-drive__tools input[type=file]').setInputFiles({
      name: searchFile,
      mimeType: 'text/plain',
      buffer: Buffer.from(fileContent),
    }),
  ]);
  assert.equal(published.status(), 200);
  const asset = (await published.json()).data;
  assert.equal(asset.originalName, searchFile);
  assert.equal(asset.metadata.folderPath, parentFolder);
  await page.getByTestId('drive-delete-folder-btn').waitFor({ state: 'hidden' });
  const organization = published.request().headers()['x-platform-organization'];
  assert.ok(organization);
  await navigateClientSide(page, '/search?category=documents&q=' + encodeURIComponent(searchFile));
  const result = page.getByTestId('search-result-item').filter({ hasText: searchFile });
  await result.waitFor();
  const link = new URL(await result.getAttribute('href'), APP);
  assert.equal(link.pathname, '/drive');
  assert.equal(link.searchParams.get('assetId'), asset.id);
  assert.equal(link.searchParams.get('workspaceOrg'), organization);
  const [opened] = await Promise.all([
    page.waitForResponse(
      (response) => new URL(response.url()).pathname === '/api/media/' + asset.id,
    ),
    result.click(),
  ]);
  assert.equal(opened.status(), 200);
  assert.equal(opened.request().headers()['x-platform-organization'], organization);
  const preview = page
    .getByRole('dialog')
    .filter({ has: page.getByRole('heading', { name: searchFile }) });
  await preview.waitFor();
  await preview.getByText(fileContent, { exact: false }).waitFor();
  await page.keyboard.press('Escape');
  await preview.waitFor({ state: 'hidden' });
  await page.waitForURL(
    (url) =>
      !url.searchParams.has('assetId') && url.searchParams.get('workspaceOrg') === organization,
  );
  assert.ok(await sidebar.evaluate((node) => node.isConnected));
  assert.equal(passwordSubmissions, 1);

  const mobile = await context.newPage();
  try {
    await mobile.setViewportSize({ width: 320, height: 700 });
    const preferences = mobile.waitForResponse(
      (response) =>
        new URL(response.url()).pathname === '/api/auth/me/settings' && response.status() === 200,
    );
    await mobile.goto(APP + '/settings');
    await (await preferences).finished();
    const bar = mobile.locator('.app-bottom-nav');
    await bar.locator('a[href="/drive"]').waitFor();
    const bell = mobile.getByTestId('shell-notifications-link');
    const notifications = bar.locator('a[href="/notifications-center"]');
    await notifications.waitFor();
    assert.ok(await notifications.getAttribute('aria-label'));
    await bell.waitFor({ state: 'hidden' });
    await mobile.setViewportSize({ width: 480, height: 700 });
    await bell.waitFor();
    await mobile.setViewportSize({ width: 320, height: 700 });
    await bell.waitFor({ state: 'hidden' });
    await mobile.evaluate(() =>
      document.documentElement.style.setProperty('--ui-font-scale', '1.4'),
    );
    const heading = mobile.locator('.app-header .app-layout__section-title');
    await heading.waitFor();
    assert.equal(
      (await heading.textContent()).trim(),
      (await mobile.locator('main h1').innerText()).trim(),
    );
    assert.ok(
      await heading.evaluate(
        (el) => el.scrollWidth <= el.clientWidth + 1 && el.scrollHeight <= el.clientHeight + 1,
      ),
    );
    assert.ok(await mobile.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await mobile.setViewportSize({ width: 280, height: 700 });
    await mobile.evaluate(() => document.documentElement.style.setProperty('--ui-font-scale', '2'));
    const active = bar.locator('a[href="/settings"]');
    await active.locator('.app-bottom-nav__label').waitFor({ state: 'hidden' });
    assert.ok(await active.getAttribute('aria-label'));
    assert.equal(await active.locator('svg').isVisible(), true);
    await mobile.setViewportSize({ width: 320, height: 700 });
    await mobile.evaluate(() =>
      document.documentElement.style.setProperty('--ui-font-scale', '1.4'),
    );
    await verifyBottomNavigationSettings(
      mobile,
      ['/cabinet', '/drive', '/chat', '/notifications-center', '/settings'],
      'drive',
    );
  } finally {
    await mobile.close();
    await page.bringToFront();
  }

  for (const path of ['/chat', '/notifications-center', '/settings', '/cabinet', '/drive']) {
    await visit(path);
    if (path === '/notifications-center') {
      await page.getByTestId('notifications-center').waitFor();
      await summary.filter({ hasText: /\d/ }).waitFor();
      assert.equal(await page.getByTestId('drive-storage-summary').count(), 0);
    }
    if (path === '/settings' || path === '/cabinet') await summary.waitFor({ state: 'hidden' });
    if (path === '/drive') await summary.getByTestId('drive-storage-summary').waitFor();
    assert.ok(
      await sidebar.evaluate((node) => node.isConnected),
      'Shared navigation must stay mounted',
    );
  }
  await shellAction(page, 'profile');
  const field = page.locator('#core-profile-displayName');
  await field.waitFor();
  for (const part of ['givenName', 'familyName']) {
    const input = page.locator('#core-profile-' + part);
    assert.equal(
      await input.inputValue(),
      '',
      'Personal registration must not store a fabricated name',
    );
    assert.equal(await input.evaluate((el) => el.required), false);
  }
  const displayName = 'Member ' + suffix;
  await field.fill(displayName);
  const [saved] = await Promise.all([
    page.waitForResponse(
      (response) =>
        response.request().method() === 'PATCH' &&
        new URL(response.url()).pathname === '/api/auth/me/profile',
    ),
    page.locator('form').filter({ has: field }).locator('button[type="submit"]').click(),
  ]);
  assert.equal(saved.status(), 200);
  assert.deepEqual(saved.request().postDataJSON(), { displayName });
  await page.locator('[data-shell-profile][aria-label*="' + displayName + '"]').waitFor();
  await visit('/cabinet');

  const other = await context.newPage();
  await other.goto(APP + '/drive');
  await other.locator('.cloud-drive').waitFor();
  await other.reload();
  await other.locator('.cloud-drive').waitFor();
  await other.locator('[data-shell-profile][aria-label*="' + displayName + '"]').waitFor();
  // A new assignment is visible on refocus. Operator credentials are confined to
  // the authorized area and do not replace the current user or their workspace.
  const currentUser = await (await signedIn).json();
  assert.equal(currentUser.email, email);
  assert.equal(currentUser.operator_access, false);
  assert.match(currentUser.id, /^[0-9a-f-]{36}$/);
  const operatorLink = nav.locator('a[href="/operator"]');
  async function refocus(expectedAccess) {
    // Headless Chromium keeps every Playwright page focused, even in the background.
    // Send the native event and require a new, successful response from the real API.
    await page.bringToFront();
    const response = page.waitForResponse(
      (result) => new URL(result.url()).pathname === '/api/control/me',
    );
    await page.evaluate(() => window.dispatchEvent(new FocusEvent('focus')));
    const refreshed = await response;
    assert.equal(refreshed.status(), 200);
    const user = await refreshed.json();
    assert.equal(user.id, currentUser.id);
    assert.equal(user.operator_access, expectedAccess);
  }
  const role =
    "control_user_id = '" +
    currentUser.id +
    "' AND authorization_reference = 'urn:test:workspace-operator'";
  sql(
    "INSERT INTO commercial.catalog_operators (control_user_id, authorization_reference) VALUES ('" +
      currentUser.id +
      "', 'urn:test:workspace-operator')",
  );
  try {
    await refocus(true);
    await operatorLink.waitFor();
    const [approval] = await Promise.all([
      page.waitForResponse(
        (response) => new URL(response.url()).pathname === '/api/control/operator/me',
      ),
      visit('/operator'),
    ]);
    assert.equal(approval.status(), 200);
    const rights = await approval.json();
    assert.equal(rights.user.id, currentUser.id);
    assert.deepEqual([rights.catalog, rights.finance, rights.privacy], [true, false, false]);
    await nav.locator('a[href="/operator/catalog"]').waitFor();
    await visit('/operator/catalog');
    await page.locator('.catalog-editor').waitFor();
    assert.ok(await sidebar.evaluate((node) => node.isConnected));
    await visit('/drive');
    await page.locator('.cloud-drive').waitFor();
    await page.locator('[data-shell-profile][aria-label*="' + displayName + '"]').waitFor();
  } finally {
    sql('UPDATE commercial.catalog_operators SET revoked_at=now() WHERE ' + role);
  }
  await other.bringToFront();
  await refocus(false);
  await operatorLink.waitFor({ state: 'detached' });
  assert.equal(passwordSubmissions, 1);
  await shellAction(page, 'logout');
  await Promise.all([page.waitForURL(pathIs('/login')), other.waitForURL(pathIs('/login'))]);
  await other.goto(APP + '/drive');
  await other.waitForURL(pathIs('/login'));
  assert.equal(await other.locator('.cloud-drive').count(), 0);

  // The next user signs in with MFA. Type without selecting any input by mouse.
  await other.close();
  await page.bringToFront();
  const member = await actor('workspace-mfa');
  await page.goto(APP + '/login');
  await submitPassword(member.email);
  await page.locator('#mfa-code:focus').waitFor();
  await page.keyboard.insertText('12345');
  assert.equal(await page.locator('#mfa-code').inputValue(), '12345');
  await page.keyboard.press('Enter');
  await page.locator('#mfa-code[aria-invalid="true"]:focus').waitFor();
  await page.locator('#mfa-toggle-recovery').click();
  await page.locator('#mfa-recovery:focus').waitFor();
  await page.locator('#mfa-toggle-code').click();
  await page.locator('#mfa-code:focus').waitFor();
  assert.equal(await page.locator('#mfa-code').inputValue(), '');
  await page.locator('#mfa-toggle-recovery').click();
  await page.locator('#mfa-recovery:focus').waitFor();
  await page.keyboard.insertText(member.recovery[0]);
  const [identity] = await Promise.all([
    page.waitForResponse(
      (response) =>
        new URL(response.url()).pathname === '/api/auth/me' && response.status() === 200,
    ),
    page.keyboard.press('Enter'),
    page.waitForURL(pathIs('/cabinet')),
  ]);
  const browserIdentity = (await identity.json()).data;
  await visit('/drive');
  await page.locator('.cloud-drive').waitFor();
  assert.equal(
    await page.locator('[data-shell-profile][aria-label*="' + displayName + '"]').count(),
    0,
  );
  assert.equal(await operatorLink.count(), 0);
  assert.equal(passwordSubmissions, 2);
  await verifyNativeSession(member, browserIdentity, member.recovery[1], {
    'User-Agent': 'Platform/1.0 (Linux; Android 15; Mobile)',
    'X-Client-Instance-ID': randomUUID(),
    'X-Client-Locale': 'ru-RU',
    'X-Client-Timezone': 'Asia/Yekaterinburg',
  });
  const [restored] = await Promise.all([
    page.waitForResponse((response) => new URL(response.url()).pathname === '/api/auth/refresh'),
    page.reload(),
  ]);
  assert.equal(restored.status(), 200);
  const restoredIdentity = (await restored.json()).data.identity;
  assert.equal(restoredIdentity.sessionId, browserIdentity.sessionId);
  assert.deepEqual(restoredIdentity.account, browserIdentity.account);
  await page.locator('.cloud-drive').waitFor();
  assert.equal(passwordSubmissions, 2);
  await shellAction(page, 'logout');
  await page.waitForURL(pathIs('/login'));
  assert.deepEqual(errors, []);
  await verifyNativeSession(member, browserIdentity, member.recovery[2]);
  console.log(
    'Platform sign-in, member navigation, profile, operator rights, cross-tab logout, keyboard MFA, Android client isolation and native session lifecycle passed.',
  );
} finally {
  await browser.close();
}
