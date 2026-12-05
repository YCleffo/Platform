// Universal Messenger browser acceptance: Two-User Realtime Chat, Group Chat, Member Add/Remove,
// Attachments, Voice Message, Edit, Delete, Reconnect & Retry without Duplicates, Historical Migration Check.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { request as pwRequest } from 'playwright';
import { launchBrowser, navigateClientSide } from './e2e-support.mjs';
import { requireLegacyCoreRuntime } from './legacy-core-e2e-runtime.mjs';

const {
  backendUrl: BACKEND_URL,
  frontendUrl: FRONTEND_URL,
  fixture: runFixture,
} = await requireLegacyCoreRuntime('tests/e2e/platform12-workspace-fixture.php');

async function apiReq(
  apiCtx,
  urlPath,
  { method = 'GET', token, orgId, jsonBody, rawBody, headers = {} } = {},
) {
  const hdrs = { Accept: 'application/json', ...headers };
  if (token) hdrs.Authorization = `Bearer ${token}`;
  if (orgId)
    hdrs[
      urlPath.startsWith('/api/chat/') ? 'X-Platform-Organization' : 'X-Education-Organization'
    ] = orgId;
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
  const context = await browser.newContext({
    viewport: { width: 1366, height: 840 },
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
  const sha256 = createHash('sha256').update(bytes).digest('hex');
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
  const { nonce, orgA: orgId, teacher, student1, student2 } = fixture;
  assert.ok(orgId, 'Missing orgA in fixture');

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
    await teacherCtx.page.locator('.uchat__ws-pill .uchat__dot--online').waitFor();
    await studentCtx.page.locator('.uchat__ws-pill .uchat__dot--online').waitFor();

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
    await jump.click();
    await teacherCtx.page.waitForFunction(() => {
      const element = document.querySelector('.uchat__messages');
      return element && element.scrollHeight - element.scrollTop - element.clientHeight < 4;
    });
    await teacherCtx.page.locator('.uchat__jump').waitFor({ state: 'detached' });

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

    // 4. Attachment & Voice message via Media Foundation
    const docId = await uploadMedia(
      apiCtx,
      teacher.token,
      orgId,
      'document',
      'notes.txt',
      'text/plain',
      Buffer.from('PLATFORM_15_B attachment'),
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
    assert.equal((await apiCtx.get(mediaUrl.href)).status(), 200);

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

    const deniedStream = await apiCtx.get(mediaUrl.href);
    assert.ok([403, 404].includes(deniedStream.status()), 'Revoked attachment ticket still worked');

    // 7. Reconnect check: reload student page / reconnect WS
    await studentCtx.page.reload({ waitUntil: 'domcontentloaded' });
    await relogin(studentCtx.page, student1, '/student/messages');
    await studentCtx.page.waitForTimeout(800);
    assert.equal(
      await studentCtx.page.getByText(groupRoom.title).count(),
      0,
      'Removed member still sees revoked room after reconnect',
    );

    const legacy = runFixture('legacy-message-count', nonce);
    assert.equal(legacy.count, 0, 'Legacy message table remained in the schema');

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
