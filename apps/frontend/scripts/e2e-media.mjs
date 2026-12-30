import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdir, writeFile } from 'node:fs/promises';
import { once } from 'node:events';
import { createServer as createHttpServer } from 'node:http';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { createServer } from 'vite';
import vue from '@vitejs/plugin-vue';
import { redactBrowserFailure, selectDropdown } from './e2e-support.mjs';
import { viewerFixtureData } from './fixtures/file-viewer-data.mjs';

const root = fileURLToPath(new URL('../', import.meta.url));
const vite = await createServer({
  root,
  configFile: false,
  cacheDir: fileURLToPath(new URL('../node_modules/.cache/platform-media-e2e/', import.meta.url)),
  optimizeDeps: { include: ['pdfjs-dist', '@zip.js/zip.js'] },
  plugins: [
    vue(),
    {
      name: 'media-e2e-page',
      configureServer(server) {
        server.middlewares.use(async (req, res, next) => {
          if (!req.url?.startsWith('/__media-e2e/')) return next();
          const html = await server.transformIndexHtml(
            req.url,
            '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head><body><div id="app"></div><script type="module" src="/scripts/fixtures/media-engine.ts"></script></body></html>',
          );
          res.setHeader('content-type', 'text/html');
          res.end(html);
        });
      },
    },
  ],
  resolve: { alias: { '@': fileURLToPath(new URL('../src', import.meta.url)) } },
  server: { middlewareMode: true, hmr: false, watch: null },
});

function wav(seconds) {
  const count = seconds * 8000;
  const bytes = Buffer.alloc(44 + count * 2);
  bytes.write('RIFF', 0);
  bytes.writeUInt32LE(bytes.length - 8, 4);
  bytes.write('WAVEfmt ', 8);
  bytes.writeUInt32LE(16, 16);
  bytes.writeUInt16LE(1, 20);
  bytes.writeUInt16LE(1, 22);
  bytes.writeUInt32LE(8000, 24);
  bytes.writeUInt32LE(16000, 28);
  bytes.writeUInt16LE(2, 32);
  bytes.writeUInt16LE(16, 34);
  bytes.write('data', 36);
  bytes.writeUInt32LE(count * 2, 40);
  for (let i = 0; i < count; i++)
    bytes.writeInt16LE(Math.round(1000 * Math.sin(i / 8)), 44 + i * 2);
  return bytes;
}

async function serveMedia(route, bytes, type) {
  const headers = { 'content-type': type, 'accept-ranges': 'bytes', 'cache-control': 'no-store' };
  if (new URL(route.request().url()).searchParams.get('download') === '1') {
    headers['content-disposition'] = 'attachment; filename="viewer-download"';
  }
  const range = /^bytes=(\d+)-(\d*)$/.exec(route.request().headers().range ?? '');
  if (!range) return route.fulfill({ status: 200, headers, body: bytes });
  const start = Number(range[1]);
  const end = range[2] ? Math.min(Number(range[2]), bytes.length - 1) : bytes.length - 1;
  if (start > end)
    return route.fulfill({
      status: 416,
      headers: { ...headers, 'content-range': `bytes */${bytes.length}` },
    });
  return route.fulfill({
    status: 206,
    headers: { ...headers, 'content-range': `bytes ${start}-${end}/${bytes.length}` },
    body: bytes.subarray(start, end + 1),
  });
}

const audio = wav(6);
const when = '2026-12-02T00:00:00Z';
const room = {
  id: 'room',
  title: 'Media room',
  roomType: 'group',
  canWrite: true,
  myRole: 'owner',
  members: [],
  unreadCount: 0,
  lastActivityAt: when,
  createdAt: when,
};
const voiceMessages = ['first', 'second'].map((id) => ({
  id,
  roomId: room.id,
  senderPersonId: 'person',
  senderName: 'Media tester',
  kind: 'voice',
  mediaAssetId: id,
  createdAt: when,
  reactions: [],
  metadata: {},
  media: {
    id,
    kind: 'voice',
    name: `${id} voice`,
    mime: 'audio/wav',
    size: audio.length,
    duration: 6,
    status: 'READY',
  },
}));
const noteMessage = {
  ...voiceMessages[0],
  id: 'note',
  kind: 'video_note',
  mediaAssetId: 'note',
  media: {
    ...voiceMessages[0].media,
    id: 'note',
    kind: 'video_note',
    mime: 'video/webm',
    name: 'Video note',
  },
};
const assets = [
  {
    id: 'video',
    kind: 'video',
    originalName: 'Storage clip.webm',
    originalMime: 'video/webm',
    durationSeconds: 6,
  },
  {
    id: 'music',
    kind: 'audio',
    originalName: 'Storage track.wav',
    originalMime: 'audio/wav',
    durationSeconds: 6,
  },
].map((asset) => ({
  ...asset,
  status: 'READY',
  createdAt: when,
  sizeBytes: audio.length,
  metadata: {},
}));

for (const [id, [bytes, mime, name]] of Object.entries(viewerFixtureData)) {
  assets.push({
    id,
    kind: mime.startsWith('image/') ? 'image' : 'document',
    originalName: name,
    originalMime: mime,
    ...(mime.startsWith('image/') ? { thumbnailUrl: `/fixture-thumb/${id}` } : {}),
    status: 'READY',
    createdAt: when,
    sizeBytes: bytes.length,
    metadata: {},
  });
}
const fileMessages = ['gallery-a', 'gallery-b'].map((id) => {
  const [bytes, mime, name] = viewerFixtureData[id];
  return {
    ...voiceMessages[0],
    id,
    kind: 'image',
    mediaAssetId: id,
    media: { id, kind: 'image', name, mime, size: bytes.length, status: 'READY' },
  };
});

const fixtureServer = createHttpServer(vite.middlewares);
let browser;
try {
  fixtureServer.listen(0, '127.0.0.1');
  await once(fixtureServer, 'listening');
  const address = fixtureServer.address();
  assert.ok(address && typeof address !== 'string');
  browser = await chromium.launch({ args: ['--autoplay-policy=no-user-gesture-required'] });
  const page = await browser.newPage({
    viewport: { width: 390, height: 844 },
    hasTouch: true,
    reducedMotion: 'reduce',
  });
  const errors = [];
  const tickets = new Map();
  const rangeRequests = [];
  const pdfRanges = [];
  const foreignRequests = [];
  const ok = (route, data) => route.fulfill({ json: { status: 'success', data } });
  let video = Buffer.alloc(0);
  page.setDefaultTimeout(30000);
  page.on('request', (request) => {
    if (new URL(request.url()).hostname === 'third-party.invalid')
      foreignRequests.push(request.url());
  });
  page.on('pageerror', (error) => errors.push(redactBrowserFailure(error.message)));
  const diagnostics = [];
  page.on('console', (message) => {
    if (message.type() === 'error') diagnostics.push(redactBrowserFailure(message.text()));
  });
  page.on('response', (response) => {
    if (response.status() >= 400) diagnostics.push(response.status() + ' ' + redactBrowserFailure(response.url()));
  });
  page.on('requestfailed', (request) =>
    diagnostics.push(redactBrowserFailure(request.url() + ' ' + request.failure()?.errorText)),
  );
  await page.addInitScript(() => localStorage.setItem('platform.locale', 'en'));
  await page.route('https://media-fixture.test/activity.wav', (route) =>
    serveMedia(route, audio, 'audio/wav'),
  );
  await page.route('**/fixture-thumb/*', (route) => {
    const id = new URL(route.request().url()).pathname.split('/').at(-1);
    const [body, contentType] = viewerFixtureData[id];
    return route.fulfill({ contentType, body });
  });
  await page.route(
    (url) => url.pathname.startsWith('/api/'),
    async (route) => {
      const { pathname, searchParams } = new URL(route.request().url());
      const playback = /^\/api\/media\/([^/]+)\/playback$/.exec(pathname);
      const stream = /^\/api\/media\/stream\/([^/]+)$/.exec(pathname);
      if (playback) {
        const id = playback[1];
        const count = (tickets.get(id) ?? 0) + 1;
        tickets.set(id, count);
        return ok(route, {
          url: `/api/media/stream/${id}?ticket=${count}`,
          durationSeconds: 6,
          expiresAt: new Date(Date.now() + 3600000).toISOString(),
        });
      }
      if (stream) {
        const id = stream[1];
        rangeRequests.push(route.request().headers().range);
        if (id === 'first' && searchParams.get('ticket') === '1')
          return route.fulfill({ status: 401 });
        if (viewerFixtureData[id]) {
          if (id === 'pdf') {
            pdfRanges.push(route.request().headers().range);
            if (searchParams.get('ticket') === '1') return route.fulfill({ status: 401 });
          }
          const [bytes, mime] = viewerFixtureData[id];
          return serveMedia(route, bytes, mime);
        }
        const isVideo = id === 'video' || id === 'note';
        return serveMedia(route, isVideo ? video : audio, isVideo ? 'video/webm' : 'audio/wav');
      }
      if (pathname === '/api/chat/rooms') return ok(route, { items: [room], hasMore: false });
      if (pathname === '/api/chat/rooms/room') return ok(route, room);
      if (pathname === '/api/chat/rooms/room/messages')
        return ok(route, {
          items: [noteMessage, ...[...voiceMessages].reverse(), ...fileMessages],
          hasMore: false,
        });
      if (pathname === '/api/media') {
        const offset = Number(searchParams.get('offset') ?? 0);
        const limit = Number(searchParams.get('limit') ?? 25);
        const key = searchParams.get('sort') ?? 'date';
        const field = { date: 'createdAt', name: 'originalName', kind: 'kind', size: 'sizeBytes' }[key];
        const direction = searchParams.get('direction') === 'asc' ? 1 : -1;
        const sorted = [...assets].sort((a, b) =>
          direction * (key === 'size' ? a[field] - b[field] : a[field].localeCompare(b[field], 'en')),
        );
        return ok(route, {
          items: sorted.slice(offset, offset + limit),
          total: assets.length,
          fileCount: assets.length,
          totalBytes: assets.reduce((sum, asset) => sum + asset.sizeBytes, 0),
          folders: [],
          offset,
          limit,
        });
      }
      if (pathname.includes('/homework/files/') && pathname.endsWith('/transfer')) {
        return ok(route, {
          sizeBytes: audio.length,
          sha256: createHash('sha256').update(audio).digest('hex'),
          mime: 'audio/wav',
          request: {
            url: new URL('/fixture-homework.wav', route.request().url()).href,
            method: 'GET',
            headers: {},
            expiresAt: new Date(Date.now() + 3600000).toISOString(),
          },
        });
      }
      return ok(route, {});
    },
  );
  await page.route('**/fixture-homework.wav', (route) => serveMedia(route, audio, 'audio/wav'));

  await page.goto(`http://127.0.0.1:${address.port}/__media-e2e/messenger`, {
    waitUntil: 'commit',
  });
  const mini = page.getByTestId('global-mini-player');
  const controls = mini.getByRole('button');
  const inlineVoice = page.locator('.app-voice-message-player');
  async function checkGeometry(width, selector, density = 'spacious') {
    await page.setViewportSize({ width, height: 844 });
    await page.evaluate((value) => {
      const key = 'platform.appearance.v1';
      localStorage.setItem(key, JSON.stringify({ density: value, fontScale: 1.4, animations: false }));
      window.dispatchEvent(new StorageEvent('storage', { key }));
    }, density);
    await page.waitForFunction(
      (value) =>
        document.documentElement.dataset.density === value &&
        getComputedStyle(document.documentElement).getPropertyValue('--ui-font-scale').trim() === '1.4',
      density,
    );
    await page.evaluate(() => document.fonts.ready);
    const overflowing = await page.locator(selector).evaluateAll((nodes) =>
      nodes.filter((element) => element.scrollWidth > element.clientWidth + 1)
        .map((element) => element.className),
    );
    assert.deepEqual(overflowing, [], `Elements overflow at ${width}px, ${density} and 140% text`);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);
  }
  await inlineVoice
    .first()
    .waitFor()
    .catch(async (error) => {
      console.error(
        'Media fixture did not render',
        errors,
        diagnostics,
        await page.locator('body').innerText(),
      );
      throw error;
    });
  assert.equal(await inlineVoice.count(), 2);
  const initialViewport = page.viewportSize();
  const initialAppearance = await page.evaluate(() => localStorage.getItem('platform.appearance.v1'));
  async function restoreAppearance() {
    await page.evaluate((previous) => {
      const key = 'platform.appearance.v1';
      if (previous === null) localStorage.removeItem(key);
      else localStorage.setItem(key, previous);
      window.dispatchEvent(new StorageEvent('storage', { key }));
    }, initialAppearance);
    await page.setViewportSize(initialViewport);
  }
  await checkGeometry(320, '.app-audio-player, .app-audio-player__meta, .app-audio-waveform');
  // The compact players can both be visible at the bottom of a tall phone.
  // Scroll the timeline itself so the jump control has a real destination.
  await page.setViewportSize({ width: 320, height: 568 });
  const timeline = page.locator('.uchat__timeline > .uchat__scroller');
  await inlineVoice.first().scrollIntoViewIfNeeded();
  await timeline.evaluate(el => el.scrollTo({ top: 0, behavior: 'instant' }));
  const jump = page.locator('.uchat__jump');
  await jump.waitFor();
  assert.ok(await timeline.evaluate((el) =>
    el.clientWidth >= el.parentElement.clientWidth - 1,
  ), 'Jump to latest must not shrink messages or media controls');
  await jump.click();
  await jump.waitFor({ state: 'detached' });
  assert.ok(await timeline.evaluate(el => el.scrollHeight - el.scrollTop - el.clientHeight <= 1));
  await restoreAppearance();
  assert.equal(await page.evaluate(() => document.documentElement.dataset.theme), 'light');
  assert.ok(
    ['first', 'second', 'note', 'pdf'].every((id) => !tickets.has(id)),
    'rendering messages must not issue playback tickets for playback or documents',
  );
  await inlineVoice.first().getByRole('button', { name: 'Play', exact: true }).click();
  await page.waitForFunction(() => {
    const audio = document.querySelector('audio[hidden]');
    return audio && !audio.paused && audio.currentTime > 0.1;
  });
  assert.equal(tickets.get('first'), 2);
  assert.equal(tickets.has('second'), false);
  assert.ok(rangeRequests.some((header) => header?.startsWith('bytes=')));
  assert.equal(await page.evaluate(() => navigator.mediaSession.metadata.title), 'first voice');
  await inlineVoice.first().getByRole('button', { name: 'Pause', exact: true }).waitFor();

  await page.getByRole('link', { name: 'Other section' }).click();
  await mini.waitFor();
  await mini.getByRole('button', { name: 'Expand player' }).click();
  await mini.getByRole('button', { name: /^Speed / }).waitFor();
  await selectDropdown(page, 'mini-player-speed', '2');
  await mini.getByRole('slider', { name: 'Volume' }).fill('0.4');
  await mini.getByRole('slider', { name: 'Seek' }).fill('5.8');
  await page.waitForFunction(() => {
    const audio = document.querySelector('audio[hidden]');
    return navigator.mediaSession.metadata?.title === 'second voice'
      && audio?.currentSrc.includes('/api/media/stream/second?')
      && audio.readyState >= HTMLMediaElement.HAVE_METADATA;
  });
  assert.equal(tickets.get('second'), 1);
  assert.equal(await page.evaluate(() => document.querySelector('audio[hidden]').volume), 0.4);
  assert.equal(await page.evaluate(() => document.querySelector('audio[hidden]').playbackRate), 2);
  await controls.getByText('Repeat off', { exact: true }).click();
  await mini.getByRole('button', { name: 'Repeat queue' }).waitFor();
  await mini.getByRole('button', { name: 'Shuffle' }).click();
  assert.equal(
    await mini.getByRole('button', { name: 'Shuffle' }).getAttribute('aria-pressed'),
    'true',
  );
  await mini.getByRole('button', { name: 'Previous' }).click();
  await page.waitForFunction(() => navigator.mediaSession.metadata?.title === 'first voice');
  await selectDropdown(page, 'mini-player-speed', '0.5');
  await mini.getByRole('button', { name: 'Speed 0.5×', exact: true }).waitFor();

  await page.getByRole('link', { name: 'Messenger' }).click();
  await inlineVoice.first().getByRole('button', { name: 'Pause', exact: true }).waitFor();
  await page.getByRole('button', { name: 'Switch organization' }).click();
  await mini.waitFor({ state: 'detached' });
  assert.equal(await page.evaluate(() => navigator.mediaSession.metadata), null);

  video = Buffer.from(
    await page.evaluate(async () => {
      const canvas = document.createElement('canvas');
      canvas.width = 160;
      canvas.height = 90;
      const context = canvas.getContext('2d');
      const stream = canvas.captureStream(20);
      const recorder = new MediaRecorder(stream, { mimeType: 'video/webm;codecs=vp8' });
      const chunks = [];
      recorder.ondataavailable = (event) => chunks.push(event.data);
      const done = new Promise((resolve) => {
        recorder.onstop = resolve;
      });
      recorder.start();
      let frame = 0;
      const timer = setInterval(() => {
        context.fillStyle = frame++ % 2 ? 'darkcyan' : 'navy';
        context.fillRect(0, 0, 160, 90);
      }, 50);
      await new Promise((resolve) => setTimeout(resolve, 2200));
      recorder.stop();
      await done;
      clearInterval(timer);
      stream.getTracks().forEach((track) => track.stop());
      return [...new Uint8Array(await new Blob(chunks).arrayBuffer())];
    }),
  );
  assert.ok(video.length > 1000);

  const inlineNote = page.locator('.app-video-note-player');
  await inlineNote.getByRole('button', { name: 'Play', exact: true }).click();
  await inlineNote.locator('.app-global-media-video').waitFor();
  await page.waitForFunction(
    () => document.querySelector('.app-global-media-video')?.currentTime > 0.1,
  );
  assert.equal(tickets.get('note'), 1);
  await mini.getByRole('button', { name: 'Close', exact: true }).click();

  await page.getByRole('link', { name: 'Storage' }).click();
  await page.getByTestId('drive-view-list').click();
  const driveRows = page.getByTestId('drive-file-row');
  const driveFile = (name, action = 'Preview') =>
    driveRows.getByRole('button', { name: `${action} ${name}`, exact: true });
  const mobileViewport = page.viewportSize();
  await page.setViewportSize({ width: 1440, height: 900 });
  const thumbnail = driveRows
    .filter({ has: page.getByRole('button', { name: 'Preview Picture A.png', exact: true }) })
    .locator('.app-file-summary img');
  await thumbnail.waitFor();
  await thumbnail.evaluate((image) => image.decode());
  assert.ok(await thumbnail.evaluate((image) => image.naturalWidth > 0));
  const fileNameHeading = page.getByRole('columnheader', { name: 'Name' });
  const sortByName = page.waitForResponse((response) => {
    const { pathname, searchParams } = new URL(response.url());
    return (
      pathname === '/api/media' &&
      searchParams.get('sort') === 'name' &&
      searchParams.get('direction') === 'asc'
    );
  });
  await fileNameHeading.getByRole('button').click();
  await sortByName;
  const names = assets.map(({ originalName }) => originalName).sort((a, b) => a.localeCompare(b, 'en'));
  await driveRows.first().getByText(names[0], { exact: true }).waitFor();
  assert.equal(await fileNameHeading.getAttribute('aria-sort'), 'ascending');
  assert.deepEqual(await driveRows.locator('strong').allTextContents(), names);
  await page.getByRole('button', { name: 'Select', exact: true }).click();
  await driveRows.nth(1).getByRole('checkbox').click();
  await driveRows.nth(4).getByRole('checkbox').click({ modifiers: ['Shift'] });
  assert.deepEqual(
    await driveRows.getByRole('checkbox').evaluateAll((boxes) => boxes.map((box) => box.checked)),
    assets.map((_, index) => index >= 1 && index <= 4),
  );
  await page.getByRole('button', { name: 'Exit selection mode', exact: true }).click();
  await driveRows.getByRole('checkbox').first().waitFor({ state: 'hidden' });
  const audioRow = driveRows.filter({ hasText: 'Storage track.wav' });
  assert.equal(await audioRow.getByRole('button').count(), 2);
  await audioRow.getByRole('button', { name: 'Actions for Storage track.wav', exact: true }).click();
  const fileMenu = page.getByRole('menu');
  for (const name of ['Preview', 'Download', 'Rename file', 'Trash items']) {
    await fileMenu.getByRole('menuitem', { name, exact: true }).waitFor();
  }
  const driveDownload = page.waitForEvent('download');
  await fileMenu.getByRole('menuitem', { name: 'Download', exact: true }).click();
  assert.equal((await driveDownload).suggestedFilename(), 'Storage track.wav');
  await fileMenu.waitFor({ state: 'hidden' });
  await page.setViewportSize(mobileViewport);
  await driveFile('Storage clip.webm').click();
  const dialog = page.getByRole('dialog');
  const openActions = async (name = 'File actions') => {
    const trigger = dialog.getByRole('button', { name, exact: true });
    await trigger.click();
    const menu = dialog.getByRole('menu', { name, exact: true });
    await menu.waitFor();
    return menu;
  };
  const useAction = async (name, role = 'menuitem') => {
    const menu = await openActions();
    await menu.getByRole(role, { name, exact: true }).click();
    await menu.waitFor({ state: 'hidden' });
  };
  const useZoomAction = async (percent, name) => {
    const menu = await openActions();
    const zoomLabel = `Zoom (${percent}%)`;
    await menu.getByRole('menuitem', { name: zoomLabel, exact: true }).click();
    const zoom = dialog.getByRole('menu', { name: zoomLabel, exact: true });
    await zoom.getByRole('menuitem', { name, exact: true }).click();
    await zoom.waitFor({ state: 'hidden' });
  };
  await dialog.locator('.app-video-player').waitFor();
  await checkGeometry(320, '.app-video-player, .app-video-player__controls');
  await restoreAppearance();
  await dialog.getByRole('button', { name: 'Play', exact: true }).click();
  await dialog.locator('.app-global-media-video').waitFor();
  await page.waitForFunction(
    () => document.querySelector('.app-global-media-video')?.currentTime > 0.1,
  );
  await page.evaluate(() => {
    window.fixtureVideo = document.querySelector('.app-global-media-video');
  });
  const fullscreen = dialog.getByRole('button', { name: 'Fullscreen', exact: true });
  await fullscreen.click();
  await page.waitForFunction(() => Boolean(document.fullscreenElement));
  await dialog.getByRole('button', { name: 'Exit fullscreen' }).click();
  await page.waitForFunction(() => !document.fullscreenElement);
  const supportsPip = await page.evaluate(() => document.pictureInPictureEnabled);
  if (supportsPip) {
    await dialog.getByRole('button', { name: 'Picture-in-Picture' }).click();
    await page.waitForFunction(() => document.pictureInPictureElement === window.fixtureVideo);
  }
  await dialog.getByRole('button', { name: 'Close', exact: true }).click();
  await mini.getByRole('button', { name: 'Expand player' }).click();
  await mini.locator('.app-global-media-video').waitFor();
  assert.ok(
    await page.evaluate(
      () => document.querySelector('.app-global-media-video') === window.fixtureVideo,
    ),
  );
  assert.equal(tickets.get('video'), 1);
  assert.ok(await page.evaluate(() => !window.fixtureVideo.paused));
  if (supportsPip)
    assert.ok(await page.evaluate(() => document.pictureInPictureElement === window.fixtureVideo));
  await mini.getByRole('button', { name: 'Close', exact: true }).click();

  await page.getByRole('link', { name: 'Activity' }).click();
  await page
    .locator('.app-audio-player')
    .getByRole('button', { name: 'Play', exact: true })
    .click();
  await page.waitForFunction(() => navigator.mediaSession.metadata?.title === 'Listening exercise');
  await page.getByRole('link', { name: 'Education' }).click();
  await mini.waitFor();
  await page.getByRole('button', { name: 'Preview' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Play', exact: true }).click();
  await page.waitForFunction(() => navigator.mediaSession.metadata?.title === 'Homework audio.wav');
  await page.waitForFunction(() =>
    document.querySelector('audio[hidden]')?.currentSrc.startsWith('blob:'),
  );
  await page.getByRole('dialog').getByRole('button', { name: 'Close', exact: true }).click();
  await page.getByRole('link', { name: 'Other section' }).click();
  await mini.waitFor();
  await page.getByRole('link', { name: 'Messenger' }).click();
  await page.getByRole('button', { name: 'Preview Picture A.png' }).click();
  await dialog.getByRole('heading', { name: 'Picture A.png' }).waitFor();
  const stage = dialog.locator('.app-media-carousel__stage');
  await stage.getByRole('img').waitFor();
  await stage.focus();
  await page.keyboard.press('ArrowRight');
  await dialog.getByRole('heading', { name: 'Picture B.png' }).waitFor();
  const carouselZoom = dialog.getByRole('button', { name: 'Reset zoom', exact: true });
  await dialog.getByRole('button', { name: 'Zoom in', exact: true }).click();
  await dialog.getByText('125%', { exact: true }).waitFor();
  await dialog.getByRole('button', { name: 'Rotate', exact: true }).click();
  assert.match(await stage.getByRole('img').getAttribute('style'), /rotate\(90deg\)/);
  await carouselZoom.click();
  const touch = await page.context().newCDPSession(page);
  const position = await stage.boundingBox();
  assert.ok(position);
  const x = Math.round(position.x + position.width / 2);
  const y = Math.round(position.y + position.height / 2);
  const dispatch = (type, points) =>
    touch.send('Input.dispatchTouchEvent', {
      type,
      touchPoints: points.map((point, id) => ({ x: point, y, id })),
    });
  await dispatch('touchStart', [x + 60]);
  await dispatch('touchMove', [x - 60]);
  await dispatch('touchEnd', []);
  await dialog.getByRole('heading', { name: 'Picture A.png' }).waitFor();
  await dispatch('touchStart', [x - 30, x + 30]);
  await dispatch('touchMove', [x - 75, x + 75]);
  await dispatch('touchEnd', []);
  assert.ok(parseInt(await carouselZoom.innerText(), 10) > 100);
  await touch.detach();
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  assert.equal(
    await page
      .getByRole('button', { name: 'Preview Picture A.png' })
      .evaluate((el) => el === document.activeElement),
    true,
  );
  await page.getByRole('link', { name: 'Storage' }).click();
  await page.getByTestId('drive-view-list').click();

  const viewerViewport = page.viewportSize();
  await page.setViewportSize({ width: 320, height: viewerViewport.height });
  await driveFile('Range document.pdf').waitFor();
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 320);
  const openFile = async (name) => {
    await driveFile(name).click();
    await dialog.getByRole('heading', { name }).waitFor();
  };
  const choose = async (id) => {
    const menu = await openActions();
    await menu.getByRole('menuitem', { name: 'File', exact: true }).click();
    const files = dialog.getByRole('menu', { name: 'File', exact: true });
    await files.getByRole('menuitemradio', { name: viewerFixtureData[id][2], exact: true }).click();
    await files.waitFor({ state: 'hidden' });
  };
  await openFile('Range document.pdf');
  await dialog
    .locator('canvas')
    .waitFor()
    .catch(async (error) => {
      console.error('PDF fixture did not render', {
        errors,
        diagnostics,
        pdfRanges,
        dialog: await dialog.innerText(),
      });
      throw error;
    });
  await dialog.getByText('Page 1 of 2', { exact: true }).waitFor();
  const headerActions = dialog.getByRole('button', { name: 'File actions', exact: true });
  const beforeReading = await headerActions.boundingBox();
  assert.equal(await dialog.getByRole('button').count(), 2, 'Only the overflow menu and close button stay visible');
  await useAction('Find text', 'menuitemcheckbox');
  const field = dialog.getByRole('searchbox');
  await field.fill('independent search phrase');
  assert.equal((await headerActions.boundingBox()).y, beforeReading.y, 'Opening search keeps the actions in place');
  await field.press('Enter');
  await dialog.getByText('Page 2 of 2', { exact: true }).waitFor();
  await dialog.getByText('Match 1 of 1', { exact: true }).waitFor();
  await field.press('Escape');
  assert.ok(await dialog.isVisible());
  assert.ok(await headerActions.evaluate(el => el === document.activeElement));
  const afterReading = await headerActions.boundingBox();
  assert.equal(afterReading.x, beforeReading.x);
  assert.equal(afterReading.y, beforeReading.y);
  await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
  await useAction('Copy text');
  await dialog.getByText('Text copied', { exact: true }).waitFor({ state: 'attached' });
  assert.match(
    await page.evaluate(() => navigator.clipboard.readText()),
    /Independent search phrase/,
  );
  assert.equal(tickets.get('pdf'), 2);
  assert.ok(pdfRanges.length >= 3 && pdfRanges.every((value) => value?.startsWith('bytes=')));
  const pdfDownload = page.waitForEvent('download');
  await useAction('Download');
  assert.ok((await pdfDownload).suggestedFilename());
  const pagesMenu = await openActions();
  await pagesMenu.getByRole('menuitem', { name: 'Pages', exact: true }).click();
  await dialog.getByRole('menu', { name: 'Pages', exact: true }).getByRole('menuitem', { name: 'Go to page', exact: true }).click();
  const pageField = dialog.getByRole('spinbutton', { name: 'Go to page', exact: true });
  await pageField.fill('1');
  await pageField.press('Enter');
  await dialog.getByText('Page 1 of 2', { exact: true }).waitFor();
  await useZoomAction(100, 'Zoom in');
  await dialog.getByText('125%', { exact: true }).waitFor();
  const documentViewport = dialog.locator('.document-canvas');
  await page.waitForFunction(() => {
    const viewport = document.querySelector('.document-canvas');
    return viewport && viewport.scrollWidth > viewport.clientWidth;
  });
  assert.notEqual(await documentViewport.evaluate(el => getComputedStyle(el).scrollbarWidth), 'none');
  await documentViewport.press('ArrowRight');
  await page.waitForFunction(() => document.querySelector('.document-canvas').scrollLeft > 0);
  await dialog.getByText('Page 1 of 2', { exact: true }).waitFor();
  await documentViewport.press('PageDown');
  await dialog.getByText('Page 2 of 2', { exact: true }).waitFor();
  await documentViewport.press('PageUp');
  await dialog.getByText('Page 1 of 2', { exact: true }).waitFor();
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1), false);
  await mkdir('screenshots/file-viewer-e2e', { recursive: true });
  await page.screenshot({ path: 'screenshots/file-viewer-e2e/pdf-mobile.png' });
  await openActions();
  await page.screenshot({ path: 'screenshots/file-viewer-e2e/pdf-actions-mobile.png' });
  await page.keyboard.press('Escape');

  await choose('word');
  await dialog.getByRole('heading', { name: 'Word preview', exact: true }).waitFor();
  await dialog.locator('.document-office__bold').filter({ hasText: 'Bold text' }).waitFor();
  await dialog.getByRole('cell', { name: 'Word table cell' }).waitFor();
  await choose('sheet');
  await dialog.getByRole('cell', { name: 'Safe sheet cell' }).waitFor();
  const sharedCells = dialog.getByRole('cell', { name: 'Shared sheet cell' });
  await sharedCells.last().waitFor();
  assert.equal(await sharedCells.count(), 2);
  await dialog.getByRole('cell', { name: '42' }).waitFor();
  await choose('slides');
  await dialog.getByText('First slide', { exact: true }).waitFor();
  await choose('code');
  await dialog.getByText(/<img src=x onerror=/).waitFor();
  assert.equal(await dialog.locator('iframe, .document-code img').count(), 0);
  assert.ok((await dialog.locator('.document-code .literal').count()) > 0);
  assert.equal(await dialog.locator('.document-code__line').count(), 4);
  const wrappedCode = dialog.locator('.document-code--wrap');
  await wrappedCode.waitFor();
  await useAction('Wrap lines', 'menuitemcheckbox');
  await wrappedCode.waitFor({ state: 'detached' });
  await useAction('Wrap lines', 'menuitemcheckbox');
  await wrappedCode.waitFor();
  assert.equal(await dialog.locator('.document-code').evaluate((el) => el.scrollWidth > el.clientWidth + 1), false);
  await choose('unsupported');
  await dialog
    .getByText('Preview is not available for this file type. You can download it to view.', {
      exact: true,
    })
    .waitFor();
  assert.equal(tickets.has('unsupported'), false);
  await choose('empty');
  await dialog.getByText('No displayable content', { exact: true }).waitFor();
  await choose('corrupt');
  await dialog
    .getByRole('alert')
    .getByText(/damaged/)
    .waitFor();
  await dialog.getByRole('button', { name: 'Close', exact: true }).click();
  assert.equal(await page.evaluate(() => window.fileViewerScript), undefined);
  assert.deepEqual(foreignRequests, []);
  await page.setViewportSize(viewerViewport);

  await page.getByRole('link', { name: 'Activity' }).click();
  await page.getByRole('button', { name: 'Preview', exact: true }).click();
  await dialog.getByRole('heading', { name: 'Listening exercise' }).waitFor();
  await dialog.getByRole('button', { name: 'Close', exact: true }).click();
  await page.getByRole('link', { name: 'Carousel' }).click();
  await page.setViewportSize({ width: 320, height: 844 });
  const inlineCarousel = page.getByRole('region', { name: 'Gallery' });
  const inlineStage = inlineCarousel.locator('.app-media-carousel__stage');
  await inlineStage.getByRole('img', { name: 'Inline picture A.png' }).waitFor();
  const inlineFrame = await inlineStage.boundingBox();
  assert.ok(inlineFrame);
  const inlineCenter = {
    x: Math.round(inlineFrame.x + inlineFrame.width / 2),
    y: Math.round(inlineFrame.y + inlineFrame.height / 2),
  };
  await page.touchscreen.tap(inlineCenter.x, inlineCenter.y);
  await page.touchscreen.tap(inlineCenter.x, inlineCenter.y);
  const inlineZoom = inlineCarousel.getByRole('button', { name: 'Reset zoom', exact: true });
  assert.equal(await inlineZoom.innerText(), '200%');
  await inlineZoom.click();
  assert.equal(await inlineCarousel.getByRole('button', { name: 'Previous', exact: true }).isDisabled(), true);
  assert.equal(await inlineCarousel.locator('video').count(), 0);
  await inlineCarousel.getByRole('button', { name: 'Next', exact: true }).click();
  assert.equal(await inlineCarousel.locator('output').innerText(), '2 / 3');
  await inlineCarousel.getByRole('button', { name: 'Play', exact: true }).click();
  await page.waitForFunction(() => {
    const video = document.querySelector('.app-media-carousel .app-global-media-video');
    return video && !video.paused && video.currentTime > 0;
  });
  await inlineCarousel.getByRole('button', { name: 'Next', exact: true }).click();
  await inlineStage.getByRole('img', { name: 'Inline picture B.png' }).waitFor();
  await page.waitForFunction(() => document.querySelector('.app-global-media-video')?.paused);
  assert.equal(await inlineCarousel.getByRole('button', { name: 'Next', exact: true }).isDisabled(), true);
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 320);
  await page.evaluate(() => Object.defineProperty(document, 'fullscreenEnabled', { configurable: true, value: false }));
  await inlineCarousel.getByRole('button', { name: 'Fullscreen', exact: true }).click();
  await dialog.getByRole('img', { name: 'Inline picture B.png' }).waitFor();
  await dialog.getByRole('button', { name: 'Exit fullscreen', exact: true }).click();
  await dialog.waitFor({ state: 'hidden' });
  await inlineStage.getByRole('img', { name: 'Inline picture B.png' }).waitFor();
  await page.evaluate(() => Reflect.deleteProperty(document, 'fullscreenEnabled'));
  await page.setViewportSize(viewerViewport);

  await page.getByRole('link', { name: 'Other section' }).click();
  await page.getByRole('button', { name: 'Russian dark theme' }).click();
  await mini.getByRole('button', { name: 'Развернуть плеер' }).click();
  assert.ok(await page.evaluate(() => document.documentElement.dataset.theme === 'dark'));
  await page.getByRole('link', { name: 'Storage' }).click();
  await page.getByTestId('drive-view-list').click();
  await mini.getByRole('button', { name: 'Свернуть плеер' }).click();
  await driveFile('Source.json', 'Предпросмотр').click();
  const ruActions = await openActions('Действия с файлом');
  await ruActions.getByRole('menuitem', { name: 'Копировать текст', exact: true }).waitFor();
  await page.keyboard.press('Escape');
  await page.screenshot({ path: 'screenshots/file-viewer-e2e/dark-ru.png' });
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  await mini.getByRole('button', { name: 'Развернуть плеер' }).click();
  const box = await mini.boundingBox();
  assert.ok(box && box.x >= 0 && box.x + box.width <= 390 && box.y >= 0);
  await page.setViewportSize({ width: 1440, height: 900 });
  const desktop = await mini.boundingBox();
  assert.ok(desktop && desktop.x >= 0 && desktop.x + desktop.width <= 1440);
  await page.getByRole('button', { name: 'Sign out fixture' }).click();
  await mini.waitFor({ state: 'detached' });
  assert.equal(await page.evaluate(() => navigator.mediaSession.metadata), null);
  assert.equal(
    await page.evaluate(() => document.querySelector('audio[hidden]').getAttribute('src')),
    null,
  );
  await page.getByRole('link', { name: 'Training' }).click();
  const cells = page.locator('.uact-mem__grid button');
  await cells.last().waitFor();
  assert.equal(await cells.count(), 36);
  await cells.last().click();
  assert.equal(await cells.last().getAttribute('aria-pressed'), 'true');
  assert.ok(await cells.last().getAttribute('aria-label'));
  const chartData = page.locator('.app-time-series').getByRole('button', { expanded: false });
  await chartData.click();
  await page.locator('.app-time-series__list').getByRole('listitem').first().waitFor();
  await page.locator('.uact-arena__input').fill('полупрофессионально');
  const scope = '.uact-arena__viewport, .uact-arena__results, .app-metric-card__value, .app-time-series, .uact-mem';
  for (const width of [320, 393, 768, 1440]) {
    await checkGeometry(width, scope);
    const cell = await cells.last().boundingBox();
    assert.ok(cell && Math.abs(cell.width - cell.height) <= 1, 'Memory cells must remain square');
  }
  const spacious = await cells.last().boundingBox();
  await checkGeometry(1440, scope, 'compact');
  assert.ok((await cells.last().boundingBox()).width < spacious.width, 'Training board must follow density');
  assert.deepEqual(errors, []);
  await writeFile(
    'screenshots/file-viewer-e2e/result.json',
    JSON.stringify(
      {
        status: 'passed',
        pdfRanges,
        viewer: [
          'Messenger gallery with keyboard, swipe and pinch',
          'Inline mixed gallery, playback pause on slide change, fullscreen fallback at 320px',
          'Activity media',
          'Storage PDF/DOCX/XLSX/PPTX/JSON',
          'Drive thumbnails, server sorting, Shift selection, row menu and filename preview',
          'invalid PDF',
          'unsupported and empty documents',
          'clipboard and download',
          'RU dark theme',
        ],
      },
      null,
      2,
    ),
  );
  console.log(
    'Media and file viewer E2E passed: 4 modules, browser audio/video, fullscreen, scope cleanup, and PiP ' +
      (supportsPip ? 'verified' : 'unavailable') +
      '.',
  );
} finally {
  await browser?.close();
  await new Promise((resolve) => fixtureServer.close(resolve));
  await vite.close();
}
