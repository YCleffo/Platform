import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { setTimeout as wait } from 'node:timers/promises';
import { resolve } from 'node:path';
import { chromium, firefox, request } from 'playwright';
import { requireCoreE2ERuntime } from './core-e2e-runtime.mjs';
import { launchBrowser, navigateClientSide } from './e2e-support.mjs';

const { backendUrl, frontendUrl, fixture } = await requireCoreE2ERuntime(
  'tests/e2e/platform12-workspace-fixture.php',
);
const mode = process.env.E2E_CALLS_MODE || 'desktop';
assert.ok(
  ['desktop', 'group', 'turn-udp', 'turn-tls', 'reconnect', 'android', 'layout'].includes(mode),
);
const videoPath = resolve(process.env.E2E_CALLS_CAMERA || '');
const micPath = resolve(process.env.E2E_CALLS_MIC || '');
assert.ok(
  videoPath.endsWith('.y4m') && existsSync(videoPath),
  'A synthetic 720p Y4M camera fixture is required',
);
assert.ok(
  micPath.endsWith('.wav') && existsSync(micPath),
  'A synthetic WAV microphone fixture is required',
);
const sourceTitle = 'Platform call screen fixture';
const browsers = [];
const contexts = [];
const api = await request.newContext({ baseURL: backendUrl });
const { teacher, student1, student2, orgA } = fixture(mode === 'group' ? 'seed-calls' : 'seed');
const relay = mode.startsWith('turn-') ? mode.slice(5) : '';

async function createRoom(group) {
  const members = group ? [student1, student2] : [student1];
  const response = await api.post('/api/chat/rooms', {
    headers: { Authorization: 'Bearer ' + teacher.token, 'X-Platform-Organization': orgA },
    data: {
      roomType: group ? 'group' : 'direct',
      title: group ? 'Calls' : undefined,
      memberPersonIds: members.map((actor) => actor.personId),
      body: 'Call invitation',
    },
  });
  assert.equal(response.status(), 201, 'Room creation');
  return (await response.json()).data.id;
}

async function chromiumContext() {
  const remote = process.env.E2E_CALLS_BROWSER_WS;
  if (remote) {
    const url = new URL(remote);
    assert.ok(
      url.protocol === 'ws:' && url.hostname === '127.0.0.1',
      'Use a local isolated browser server',
    );
  }
  const browser = remote
    ? await chromium.connect(remote)
    : await launchBrowser({
        args: [
          '--use-fake-device-for-media-stream',
          '--use-fake-ui-for-media-stream',
          '--use-file-for-fake-video-capture=' + videoPath,
          '--use-file-for-fake-audio-capture=' + micPath,
          '--enable-usermedia-screen-capturing',
          '--auto-select-tab-capture-source-by-title=' + sourceTitle,
          '--autoplay-policy=no-user-gesture-required',
        ],
      });
  browsers.push(browser);
  const context = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 1366, height: 840 },
  });
  contexts.push(context);
  if (relay) {
    // Constrain the real browser's ICE policy for this test alone. No media or stats are substituted.
    await context.addInitScript((protocol) => {
      const Native = window.RTCPeerConnection;
      const relayOnly = (config = {}) => ({
        ...config,
        iceTransportPolicy: 'relay',
        iceServers: (config.iceServers || [])
          .map((server) => ({
            ...server,
            urls: [server.urls]
              .flat()
              .filter((url) =>
                protocol === 'tls'
                  ? url.startsWith('turns:')
                  : url.startsWith('turn:') && url.includes('transport=udp'),
              ),
          }))
          .filter((server) => server.urls.length),
      });
      window.RTCPeerConnection = class extends Native {
        constructor(config) {
          super(relayOnly(config));
        }
        setConfiguration(config) {
          super.setConfiguration(relayOnly(config));
        }
      };
    }, relay);
  }
  return context;
}

async function firefoxContext() {
  const browser = await firefox.launch({
    headless: true,
    firefoxUserPrefs: {
      'media.navigator.streams.fake': true,
      'media.navigator.permission.disabled': true,
      'media.peerconnection.ice.loopback': true,
      'media.autoplay.default': 0,
    },
  });
  browsers.push(browser);
  const context = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 1152, height: 768 },
  });
  contexts.push(context);
  return context;
}

async function mobilePage() {
  const url = new URL(process.env.E2E_CALLS_CDP);
  assert.equal(url.hostname, '127.0.0.1', 'A dedicated local Android test browser is required');
  const browser = await chromium.connectOverCDP(url.origin);
  browsers.push(browser);
  const page = browser
    .contexts()[0]
    .pages()
    .find((tab) => tab.url().startsWith(frontendUrl));
  assert.ok(page && (await page.evaluate(() => navigator.userAgent)).includes('Android'));
  return page;
}

async function login(page, actor, path) {
  page.setDefaultTimeout(30_000);
  await page.addInitScript(() => {
    localStorage.setItem('platform.locale', 'en');
    localStorage.setItem('platform.theme', 'light');
  });
  page.on('pageerror', (error) => console.error('Browser error:', error.name));
  await page.goto(frontendUrl + '/admin/login', { waitUntil: 'domcontentloaded' });
  await page.locator('#admin-identifier').fill(actor.email);
  await page.locator('#admin-password').fill(actor.password);
  await page.locator('#admin-password').press('Enter');
  await page.waitForURL((url) => !url.pathname.startsWith('/admin/login'), { waitUntil: 'commit' });
  await navigateClientSide(page, path);
  await page.locator('.uchat[data-ws-status="connected"]').waitFor();
  await page.getByTestId('call-audio').waitFor();
  console.log('Messenger ready:', path.startsWith('/student/') ? 'student' : 'teacher');
}

async function answer(page) {
  await page.getByTestId('call-incoming').waitFor();
  await page.getByTestId('call-accept').click();
  await page.locator('[data-testid="call-active"][data-media-status="connected"]').waitFor();
}

async function receive(page, source, count = 1) {
  const selector =
    source === 'microphone'
      ? 'audio[data-call-source="microphone"]'
      : 'video[data-call-source="' + source + '"][data-call-local="false"]';
  await page.waitForFunction(
    ({ selector, count }) => {
      const tracks = [...document.querySelectorAll(selector)];
      return (
        tracks.length === count &&
        tracks.every((track) => {
          if (!track.srcObject || track.readyState < 2 || track.currentTime <= 0 || track.paused)
            return false;
          if (track.tagName === 'AUDIO') return true;
          if (!track.videoWidth || !track.videoHeight) return false;
          // Firefox does not count MediaStream frames in getVideoPlaybackQuality().
          const canvas = document.createElement('canvas');
          canvas.width = canvas.height = 16;
          const ctx = canvas.getContext('2d');
          ctx.drawImage(track, 0, 0, 16, 16);
          const pixels = ctx.getImageData(0, 0, 16, 16).data;
          return pixels.some((channel, i) => i % 4 !== 3 && channel !== pixels[i % 4]);
        })
      );
    },
    { selector, count },
    { timeout: 35_000 },
  );
  return page.locator(selector).evaluateAll((elements) =>
    elements.map((track) => ({
      width: track.videoWidth,
      height: track.videoHeight,
      time: track.currentTime,
    })),
  );
}

async function inspect(page, source) {
  await page.getByTestId('call-debug').click();
  const stream = page
    .locator('[data-testid="call-stream"][data-local="false"][data-stream="' + source + '"]')
    .first();
  await stream.waitFor();
  await page.waitForFunction((source) => {
    const row = document.querySelector(
      '[data-testid="call-stream"][data-local="false"][data-stream="' + source + '"]',
    );
    return row && parseFloat(row.querySelector('[data-testid="call-bitrate"]').textContent) > 0;
  }, source);
  const info = await stream.evaluate((element) =>
    Object.fromEntries(
      [...element.querySelectorAll('dd')].map((cell) => [
        cell.dataset.testid.slice(5),
        cell.textContent,
      ]),
    ),
  );
  console.log('Remote stream:', source, info);
  assert.notEqual(info.codec, '—');
  assert.notEqual(info.ice, '—');
  if (relay) assert.equal(info.transport, 'TURN/' + relay.toUpperCase());
  if (source !== 'microphone') {
    assert.notEqual(info.resolution, '—');
    assert.ok(parseFloat(info.fps) > 0);
  }
  await page.keyboard.press('Escape');
  await stream.waitFor({ state: 'detached' });
  return info;
}

async function end(page, peers) {
  await page.getByTestId('call-hangup').click();
  for (const peer of [page, ...peers]) {
    await peer.getByTestId('call-active').waitFor({ state: 'detached' });
    await peer.locator('[data-call-source]').first().waitFor({ state: 'detached' });
  }
}

async function recover(caller, peer) {
  const project = process.env.COMPOSE_PROJECT_NAME;
  const docker = (...args) =>
    execFileSync('docker', args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
  const media = docker(
    'ps',
    '--no-trunc',
    '--quiet',
    '--filter',
    'label=com.docker.compose.project=' + project,
    '--filter',
    'label=com.docker.compose.service=livekit',
  );
  assert.match(
    media,
    /^[a-f0-9]{64}$/,
    'Exactly one LiveKit service in the proven disposable project is required',
  );
  const recovery = caller.locator('[data-testid="call-active"][data-media-status="reconnecting"]');
  const reconnecting = recovery.waitFor({ timeout: 25_000 });
  docker('pause', media);
  try {
    await wait(12_000);
    await reconnecting;
  } finally {
    docker('unpause', media);
  }
  await caller
    .locator('[data-testid="call-active"][data-media-status="connected"]')
    .waitFor({ timeout: 35_000 });
  for (const page of [caller, peer]) {
    await receive(page, 'microphone');
    await receive(page, 'camera');
    await inspect(page, 'camera');
  }
}

async function switchCamera(page, receiver) {
  const local = page.locator('video[data-call-local="true"][data-call-source="camera"]');
  const current = await local.evaluate(
    (video) => video.srcObject.getVideoTracks()[0].getSettings().deviceId,
  );
  await page.getByTestId('call-devices').click();
  await page.getByTestId('call-device-videoinput').click();
  const cameras = page.getByRole('menuitemradio');
  await cameras.first().waitFor();
  if ((await cameras.count()) < 2) {
    console.log('Camera switching requires two video devices');
    await page.keyboard.press('Escape');
  } else {
    const next = cameras
      .filter({ visible: true })
      .and(page.locator('[aria-checked="false"]'))
      .first();
    const device = await next.getAttribute('data-menu-id');
    assert.ok(device && device !== current);
    await next.click();
    await page.waitForFunction((id) => {
      const video = document.querySelector(
        'video[data-call-local="true"][data-call-source="camera"]',
      );
      return video?.srcObject?.getVideoTracks()[0]?.getSettings().deviceId === id;
    }, device);
    await receive(receiver, 'camera');
    console.log('Camera switched during the call');
  }
  await page.keyboard.press('Escape');
  await page.getByRole('dialog', { name: 'Devices' }).waitFor({ state: 'detached' });
}

async function layout(page) {
  await page.setViewportSize({ width: 320, height: 640 });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const [theme, appearance] of [
    ['light', {}],
    ['dark', {}],
    ['light', { colorMode: 'custom', accentColor: '#00675D', backgroundColor: '#F4ECE0' }],
  ]) {
    await page.evaluate(
      ({ theme, appearance }) => {
        for (const [key, value] of [
          ['platform.theme', theme],
          [
            'platform.appearance.v1',
            JSON.stringify({ ...appearance, fontScale: 1.4, animations: false }),
          ],
        ]) {
          localStorage.setItem(key, value);
          dispatchEvent(new StorageEvent('storage', { key, newValue: value }));
        }
      },
      { theme, appearance },
    );
    await page.waitForFunction(
      (theme) =>
        document.documentElement.dataset.theme === theme &&
        document.documentElement.dataset.motion === 'reduced' &&
        document.documentElement.style.getPropertyValue('--ui-font-scale') === '1.4',
      theme,
    );
    await page.getByTestId('call-devices').waitFor();
    const measurements = await page.evaluate(() => {
      const dialog = document.querySelector('[data-testid="call-active"]').closest('[role=dialog]');
      return {
        width: innerWidth,
        document: document.documentElement.scrollWidth,
        dialog: dialog.scrollWidth,
        visible: dialog.clientWidth,
        actions: [...dialog.querySelectorAll('button')].map((button) => {
          const box = button.getBoundingClientRect();
          return [button.getAttribute('aria-label') || button.textContent, box.x, box.right];
        }),
      };
    });
    assert.ok(
      measurements.document <= measurements.width &&
        measurements.dialog <= measurements.visible + 1,
      JSON.stringify(measurements),
    );
    for (const [label, left, right] of measurements.actions) {
      assert.ok(
        label && left >= 0 && right <= measurements.width + 1,
        JSON.stringify(measurements),
      );
    }
    await page.getByTestId('call-debug').focus();
    await page.keyboard.press('Tab');
    assert.ok(await page.evaluate(() => document.activeElement.matches('button:focus-visible')));
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Enter');
    await page.getByRole('dialog', { name: 'Call debug panel' }).waitFor();
    await page.keyboard.press('Escape');
    await page.getByRole('dialog', { name: 'Call debug panel' }).waitFor({ state: 'detached' });
  }
  await page.getByTestId('call-devices').click();
  await page.getByTestId('call-device-videoinput').waitFor();
  await page.keyboard.press('Escape');
  await page.getByRole('dialog', { name: 'Devices' }).waitFor({ state: 'detached' });
  await page.keyboard.press('Escape');
  await page.getByTestId('call-mini').waitFor();
  await page.getByTestId('call-restore').click();
  await page.getByTestId('call-active').waitFor();
}

async function direct(caller, peer) {
  await caller.getByTestId('call-video').click();
  await answer(peer);
  await caller.locator('[data-testid="call-active"][data-media-status="connected"]').waitFor();
  console.log('Call accepted');
  for (const page of [caller, peer]) {
    await receive(page, 'microphone');
    console.log('Incoming camera:', await receive(page, 'camera'));
  }
  const camera = await caller.locator('video[data-call-local="true"]').evaluate((video) => {
    const { width, height, frameRate } = video.srcObject.getVideoTracks()[0].getSettings();
    return { width, height, frameRate };
  });
  console.log('Local camera:', camera);
  assert.equal(camera.width, 1280);
  assert.equal(camera.height, 720);
  assert.equal(camera.frameRate, 30);
  await inspect(caller, 'microphone');
  await inspect(caller, 'camera');
  if (mode === 'reconnect') await recover(caller, peer);
  if (mode === 'layout') await layout(peer);
  if (mode === 'android') await switchCamera(peer, caller);
  if (relay) {
    await inspect(peer, 'microphone');
    await inspect(peer, 'camera');
  }
  if (mode === 'desktop') {
    await caller.getByTestId('call-microphone').click();
    await peer.locator('audio[data-call-source="microphone"]').waitFor({ state: 'detached' });
    await caller.getByTestId('call-microphone').click();
    await receive(peer, 'microphone');
    await peer.getByTestId('call-camera').click();
    await caller.locator('video[data-call-local="false"]').waitFor({ state: 'detached' });
    await peer.getByTestId('call-camera').click();
    await receive(caller, 'camera');
    await caller.getByTestId('call-devices').click();
    await caller.getByRole('dialog', { name: 'Devices' }).waitFor();
    await caller.keyboard.press('Escape');
    await caller.getByRole('dialog', { name: 'Devices' }).waitFor({ state: 'detached' });
    const screen = await caller.context().newPage();
    await screen.setContent(
      '<title>' + sourceTitle + '</title><h1>Screen share</h1><p>Platform</p>',
    );
    await caller.bringToFront();
    await caller.getByTestId('call-screen').click();
    console.log('Screen share:', await receive(peer, 'screen_share'));
    await inspect(peer, 'screen_share');
    await caller.getByTestId('call-screen').click();
    await peer.locator('video[data-call-source="screen_share"]').waitFor({ state: 'detached' });
    await screen.close();
    await caller.getByTestId('call-minimize').click();
    await caller.getByTestId('call-mini').waitFor();
    await receive(caller, 'microphone');
    await caller.getByTestId('call-restore').click();
    await receive(caller, 'camera');
  }
  await end(peer, [caller]);
  if (mode === 'desktop') {
    await navigateClientSide(peer, '/student/home');
    await peer.locator('.uchat').waitFor({ state: 'detached' });
    await caller.getByTestId('call-audio').click();
    await peer.getByTestId('call-incoming').waitFor();
    await peer.getByTestId('call-decline').click();
    await caller.getByTestId('call-active').waitFor({ state: 'detached' });
    await caller.getByTestId('call-audio').click();
    await answer(peer);
    for (const page of [caller, peer]) {
      await receive(page, 'microphone');
      assert.equal(await page.locator('video[data-call-source]').count(), 0);
    }
    await end(caller, [peer]);
  }
}

async function group(caller, peer, third, room) {
  await caller.getByTestId('call-video').click();
  await Promise.all([answer(peer), answer(third)]);
  for (const page of [caller, peer, third]) {
    await receive(page, 'microphone', 2);
    console.log('Group camera:', await receive(page, 'camera', 2));
  }
  await third.getByTestId('call-hangup').click();
  await third.getByTestId('call-active').waitFor({ state: 'detached' });
  await receive(caller, 'microphone');
  await receive(peer, 'camera');
  await third.getByTestId('call-join-room').click();
  await receive(third, 'microphone', 2);
  const removed = await api.delete('/api/chat/rooms/' + room + '/members/' + student2.personId, {
    headers: { Authorization: 'Bearer ' + teacher.token, 'X-Platform-Organization': orgA },
  });
  assert.equal(removed.status(), 200, 'Revoke membership during an active call');
  await third.getByTestId('call-active').waitFor({ state: 'detached' });
  await third.locator('[data-call-source]').first().waitFor({ state: 'detached' });
  await receive(caller, 'microphone');
  await receive(peer, 'camera');
  await caller.getByTestId('call-end-all').click();
  await caller
    .getByRole('dialog', { name: 'End for everyone' })
    .getByRole('button', { name: 'End for everyone' })
    .click();
  for (const page of [caller, peer, third])
    await page.getByTestId('call-active').waitFor({ state: 'detached' });
}

try {
  const room = await createRoom(mode === 'group');
  const caller = await (await chromiumContext()).newPage();
  const peer =
    mode === 'android'
      ? await mobilePage()
      : await (await (mode === 'desktop' ? firefoxContext() : chromiumContext())).newPage();
  await Promise.all([
    login(caller, teacher, '/chat/' + room),
    login(peer, student1, '/student/messages/' + room),
  ]);
  if (mode === 'group') {
    const third = await (
      await (process.env.E2E_CALLS_BROWSER_WS ? chromiumContext() : firefoxContext())
    ).newPage();
    await login(third, student2, '/student/messages/' + room);
    await group(caller, peer, third, room);
  } else {
    await direct(caller, peer);
  }
  console.log('Chat Calls passed:', mode);
} finally {
  for (const context of contexts) await context.close();
  for (const browser of browsers) await browser.close();
  await api.dispose();
}
