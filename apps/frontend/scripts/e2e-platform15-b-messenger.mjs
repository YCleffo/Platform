// Universal Messenger browser acceptance: Two-User Realtime Chat, Group Chat, Member Add/Remove,
// Attachments, Voice Message, Edit, Delete, Reconnect & Retry without Duplicates, Historical Migration Check.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { request as pwRequest } from 'playwright';
import { signOutCore, launchBrowser, navigateClientSide, studentDocumentInput, verifyChatActions } from './e2e-support.mjs';
import { requireCoreE2ERuntime } from './core-e2e-runtime.mjs';

const digest = (bytes) => createHash('sha256').update(bytes).digest('hex');

const {
  backendUrl: BACKEND_URL,
  frontendUrl: FRONTEND_URL,
  fixture: runFixture,
} = await requireCoreE2ERuntime('tests/e2e/platform12-workspace-fixture.php');

async function apiReq(
  apiCtx,
  urlPath,
  { method = 'GET', token, orgId, jsonBody, rawBody, headers = {} } = {},
) {
  const hdrs = { Accept: 'application/json', ...headers };
  if (token) hdrs.Authorization = `Bearer ${token}`;
  if (orgId) hdrs['X-Platform-Organization'] = orgId;
  const opts = { method, headers: hdrs };
  if (jsonBody !== undefined) {
    hdrs['Content-Type'] = 'application/json';
    opts.data = JSON.stringify(jsonBody);
  } else if (rawBody !== undefined) {
    opts.data = rawBody;
  }
  const res = await apiCtx.fetch(urlPath, opts);
  const text = await res.text();
  let json = null;
  try {
    json = JSON.parse(text);
  } catch {
    // non-json
  }
  return { status: res.status(), json, text };
}

async function readRoomUnread(apiCtx, token, orgId, roomId) {
  const res = await apiReq(apiCtx, '/api/chat/rooms', { token, orgId });
  assert.equal(res.status, 200, `listRooms failed: ${res.text}`);
  const room = res.json.data.items.find((item) => item.id === roomId);
  assert.ok(room, `Conversation ${roomId} disappeared from the room list`);
  return room.unreadCount;
}

async function waitForRoomUnread(apiCtx, token, orgId, roomId, expected, timeout = 8_000) {
  const deadline = Date.now() + timeout;
  let last = -1;
  while (Date.now() < deadline) {
    last = await readRoomUnread(apiCtx, token, orgId, roomId);
    if (last === expected) return;
    await new Promise((resolve) => setTimeout(resolve, 150));
  }
  assert.fail(`Conversation unread count settled at ${last}, expected ${expected}`);
}

async function relogin(page, actor, targetPath) {
  await Promise.race([
    page.locator('#admin-identifier').waitFor({ state: 'visible', timeout: 15_000 }).catch(() => undefined),
    page.locator('.uchat__messages').waitFor({ state: 'visible', timeout: 15_000 }).catch(() => undefined),
  ]);
  if (!(await page.locator('#admin-identifier').isVisible().catch(() => false))) return;
  await page.locator('#admin-identifier').fill(actor.email);
  await page.locator('#admin-password').fill(actor.password);
  await page.locator('form button[type="submit"]').click();
  await page.waitForURL((u) => !u.pathname.startsWith('/admin/login'), { timeout: 25_000 });
  if (targetPath) await navigateClientSide(page, targetPath);
}

async function loginBrowser(browser, actor, targetPath) {
  const width = Number(process.env.E2E_VIEWPORT_WIDTH || 1366);
  const height = Number(process.env.E2E_VIEWPORT_HEIGHT || 840);
  const context = await browser.newContext({
    viewport: { width, height },
    ignoreHTTPSErrors: true,
  });
  context.setDefaultTimeout(30_000);
  await context.addInitScript(() => {
    localStorage.setItem('platform.locale', 'en');
    localStorage.setItem('platform.theme', 'light');
  });
  const page = await context.newPage();
  await page.goto(`${FRONTEND_URL}/admin/login`, { waitUntil: 'domcontentloaded' });
  await page.locator('#admin-identifier').fill(actor.email);
  await page.locator('#admin-password').fill(actor.password);
  await page.locator('form button[type="submit"]').click();
  await page.waitForURL((u) => !u.pathname.startsWith('/admin/login'), { timeout: 25_000 });
  if (targetPath) {
    await navigateClientSide(page, targetPath);
  }
  return { context, page };
}

async function uploadMedia(apiCtx, token, orgId, kind, name, mime, bytes) {
  const sha256 = digest(bytes);
  const reserve = await apiReq(apiCtx, '/api/media/reserve', {
    method: 'POST',
    token,
    orgId,
    jsonBody: { kind, name, mime, sizeBytes: bytes.length, sha256 },
  });
  assert.ok(
    reserve.status === 200 || reserve.status === 201,
    `media reserve failed: ${reserve.text}`,
  );
  const id = reserve.json.data.id;
  const uploadUrl = reserve.json.data.uploadUrl || `/api/media/upload/${id}`;
  const putRes = await apiReq(apiCtx, uploadUrl, {
    method: 'POST',
    token,
    orgId,
    headers: { 'Content-Type': mime, 'X-Media-Sha256': sha256 },
    rawBody: bytes,
  });
  assert.equal(putRes.status, 200, `media upload failed: ${putRes.text}`);
  if (kind === 'voice') {
    const confirmRes = await apiReq(apiCtx, `/api/media/${id}/confirm`, {
      method: 'POST',
      token,
      orgId,
      jsonBody: { durationSeconds: 2 },
    });
    assert.equal(confirmRes.status, 200, `media confirm failed: ${confirmRes.text}`);
  }
  return id;
}

async function publishAndPreviewStudentDocument(page, name, input) {
  const signedResponse = (method) => (response) =>
    response.request().method() === method &&
    [...new URL(response.url()).searchParams.keys()].some((key) => key.toLowerCase() === 'x-amz-signature');
  await navigateClientSide(page, '/student/documents');
  const uploader = studentDocumentInput(page);
  await uploader.waitFor();
  const [put, confirmation] = await Promise.all([
    page.waitForResponse(signedResponse('PUT')),
    page.waitForResponse((response) =>
      response.request().method() === 'POST' &&
      /^\/api\/storage\/transfers\/[^/]+\/complete$/.test(new URL(response.url()).pathname)),
    uploader.setInputFiles({ name, mimeType: 'text/plain', buffer: input }),
  ]);
  assert.ok(put.ok(), `Signed Documents PUT failed with ${put.status()}`);
  assert.equal(confirmation.status(), 200, 'Documents upload was not confirmed');
  const { data: transfer } = await confirmation.json();
  assert.equal(transfer.status, 'confirmed');
  assert.equal(transfer.result.path, name);
  assert.equal(transfer.result.version, 1);
  assert.equal(transfer.result.sha256, digest(input));
  assert.equal(transfer.result.size, input.length);

  const row = page.locator('.app-item-list__row').filter({ has: page.getByText(name, { exact: true }) });
  const [response] = await Promise.all([
    page.waitForResponse(signedResponse('GET')),
    row.getByRole('button', { name: /^(Preview|Предпросмотр) / }).click(),
  ]);
  assert.ok(response.ok(), `Signed Documents preview failed with ${response.status()}`);
  const bytes = await response.body();
  assert.deepEqual(bytes, input, 'Student Documents preview returned different bytes');
  const preview = page.getByRole('dialog', { name });
  await preview.getByText(input.toString('utf8'), { exact: true }).waitFor();
  await page.keyboard.press('Escape');
  await preview.waitFor({ state: 'hidden' });
  return bytes;
}

function testVoice() {
  const samples = 8_000;
  const bytes = Buffer.alloc(44 + 2 * samples);
  bytes.write('RIFF');
  bytes.writeUInt32LE(bytes.length - 8, 4);
  bytes.write('WAVEfmt ', 8);
  bytes.writeUInt32LE(16, 16);
  bytes.writeUInt16LE(1, 20);
  bytes.writeUInt16LE(1, 22);
  bytes.writeUInt32LE(8_000, 24);
  bytes.writeUInt32LE(16_000, 28);
  bytes.writeUInt16LE(2, 32);
  bytes.writeUInt16LE(16, 34);
  bytes.write('data', 36);
  bytes.writeUInt32LE(2 * samples, 40);
  for (let index = 0; index < samples; index++) {
    bytes.writeInt16LE(
      Math.round(1_000 * Math.sin((2 * Math.PI * 440 * index) / 8_000)),
      44 + 2 * index,
    );
  }
  return bytes;
}

async function main() {
  const fixture = runFixture('seed');
  const { nonce, orgA: orgId, orgB, teacher, student1, student2 } = fixture;
  assert.ok(orgId, 'Missing orgA in fixture');
  assert.ok(orgB, 'Missing orgB in fixture');

  const apiCtx = await pwRequest.newContext({ baseURL: BACKEND_URL, ignoreHTTPSErrors: true });
  const browser = await launchBrowser();

  let teacherCtx = null;
  let studentCtx = null;

  try {
    // Create group chat via API with teacher + student1
    const groupRes = await apiReq(apiCtx, '/api/chat/rooms', {
      method: 'POST',
      token: teacher.token,
      orgId,
      jsonBody: {
        roomType: 'group',
        title: `P15B Group ${Date.now()}`,
        memberPersonIds: [student1.personId],
        body: 'Initial group message',
      },
    });
    assert.equal(groupRes.status, 201, `createRoom failed: ${groupRes.text}`);
    const groupRoom = groupRes.json.data;

    const foreignOrgRooms = await apiReq(apiCtx, '/api/chat/rooms', {
      token: student1.token,
      orgId: orgB,
    });
    assert.equal(foreignOrgRooms.status, 403, 'A person from org A could list org B conversations');
    const foreignOrgMessages = await apiReq(
      apiCtx,
      `/api/chat/rooms/${groupRoom.id}/messages`,
      {
        token: student1.token,
        orgId: orgB,
      },
    );
    assert.ok(
      [403, 404].includes(foreignOrgMessages.status),
      'A conversation from another organization leaked messages through a tenant header',
    );

    const contactsPage = await apiReq(apiCtx, '/api/chat/contacts?limit=1&offset=0', {
      token: teacher.token,
      orgId,
    });
    assert.equal(contactsPage.status, 200, `contacts page failed: ${contactsPage.text}`);
    assert.ok(Array.isArray(contactsPage.json.data.items), 'contacts page must return items');
    assert.ok(contactsPage.json.data.items.length <= 1, 'contacts limit must bound the page');
    assert.equal(typeof contactsPage.json.data.hasMore, 'boolean', 'contacts hasMore missing');
    assert.equal(contactsPage.json.data.offset, 0, 'contacts offset missing');
    const contactsNext = await apiReq(apiCtx, '/api/chat/contacts?limit=1&offset=1', {
      token: teacher.token,
      orgId,
    });
    assert.equal(contactsNext.status, 200, `contacts next page failed: ${contactsNext.text}`);
    const firstContactIds = contactsPage.json.data.items.map((item) => item.personId);
    for (const item of contactsNext.json.data.items) {
      assert.ok(!firstContactIds.includes(item.personId), 'contact pages must not repeat people');
    }

    // 1. Two users in separate browser contexts: Teacher (/chat/:id) & Student (/student/messages/:id)
    teacherCtx = await loginBrowser(browser, teacher, `/chat/${groupRoom.id}`);
    const orgBar = teacherCtx.page.locator(
      '.uchat-page__org-bar .app-dropdown__trigger, .uchat-page__org-bar button',
    );
    if (
      (await orgBar.count()) > 0 &&
      (await teacherCtx.page.getByText(groupRoom.title).count()) === 0
    ) {
      await orgBar.first().click();
      const opt = teacherCtx.page.locator(`[data-value="${orgId}"], [role="option"]`).first();
      if ((await opt.count()) > 0) await opt.click();
    }

    studentCtx = await loginBrowser(browser, student1, `/student/messages/${groupRoom.id}`);

    await teacherCtx.page
      .locator('.uchat__msg-body')
      .getByText('Initial group message')
      .waitFor({ timeout: 15_000 });
    await studentCtx.page
      .locator('.uchat__msg-body')
      .getByText('Initial group message')
      .waitFor({ timeout: 15_000 });
    await teacherCtx.page.waitForFunction(() => document.querySelector('.uchat')?.getAttribute('data-ws-status') === 'connected');
    await studentCtx.page.waitForFunction(() => document.querySelector('.uchat')?.getAttribute('data-ws-status') === 'connected');

    if (Number(process.env.E2E_VIEWPORT_WIDTH || 1366) <= 430) {
      for (const [name, ctx] of [
        ['teacher', teacherCtx],
        ['student', studentCtx],
      ]) {
        assert.ok(
          await ctx.page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth + 1,
          ),
          `${name} messenger must not overflow horizontally on a phone viewport`,
        );
        assert.ok(
          await ctx.page
            .locator('.uchat__composer')
            .isVisible()
            .catch(() => false),
          `${name} composer must remain visible on a phone viewport`,
        );
      }
    }

    await verifyChatActions(studentCtx.page);

    // Typing is ephemeral: it appears for the peer and disappears when the composer is cleared.
    await teacherCtx.page.locator('.uchat__composer textarea').fill('typing check');
    await studentCtx.page
      .locator('.uchat__header-meta')
      .getByText(/is typing/i)
      .waitFor({ timeout: 5_000 });
    await teacherCtx.page.locator('.uchat__composer textarea').fill('');
    await studentCtx.page
      .locator('.uchat__header-meta')
      .getByText(/is typing/i)
      .waitFor({ state: 'detached', timeout: 5_000 });

    // 2. Real-time message from Teacher -> Student
    const liveMsgText = `Live P15B ${Date.now()}`;
    await teacherCtx.page.locator('.uchat__composer textarea').fill(liveMsgText);
    await teacherCtx.page.locator('.uchat__composer textarea').press('Enter');
    await studentCtx.page
      .locator('.uchat__msg-body')
      .getByText(liveMsgText)
      .waitFor({ timeout: 10_000 });

    // 2a. Timeline anchor: load older history without jumping, and keep a reader in place on incoming.
    for (let i = 0; i < 55; i += 1) {
      const historyRes = await apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/messages`, {
        method: 'POST',
        token: teacher.token,
        orgId,
        jsonBody: { body: `History scroll ${i}` },
      });
      assert.equal(historyRes.status, 201, historyRes.text);
    }
    const teacherSockets = [];
    teacherCtx.page.on('websocket', (socket) => {
      if (new URL(socket.url()).searchParams.has('ticket')) teacherSockets.push(socket);
    });
    await teacherCtx.page.reload({ waitUntil: 'domcontentloaded' });
    await relogin(teacherCtx.page, teacher, `/chat/${groupRoom.id}`);
    await teacherCtx.page
      .locator('.uchat__msg-body')
      .getByText('History scroll 54', { exact: true })
      .waitFor({ timeout: 15_000 });
    const timeline = teacherCtx.page.locator('.uchat__messages');
    assert.ok(
      await timeline.evaluate(
        (element) => element.scrollHeight - element.scrollTop - element.clientHeight < 48,
      ),
      'Conversation did not open at the newest message',
    );
    const messageCountBefore = await teacherCtx.page.locator('.uchat__msg').count();
    await timeline.evaluate((element) => {
      element.scrollTop = 0;
      element.dispatchEvent(new Event('scroll'));
    });
    await teacherCtx.page.waitForFunction(
      (count) => document.querySelectorAll('.uchat__msg').length > count,
      messageCountBefore,
      { timeout: 10_000 },
    );
    assert.ok(
      await timeline.evaluate((element) => element.scrollTop > 0),
      'Older history prepend moved the viewport to the absolute top instead of preserving the anchor',
    );
    await timeline.evaluate((element) => {
      element.scrollTop = 0;
      element.dispatchEvent(new Event('scroll'));
    });
    await teacherCtx.page.waitForTimeout(400);

    const incoming = `Incoming scroll ${Date.now()}`;
    await studentCtx.page.locator('.uchat__composer textarea').fill(incoming);
    await studentCtx.page.locator('.uchat__composer textarea').press('Enter');
    await teacherCtx.page
      .locator('.uchat__msg-body')
      .getByText(incoming)
      .waitFor({ timeout: 10_000 });
    const jump = teacherCtx.page.locator('.uchat__jump');
    await jump.waitFor({ timeout: 5_000 });
    assert.ok(
      await timeline.evaluate(
        (element) => element.scrollHeight - element.scrollTop - element.clientHeight > 48,
      ),
      'Incoming message pulled a reader away from history',
    );
    const unreadWhileReading = await readRoomUnread(apiCtx, teacher.token, orgId, groupRoom.id);
    assert.ok(
      unreadWhileReading >= 1,
      'A message received while the reader is in history must remain unread',
    );
    await jump.click();
    await teacherCtx.page.waitForFunction(() => {
      const element = document.querySelector('.uchat__messages');
      return element && element.scrollHeight - element.scrollTop - element.clientHeight < 4;
    });
    await teacherCtx.page.locator('.uchat__jump').waitFor({ state: 'detached' });
    await waitForRoomUnread(apiCtx, teacher.token, orgId, groupRoom.id, 0);

    // 2b. Missed messages while the recipient is offline are replayed exactly once on reconnect.
    await studentCtx.context.setOffline(true);
    await studentCtx.page.waitForFunction(
      () => document.querySelector('.uchat')?.getAttribute('data-ws-status') !== 'connected',
      { timeout: 10_000 },
    );
    const missed = [`Missed A ${Date.now()}`, `Missed B ${Date.now()}`, `Missed C ${Date.now()}`];
    for (const body of missed) {
      const res = await apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/messages`, {
        method: 'POST',
        token: teacher.token,
        orgId,
        jsonBody: { body },
      });
      assert.equal(res.status, 201, res.text);
    }
    await studentCtx.context.setOffline(false);
    await studentCtx.page.waitForFunction(
      () => document.querySelector('.uchat')?.getAttribute('data-ws-status') === 'connected',
      { timeout: 20_000 },
    );
    for (const body of missed) {
      await studentCtx.page
        .locator('.uchat__msg-body')
        .getByText(body, { exact: true })
        .waitFor({ timeout: 15_000 });
      assert.equal(
        await studentCtx.page.locator('.uchat__msg-body').getByText(body, { exact: true }).count(),
        1,
        `Reconnect duplicated the missed message: ${body}`,
      );
    }

    // 2c. Message search loads the target page and highlights the found message.
    const mobileSearch = Number(process.env.E2E_VIEWPORT_WIDTH || 1366) <= 767;
    if (mobileSearch) {
      await teacherCtx.page.getByTestId('header-search-trigger').click();
    }
    const searchRoot = mobileSearch
      ? teacherCtx.page.locator('.uchat__mobile-search')
      : teacherCtx.page.locator('.uchat__sidebar');
    const searchInput = teacherCtx.page.locator('#uchat-search');
    const query = 'History scroll 10';
    await searchInput.fill(query);
    const searchHit = searchRoot
      .locator('.chat-message-search-results')
      .getByRole('button')
      .filter({ hasText: query });
    await searchHit.waitFor({ timeout: 10_000 });
    await searchHit.click();
    await teacherCtx.page
      .locator('.uchat__msg--highlighted .uchat__msg-body')
      .getByText(query, { exact: true })
      .waitFor({ timeout: 10_000 });
    if (mobileSearch) {
      assert.equal(await searchInput.inputValue(), '', 'Opening a message must clear mobile search');
      assert.ok(
        await teacherCtx.page.getByTestId('header-search-trigger').evaluate(button =>
          button === document.activeElement && !button.closest('[inert]')),
        'Opening a result in the current room must close search and restore header focus',
      );
    } else {
      await searchInput.fill('');
    }

    await teacherCtx.context.setOffline(true);
    await teacherCtx.page.waitForFunction(() => navigator.onLine === false);
    const queued = `Queued R4 ${Date.now()}`;
    await teacherCtx.page.locator('.uchat__composer textarea').fill(queued);
    await teacherCtx.page.locator('.uchat__composer textarea').press('Enter');
    await teacherCtx.page.locator('.uchat__msg-body').getByText(queued, { exact: true }).waitFor();
    await teacherCtx.context.setOffline(false);
    await studentCtx.page.locator('.uchat__msg-body').getByText(queued, { exact: true }).waitFor();
    assert.equal(
      await studentCtx.page.locator('.uchat__msg-body').getByText(queued, { exact: true }).count(),
      1,
    );

    // 3. Idempotent retry (clientKey) without duplicates
    const ck = `p15b-idem-${Date.now()}`;
    const sendRetry = () =>
      apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/messages`, {
        method: 'POST',
        token: teacher.token,
        orgId,
        jsonBody: { body: 'Idempotent ping', clientKey: ck },
      });
    const [m1, m2] = await Promise.all([sendRetry(), sendRetry()]);
    assert.equal(m1.status, 201, m1.text);
    assert.equal(m2.status, 201, m2.text);
    assert.equal(m1.json.data.id, m2.json.data.id, 'Duplicate message created on retry');

    // 4. Publish and preview in Student Documents, then pass those verified bytes to Media.
    // The fixture hands over the bytes explicitly. Room access does not grant access to private Storage.
    const documentName = 'student-notes.txt';
    const documentBytes = await publishAndPreviewStudentDocument(
      studentCtx.page, documentName, Buffer.from(`PLATFORM_15_B student document ${nonce}`),
    );
    await navigateClientSide(studentCtx.page, `/student/messages/${groupRoom.id}`);
    await studentCtx.page.locator('.uchat__composer textarea').waitFor();
    const docId = await uploadMedia(
      apiCtx,
      teacher.token,
      orgId,
      'document',
      documentName,
      'text/plain',
      documentBytes,
    );
    const docMsgRes = await apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/messages`, {
      method: 'POST',
      token: teacher.token,
      orgId,
      jsonBody: { kind: 'file', mediaAssetId: docId, body: 'Attached doc' },
    });
    assert.equal(docMsgRes.status, 201, `docMsg failed: ${docMsgRes.text}`);

    const voiceId = await uploadMedia(
      apiCtx,
      teacher.token,
      orgId,
      'voice',
      'voice.wav',
      'audio/wav',
      testVoice(),
    );
    const voiceMsgRes = await apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/messages`, {
      method: 'POST',
      token: teacher.token,
      orgId,
      jsonBody: { kind: 'voice', mediaAssetId: voiceId },
    });
    assert.equal(voiceMsgRes.status, 201, `voiceMsg failed: ${voiceMsgRes.text}`);

    await studentCtx.page
      .locator('.uchat__msg-body')
      .getByText('Attached doc')
      .waitFor({ timeout: 10_000 });

    const composer = teacherCtx.page.locator('.uchat__composer');
    await composer.evaluate((target) => {
      const transfer = new DataTransfer();
      transfer.items.add(new File(['R4 drag one'], 'r4-drag-one.txt', { type: 'text/plain' }));
      transfer.items.add(new File(['R4 drag two'], 'r4-drag-two.txt', { type: 'text/plain' }));
      target.dispatchEvent(
        new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: transfer }),
      );
      const clipboard = new DataTransfer();
      clipboard.items.add(new File(['R4 clipboard'], 'r4-paste.txt', { type: 'text/plain' }));
      target.querySelector('textarea').dispatchEvent(
        new ClipboardEvent('paste', {
          bubbles: true,
          cancelable: true,
          clipboardData: clipboard,
        }),
      );
    });
    await studentCtx.page.getByText('r4-drag-one.txt', { exact: true }).waitFor();
    await studentCtx.page.getByText('r4-drag-two.txt', { exact: true }).waitFor();
    await studentCtx.page.getByText('r4-paste.txt', { exact: true }).waitFor();

    // 5. Edit & Delete message
    const sentId = m1.json.data.id;
    const editRes = await apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/messages/${sentId}`, {
      method: 'PUT',
      token: teacher.token,
      orgId,
      jsonBody: { body: 'Edited ping' },
    });
    assert.equal(editRes.status, 200);
    await studentCtx.page
      .locator('.uchat__msg-body')
      .getByText('Edited ping')
      .waitFor({ timeout: 10_000 });

    const delRes = await apiReq(
      apiCtx,
      `/api/chat/rooms/${groupRoom.id}/messages/${sentId}?mode=for_all`,
      {
        method: 'DELETE',
        token: teacher.token,
        orgId,
      },
    );
    assert.equal(delRes.status, 200);

    // 6. Education ACL on addMember (unlinked student2 -> 403), remove student1, re-add student1 -> 200, then remove student1
    const deniedAddRes = await apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/members`, {
      method: 'POST',
      token: teacher.token,
      orgId,
      jsonBody: { personId: student2.personId },
    });
    assert.equal(
      deniedAddRes.status,
      403,
      `Expected 403 chat_context_denied for unlinked student2: ${deniedAddRes.text}`,
    );

    const grant = (role) =>
      apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/members/${student1.personId}`, {
        method: 'PUT',
        token: teacher.token,
        orgId,
        jsonBody: { role },
      });
    assert.equal((await grant('readonly')).status, 200);
    const blockedWrite = await apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/messages`, {
      method: 'POST',
      token: student1.token,
      orgId,
      jsonBody: { body: 'Readonly write' },
    });
    assert.equal(blockedWrite.status, 403);
    assert.equal((await grant('member')).status, 200);

    const ticket = await apiReq(apiCtx, `/api/media/${docId}/playback`, {
      token: student1.token,
      orgId,
    });
    assert.equal(ticket.status, 200, ticket.text);
    const mediaUrl = new URL(ticket.json.data.url, BACKEND_URL);
    const expiresAt = Date.parse(ticket.json.data.expiresAt);
    assert.ok(expiresAt > Date.now(), 'Media returned a ticket without a future expiry');
    const stream = await apiCtx.get(mediaUrl.href);
    assert.equal(stream.status(), 200);
    const attachmentBytes = await stream.body();
    assert.deepEqual(attachmentBytes, documentBytes, 'The Media attachment changed the Documents bytes');
    assert.equal(digest(attachmentBytes), digest(documentBytes));

    // A person can own a Media asset independently of any chat room. Sending it still needs room access.
    const studentDraftId = await uploadMedia(
      apiCtx, student1.token, orgId, 'document', 'student-private-draft.txt', 'text/plain',
      Buffer.from('Student-owned draft not shared with the room'),
    );

    const foreignDocTicket = await apiReq(apiCtx, `/api/media/${docId}/playback`, {
      token: student1.token,
      orgId: orgB,
    });
    assert.ok(
      [403, 404].includes(foreignDocTicket.status),
      'Attachment playback crossed the organization boundary',
    );

    const rem1Res = await apiReq(
      apiCtx,
      `/api/chat/rooms/${groupRoom.id}/members/${student1.personId}`,
      {
        method: 'DELETE',
        token: teacher.token,
        orgId,
      },
    );
    assert.equal(rem1Res.status, 200, `removeMember failed: ${rem1Res.text}`);

    const addRes = await apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/members`, {
      method: 'POST',
      token: teacher.token,
      orgId,
      jsonBody: { personId: student1.personId },
    });
    assert.equal(addRes.status, 200, `addMember failed: ${addRes.text}`);

    const remRes = await apiReq(
      apiCtx,
      `/api/chat/rooms/${groupRoom.id}/members/${student1.personId}`,
      {
        method: 'DELETE',
        token: teacher.token,
        orgId,
      },
    );
    assert.equal(remRes.status, 200, `removeMember failed: ${remRes.text}`);

    const forbiddenMsgs = await apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/messages`, {
      token: student1.token,
      orgId,
    });
    assert.equal(forbiddenMsgs.status, 404, 'Removed member still had access to room messages');

    const forbiddenTicket = await apiReq(apiCtx, `/api/media/${docId}/playback`, {
      token: student1.token,
      orgId,
    });
    assert.ok([403, 404].includes(forbiddenTicket.status), 'Removed member received a new playback ticket');
    const forbiddenAttachment = await apiReq(apiCtx, `/api/chat/rooms/${groupRoom.id}/messages`, {
      method: 'POST',
      token: student1.token,
      orgId,
      jsonBody: { kind: 'file', mediaAssetId: studentDraftId, body: 'Attachment after removal' },
    });
    assert.equal(forbiddenAttachment.status, 404, 'Removed member could publish an attachment in the room');

    assert.ok(Date.now() < expiresAt, 'Playback ticket expired before revocation could be tested');
    const deniedStream = await apiCtx.get(mediaUrl.href);
    assert.ok([403, 404].includes(deniedStream.status()), 'An unexpired playback ticket bypassed room revocation');
    const ownerTicket = await apiReq(apiCtx, `/api/media/${docId}/playback`, {
      token: teacher.token,
      orgId,
    });
    assert.equal(ownerTicket.status, 200, 'Room removal revoked the asset owner’s access as well');

    const ownDocuments = await apiReq(apiCtx, `/api/storage/files/versions?path=${encodeURIComponent(documentName)}`, {
      token: student1.token,
      orgId,
    });
    assert.equal(ownDocuments.status, 200, 'Room removal affected the student’s private Documents');
    assert.deepEqual(ownDocuments.json.data.items.map(({ version, sha256 }) => ({ version, sha256 })), [
      { version: 1, sha256: digest(documentBytes) },
    ]);

    // 7. Reconnect check: reload student page / reconnect WS
    const refreshedRooms = studentCtx.page.waitForResponse(response =>
      response.request().method() === 'GET' && new URL(response.url()).pathname === '/api/chat/rooms');
    await studentCtx.page.reload({ waitUntil: 'domcontentloaded' });
    const roomList = await refreshedRooms;
    assert.equal(roomList.status(), 200, 'The same browser session must restore after reload');
    assert.ok(!(await roomList.json()).data.items.some((room) => room.id === groupRoom.id),
      'Removed room returned by the restored session');
    await studentCtx.page.locator('.uchat[data-ws-status="connected"]').waitFor();
    assert.equal(
      await studentCtx.page.getByText(groupRoom.title).count(),
      0,
      'Removed member still sees revoked room after reconnect',
    );

    const legacy = runFixture('legacy-message-count', nonce);
    assert.equal(legacy.count, 0, 'Legacy message table remained in the schema');

    // 9. Logout tears down the session and the realtime connection, and Messenger requires a new login.
    await teacherCtx.page.locator('.uchat[data-ws-status="connected"]').waitFor();
    const liveSockets = teacherSockets.filter(socket => !socket.isClosed());
    assert.equal(liveSockets.length, 1, 'Messenger shares one active Realtime connection');
    await Promise.all([
      liveSockets[0].waitForEvent('close'),
      signOutCore(teacherCtx.page),
    ]);
    const postLogoutStatus = await teacherCtx.page.evaluate(async (organization) => {
      const response = await fetch('/api/chat/rooms', {
        headers: { 'X-Platform-Organization': organization },
        credentials: 'include',
      });
      return response.status;
    }, orgId);
    assert.ok(
      [401, 403].includes(postLogoutStatus),
      `Messenger APIs stayed authorized after logout: ${postLogoutStatus}`,
    );
    await teacherCtx.page.goto(`${FRONTEND_URL}/chat`, { waitUntil: 'domcontentloaded' });
    await teacherCtx.page.waitForURL((u) => u.pathname.includes('login'), { timeout: 15_000 });

    console.log('PLATFORM_22_R4_MESSENGER_E2E_PASS');
  } finally {
    await teacherCtx?.context?.close().catch(() => undefined);
    await studentCtx?.context?.close().catch(() => undefined);
    await browser.close();
    await apiCtx.dispose();
    if (nonce) runFixture('cleanup', nonce);
  }
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
