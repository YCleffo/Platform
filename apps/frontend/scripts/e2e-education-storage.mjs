import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';
import { setTimeout as delay } from 'node:timers/promises';
import { navigateClientSide, selectDropdown, studentDocumentInput } from './e2e-support.mjs';

const resource = 'storage';
const signed = (url) => [...url.searchParams.keys()].some((key) => key.toLowerCase() === 'x-amz-signature');
const digest = (bytes) => createHash('sha256').update(bytes).digest('hex');
const completeRoute = '**/api/storage/transfers/*/complete';

async function holdTransfer(page, method) {
  const entered = Promise.withResolvers();
  const released = Promise.withResolvers();
  let intercepted = false;
  const handler = async (route) => {
    if (route.request().method() !== method) return route.fallback();
    intercepted = true;
    entered.resolve();
    await released.promise;
    await route.abort('failed').catch(() => {});
  };
  await page.route(signed, handler);
  const reserved = page.waitForResponse((response) =>
    response.request().method() === 'POST'
    && new URL(response.url()).pathname === '/api/storage/transfers',
  );
  // Teardown must preserve the original failure if the browser closes before reservation.
  reserved.catch(() => {});
  return {
    async wait() {
      const response = await reserved;
      assert.equal(response.status(), 200, `Storage reservation failed before signed ${method}`);
      let timer;
      try {
        await Promise.race([
          entered.promise,
          new Promise((_, reject) => { timer = setTimeout(() => reject(new Error(`Signed S3 ${method} did not start`)), 15000); }),
        ]);
      } finally {
        clearTimeout(timer);
      }
    },
    async release() {
      released.resolve();
      // On a reservation failure or late reply the route stays fail-closed until teardown.
      if (intercepted) await page.unroute(signed, handler);
    },
  };
}

async function withObjectStoreOffline(check, verifyWritable) {
  const docker = (...args) => execFileSync('docker', args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], timeout: 15000 }).trim();
  const inspect = (container, format) => JSON.parse(docker('inspect', '--type', 'container', '--format', format, container));
  const core = process.env.CORE_TEST_CONTAINER;
  const storage = process.env.E2E_STORAGE_TEST_CONTAINER;
  assert.ok(core && storage && !core.startsWith('-') && !storage.startsWith('-'), 'The isolated Core and SeaweedFS test containers must be specified');
  const coreLabels = inspect(core, '{{json .Config.Labels}}');
  const storageLabels = inspect(storage, '{{json .Config.Labels}}');
  const project = coreLabels['com.docker.compose.project'];
  assert.ok(project && project !== 'platform' && project === process.env.COMPOSE_PROJECT_NAME
    && storageLabels['com.docker.compose.project'] === project);
  assert.equal(coreLabels['com.docker.compose.service'], 'backend-test');
  assert.equal(storageLabels['com.docker.compose.service'], 'seaweedfs-test');
  const networkId = (container) => inspect(container, '{{json .NetworkSettings.Networks}}')[`${project}_test_net`]?.NetworkID;
  const network = networkId(core);
  assert.ok(network && networkId(storage) === network, 'Storage must belong to the isolated Core network');
  const ports = inspect(storage, '{{json .NetworkSettings.Ports}}')['8333/tcp'];
  assert.ok(ports?.length === 1 && ports[0].HostIp === '127.0.0.1', 'Expected one loopback S3 publication');
  const objectOrigin = `http://127.0.0.1:${ports[0].HostPort}`;
  const health = () => docker('inspect', '--type', 'container', '--format', '{{.State.Health.Status}}', storage);
  assert.equal(health(), 'healthy');
  let outageFailure;
  try {
    docker('stop', '--time', '3', storage);
    await check();
  } catch (failure) {
    outageFailure = failure;
  }
  try {
    docker('start', storage);
    const deadline = Date.now() + 45000;
    while (Date.now() < deadline && health() !== 'healthy') await delay(500);
    assert.equal(health(), 'healthy', 'SeaweedFS test service did not recover');
    await verifyWritable(objectOrigin);
  } catch (recoveryFailure) {
    if (outageFailure) {
      throw new AggregateError([outageFailure, recoveryFailure], 'Storage outage and recovery both failed');
    }
    throw recoveryFailure;
  }
  if (outageFailure) throw outageFailure;
}

function signatureDeadline(url) {
  const query = new URL(url).searchParams;
  const date = /^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z$/.exec(query.get('X-Amz-Date') ?? '');
  assert.ok(date, 'S3 test request has no signed timestamp');
  const seconds = Number(query.get('X-Amz-Expires'));
  assert.ok(Number.isSafeInteger(seconds) && seconds > 0 && seconds <= 120, 'S3 expiry test requires a TTL no longer than 120 seconds');
  const [, year, month, day, hour, minute, second] = date;
  return Date.parse(`${year}-${month}-${day}T${hour}:${minute}:${second}Z`) + seconds * 1000;
}

export async function verifyStorageRecovery({ student, organizationId, otherOrganizationId, switchOrganizationId, openStudent, setQuota }) {
  const { page, api } = student;
  await navigateClientSide(page, '/student/documents');
  // The organization selector also exists on the outgoing page. Wait for the
  // document uploader to mount before interacting with the current layout.
  await studentDocumentInput(page).waitFor();
  const versions = async (name) => (await api(`/files/versions?path=${encodeURIComponent(name)}`, { resource })).items;
  const files = async () => (await api('/files?offset=0', { resource })).items;
  const row = (name, view = page) => view.locator('.app-item-list__row').filter({ hasText: name });
  const retry = (name) => page.getByRole('button', { name: `Повторить загрузку ${name}`, exact: true });
  const chooseFile = async (name, buffer, view = page) => {
    await studentDocumentInput(view).setInputFiles({ name, buffer, mimeType: 'application/octet-stream' });
  };
  const downloadButton = (name) => row(name).getByRole('button', { name: 'Скачать', exact: true });
  async function selectOrganization(view, id) {
    const select = view.locator('#education-student-organization');
    await select.waitFor();
    await selectDropdown(view, 'education-student-organization', id);
    await studentDocumentInput(view).waitFor();
  }
  async function download(name, expected) {
    const [downloaded] = await Promise.all([page.waitForEvent('download'), downloadButton(name).click()]);
    const bytes = readFileSync(await downloaded.path());
    assert.deepEqual(bytes, expected);
    assert.equal(digest(bytes), digest(expected));
  }
  async function publish(name, trigger) {
    const [complete] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST'
        && /^\/api\/storage\/transfers\/[^/]+\/complete$/.test(new URL(response.url()).pathname)),
      trigger(),
    ]);
    assert.equal(complete.status(), 200, 'Core did not acknowledge the file publication');
    assert.equal((await complete.json()).data.status, 'confirmed');
    await row(name).waitFor();
  }
  const name = 'frontend07-recovery.bin';
  const original = Buffer.from([0, 1, 127, 255, 9, 0]);
  const replacement = Buffer.from('confirmed replacement');
  const stale = Buffer.from('stale writing client');

  async function verifyWritable(objectOrigin) {
    const path = 'object-store-write-probe.bin';
    const bytes = Buffer.from('isolated Storage readiness probe');
    const ticket = await api('/tickets', {
      resource, method: 'POST', status: 201,
      body: { path, purpose: 'upload', expectedSize: bytes.length, expectedSha256: digest(bytes) },
    });
    const transfer = await api('/transfers', {
      resource, method: 'POST', body: { ticketId: ticket.id, token: ticket.token },
    });
    const abort = () => api(`/transfers/${transfer.id}/abort`, { resource, method: 'POST', body: {} });
    try {
      const put = transfer.request;
      assert.equal(put?.method, 'PUT');
      assert.ok(new URL(put.url).origin === objectOrigin && signed(new URL(put.url)), 'Probe must use the isolated signed Storage endpoint');
      const deadline = Date.now() + 45000;
      let lastStatus;
      do {
        const response = await fetch(put.url, {
          method: 'PUT', headers: put.headers, body: bytes,
          redirect: 'manual', signal: AbortSignal.timeout(3000),
        }).catch(() => null);
        lastStatus = response?.status;
        await response?.body?.cancel();
        if (response?.ok) break;
        assert.ok(lastStatus === undefined || lastStatus >= 500, `Signed write readiness probe was rejected: HTTP ${lastStatus}`);
        await delay(500);
      } while (Date.now() < deadline);
      assert.ok(lastStatus >= 200 && lastStatus < 300, 'SeaweedFS did not accept a signed write through Core Storage');
      assert.ok(!(await files()).some((file) => file.path === path), 'A staging write must not publish a file');
    } finally {
      assert.equal((await abort()).status, 'aborted');
      assert.equal((await abort()).status, 'aborted');
    }
  }

  await selectOrganization(page, organizationId);
  try {
    await publish(name, () => chooseFile(name, original));
  } catch (error) {
    const message = await page.locator('main .app-feedback-error[role="alert"]').first().textContent({ timeout: 1500 }).catch(() => '');
    throw new Error(`Initial signed upload did not publish${message ? ` (${message})` : ''}.`, { cause: error });
  }
  const selectedFile = (await files()).find(entry=>entry.path===name);
  assert.ok(selectedFile?.id);
  const [switched] = await Promise.all([
    page.waitForResponse(response =>
      new URL(response.url()).pathname === '/api/storage/files' &&
      response.request().method() === 'GET' &&
      response.request().headers()['x-platform-organization'] === switchOrganizationId),
    selectOrganization(page, switchOrganizationId),
  ]);
  assert.equal(switched.status(), 200);
  await row(name).waitFor({ state: 'hidden' });
  await navigateClientSide(page, '/search?category=documents&scope=all&q='+encodeURIComponent(name));
  const fileResult=page.getByTestId('search-result-item').filter({hasText:name});
  await fileResult.waitFor();
  const link=new URL(await fileResult.getAttribute('href'),page.url());
  assert.equal(link.pathname,'/student/documents');
  assert.equal(link.searchParams.get('fileId'),selectedFile.id);
  assert.equal(link.searchParams.get('workspaceOrg'),organizationId);
  const [opened]=await Promise.all([
    page.waitForResponse(response=>new URL(response.url()).pathname==='/api/storage/files/'+selectedFile.id),
    fileResult.click(),
  ]);
  assert.equal(opened.status(),200);
  assert.equal(opened.request().headers()['x-platform-organization'], organizationId);
  const preview=page.getByRole('dialog').filter({has:page.getByRole('heading',{name})});
  await preview.waitFor();
  await page.keyboard.press('Escape');
  await preview.waitFor({state:'hidden'});
  await page.waitForURL(url => !url.searchParams.has('fileId') && url.searchParams.get('workspaceOrg') === organizationId);
  const first = (await versions(name))[0];
  assert.equal(first.sha256, digest(original));
  await download(name, original);
  for (const width of [393, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: 852 });
    await downloadButton(name).waitFor();
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), `Document view overflows at ${width}px`);
  }
  await page.setViewportSize({ width: 393, height: 852 });

  const canceledName = 'cancelled-upload.bin';
  const heldUpload = await holdTransfer(page, 'PUT');
  try {
    await chooseFile(canceledName, replacement);
    await heldUpload.wait();
    const [completedAbort] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST'
        && /^\/api\/storage\/transfers\/[^/]+\/abort$/.test(new URL(response.url()).pathname)),
      page.locator('.app-dropzone').getByRole('button', { name: 'Отменить передачу', exact: true }).click(),
    ]);
    assert.ok(completedAbort.ok(), 'Core did not acknowledge upload cancellation');
    assert.equal((await completedAbort.json()).data.status, 'aborted');
    assert.ok(!(await files()).some((file) => file.path === canceledName));
  } finally {
    await heldUpload.release();
  }

  const heldDownload = await holdTransfer(page, 'GET');
  let prematureDownload = false;
  const recordDownload = () => { prematureDownload = true; };
  page.on('download', recordDownload);
  const progress = page
    .getByRole('progressbar', { name: 'Скачивание', exact: true })
    .and(page.locator('#document-download-progress'));
  try {
    await downloadButton(name).click();
    await heldDownload.wait();
    await progress.waitFor();
    assert.equal(await progress.getAttribute('aria-valuenow'), '0');
    assert.equal(await progress.getAttribute('aria-valuemax'), String(original.length));
    await page.getByRole('button', { name: 'Отменить передачу', exact: true }).click();
    await page.locator('#document-download-progress').waitFor({ state: 'hidden' });
  } finally {
    await heldDownload.release();
    page.off('download', recordDownload);
  }
  assert.equal(prematureDownload, false);
  await download(name, original);

  const networkName = 'network-retry.bin';
  const networkFailure = async (route) => route.request().method() === 'PUT' ? route.abort('internetdisconnected') : route.fallback();
  await page.route(signed, networkFailure);
  try {
    await chooseFile(networkName, original);
    await retry(networkName).waitFor();
    assert.ok(!(await files()).some((file) => file.path === networkName));
  } finally {
    await page.unroute(signed, networkFailure);
  }
  await publish(networkName, () => retry(networkName).click());
  assert.equal((await versions(networkName))[0].sha256, digest(original));
  console.log('Storage A–D verified against Core and SeaweedFS, including all four viewports.');

  const outageName = 'object-store-outage.bin';
  await withObjectStoreOffline(async () => {
    await chooseFile(outageName, replacement);
    await retry(outageName).waitFor();
    assert.ok(!(await files()).some((file) => file.path === outageName));
    assert.equal((await files()).find((file) => file.path === name).sha256, digest(original));
  }, verifyWritable);
  await download(name, original);
  await publish(outageName, () => retry(outageName).click()).catch(async (error) => {
    const message = await page.locator('main .app-feedback-error[role="alert"]').first()
      .textContent({ timeout: 1500 }).catch(() => '');
    throw new Error(`Upload did not recover after the S3 restart${message ? ` (${message})` : ''}.`, { cause: error });
  });
  await download(outageName, replacement);
  assert.deepEqual((await versions(outageName)).map((version) => version.sha256), [digest(replacement)]);

  const space = await api('/space', { resource });
  assert.equal(setQuota(space.totalBytes).updated, true);
  try {
    const quotaDenied = page.waitForResponse((response) => response.status() === 409
      && response.request().method() === 'POST'
      && new URL(response.url()).pathname.startsWith('/api/storage/'));
    await chooseFile('quota-rejected.bin', replacement);
    assert.equal((await (await quotaDenied).json()).error.meta.storageCode, 'quota_exceeded');
    await retry('quota-rejected.bin').waitFor();
    assert.ok(!(await files()).some((file) => file.path === 'quota-rejected.bin'));
  } finally {
    assert.equal(setQuota(space.maxBytes).updated, true);
  }

  const expiry = Promise.withResolvers();
  let waitingOnExpiry = false;
  const delayedSignedGet = async (route) => {
    if (waitingOnExpiry || route.request().method() !== 'GET') return route.fallback();
    waitingOnExpiry = true;
    let deadline;
    try {
      deadline = signatureDeadline(route.request().url());
    } catch (error) {
      expiry.reject(error);
      await route.abort('failed');
      return;
    }
    try {
      await delay(Math.max(0, deadline - Date.now() + 1400));
      const expired = await route.fetch({ timeout: 15000, maxRedirects: 0 });
      assert.equal(expired.status(), 403, 'SeaweedFS accepted an expired signature');
      await route.fulfill({ response: expired });
      expiry.resolve();
    } catch {
      expiry.reject(new Error('Could not deliver the expired signed GET to SeaweedFS'));
      await route.abort('failed').catch(() => {});
    }
  };
  await page.route(signed, delayedSignedGet);
  const renewed = page.waitForResponse((response) => response.ok() && /^\/api\/storage\/transfers\/[^/]+\/refresh$/.test(new URL(response.url()).pathname), { timeout: 140000 });
  try {
    const [renewedDownload] = await Promise.all([
      page.waitForEvent('download', { timeout: 140000 }), expiry.promise, renewed,
      downloadButton(name).click(),
    ]);
    assert.deepEqual(readFileSync(await renewedDownload.path()), original);
  } finally {
    await page.unroute(signed, delayedSignedGet);
  }
  console.log('Storage E–G verified against an unavailable service, exhausted quota and real signed-URL expiry.');

  let transferPath;
  const droppedReceipt = Promise.withResolvers();
  const reconciled = page.waitForResponse((response) => transferPath
    && response.request().method() === 'GET'
    && new URL(response.url()).pathname === `/api/storage${transferPath.replace('/complete', '')}`);
  // Preserve a specific server/transport failure if the browser closes before reconciliation.
  reconciled.catch(() => {});
  droppedReceipt.promise.catch(() => {});
  await page.route(completeRoute, async (route) => {
    transferPath = new URL(route.request().url()).pathname.replace('/api/storage', '');
    try {
      const response = await route.fetch({ timeout: 15_000 });
      assert.equal(response.status(), 200, 'Lost-receipt fixture must first get a successful real Core confirmation');
      assert.equal((await response.json()).data.status, 'confirmed');
      await route.abort('failed');
      droppedReceipt.resolve();
    } catch (error) {
      droppedReceipt.reject(error);
      await route.abort('failed').catch(() => {});
    }
  }, { times: 1 });
  await chooseFile(name, replacement);
  await page
    .getByRole('dialog')
    .getByRole('button', { name: 'Загрузить файл', exact: true })
    .click();
  const [, receipt] = await Promise.all([droppedReceipt.promise, reconciled]);
  assert.equal(receipt.status(), 200, 'Client could not read the durable upload state after losing the receipt');
  assert.equal((await receipt.json()).data.status, 'confirmed');
  assert.ok(transferPath, 'A real successful complete is required before dropping its response');
  const intact = await versions(name);
  assert.equal(intact.length, 2);
  assert.equal(intact[0].sha256, digest(replacement));
  await downloadButton(name).waitFor({ state: 'visible' });
  await download(name, replacement);
  const repeated = await api(transferPath, { method: 'POST', resource, body: {} });
  assert.equal(repeated.status, 'confirmed');
  assert.deepEqual(await versions(name), intact);

  const peer = await openStudent();
  await selectOrganization(peer.page, organizationId);
  const confirmConflict = Promise.withResolvers();
  const releaseConflict = Promise.withResolvers();
  const delayedComplete = async (route) => {
    confirmConflict.resolve();
    await releaseConflict.promise;
    await route.continue().catch(() => {});
  };
  await page.route(completeRoute, delayedComplete, { times: 1 });
  try {
    await chooseFile(name, stale);
    await page
      .getByRole('dialog')
      .getByRole('button', { name: 'Загрузить файл', exact: true })
      .click();
    await Promise.race([confirmConflict.promise, retry(name).waitFor().then(() => assert.fail('Stale upload failed before reaching completion'))]);
    await row(name, peer.page).getByRole('button', { name: `Действия для ${name}`, exact: true }).click();
    await peer.page.getByRole('menuitem', { name: 'История версий', exact: true }).click();
    const version = peer.page.getByRole('dialog', { name: 'История версий' })
      .locator('li').filter({ has: peer.page.getByText(`Версия ${first.version}`, { exact: true }) });
    const restored = peer.page.waitForResponse((response) => new URL(response.url()).pathname === '/api/storage/files/restore');
    await version.getByRole('button', { name: 'Восстановить версию' }).click();
    await peer.page
      .getByRole('dialog', { name: 'Восстановить версию' })
      .getByRole('button', { name: 'Восстановить версию', exact: true })
      .click();
    assert.ok((await restored).ok());
    const conflict = page.waitForResponse((response) => response.status() === 409 && new URL(response.url()).pathname.endsWith('/complete'));
    releaseConflict.resolve();
    await conflict;
    await retry(name).waitFor();
    assert.equal((await files()).find((file) => file.path === name).sha256, digest(original));
    assert.ok(!(await versions(name)).some((version) => version.sha256 === digest(stale)));
    await download(name, original);
  } finally {
    releaseConflict.resolve();
    await peer.page.context().close();
  }

  const switchName = 'scope-switch.bin';
  const switching = await holdTransfer(page, 'PUT');
  try {
    await chooseFile(switchName, replacement);
    await switching.wait();
    await selectOrganization(page, switchOrganizationId);
    await row(name).waitFor({ state: 'hidden' });
    assert.deepEqual((await api('/files?offset=0', { resource, organizationId: switchOrganizationId })).items, []);
    assert.equal(await retry(switchName).count(), 0);
  } finally {
    await switching.release();
  }
  await selectOrganization(page, organizationId);
  await row(name).waitFor();
  assert.ok(!(await files()).some((file) => file.path === switchName));

  const logoutName = 'interrupted-by-logout.bin';
  const loggingOut = await holdTransfer(page, 'PUT');
  try {
    await chooseFile(logoutName, replacement);
    await loggingOut.wait();
    const logout = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === '/api/auth/logout');
    await page.getByRole('button', { name: 'Открыть меню', exact: true }).click();
    await page.getByRole('dialog', { name: 'Меню', exact: true }).getByRole('button', { name: 'Выйти', exact: true }).click();
    assert.ok((await logout).ok(), 'Core did not acknowledge logout');
    await row(name).waitFor({ state: 'hidden' });
    await page.locator('#document-transfer-progress').waitFor({ state: 'hidden' });
  } finally {
    await loggingOut.release();
  }
  await student.signIn('/student/documents');
  await selectOrganization(page, organizationId);
  assert.ok(!(await files()).some((file) => file.path === logoutName));
  await api('/files?offset=0', { resource, organizationId: otherOrganizationId, status: [403, 404] });

  const reloadName = 'interrupted-by-reload.bin';
  const interrupted = await holdTransfer(page, 'PUT');
  try {
    await chooseFile(reloadName, replacement);
    await interrupted.wait();
    await student.reopen();
    await selectOrganization(page, organizationId);
    assert.ok(!(await files()).some((file) => file.path === reloadName));
  } finally {
    await interrupted.release();
  }
  await publish(reloadName, () => chooseFile(reloadName, replacement));
  await download(reloadName, replacement);
  const beforeTrash = await versions(reloadName);
  const toast = page.locator('.app-toast').filter({ hasText: 'Файл перемещён в корзину' });
  async function moveToTrash() {
    await row(reloadName).getByRole('button', { name: `Действия для ${reloadName}`, exact: true }).click();
    await page.getByRole('menuitem', { name: 'Удалить', exact: true }).click();
    const acknowledged = page.waitForResponse((response) =>
      response.request().method() === 'DELETE' && new URL(response.url()).pathname === '/api/storage/files');
    await page.getByRole('dialog', { name: 'Удалить' }).getByRole('button', { name: 'Удалить', exact: true }).click();
    const response = await acknowledged;
    assert.equal(response.status(), 200);
    const { trashItemId } = (await response.json()).data;
    assert.ok(trashItemId, 'Core must acknowledge the canonical Workspace Trash item');
    await toast.waitFor();
    await row(reloadName).waitFor({ state: 'hidden' });
    return trashItemId;
  }
  const trashId = await moveToTrash();
  assert.ok(await toast.getByRole('button', { name: 'Закрыть уведомление', exact: true }).isVisible());
  const restoredFromToast = page.waitForResponse((response) =>
    response.request().method() === 'POST' && new URL(response.url()).pathname === `/api/workspace/trash/${trashId}/restore`);
  await toast.getByRole('button', { name: 'Отменить', exact: true }).click();
  assert.ok((await restoredFromToast).ok());
  await row(reloadName).waitFor();
  assert.deepEqual(await versions(reloadName), beforeTrash);
  await download(reloadName, replacement);

  const persistentTrashId = await moveToTrash();
  await toast.waitFor({ state: 'hidden', timeout: 15_000 });
  assert.ok(!(await files()).some((file) => file.path === reloadName));
  const [trashed] = await Promise.all([
    page.waitForResponse((candidate) =>
      candidate.request().method() === 'GET' && new URL(candidate.url()).pathname === '/api/workspace/trash'),
    page.getByRole('main').getByRole('link', { name: 'Корзина', exact: true }).click(),
  ]);
  assert.ok(trashed.ok(), 'Trash must remain accessible after Undo expires');
  assert.ok((await trashed.json()).data.items.some((item) => item.id === persistentTrashId));
  await page.getByTestId('trash-item').filter({ hasText: reloadName }).waitFor();
  mkdirSync('screenshots/education-real', { recursive: true });
  await page.screenshot({ path: 'screenshots/education-real/storage-recovery.png', animations: 'disabled' });
  console.log('Verified signed S3 bytes, cancellation, retry, quota, ambiguous completion, stale conflict, organization changes and recoverable Workspace Trash with Undo and expiry.');
}
