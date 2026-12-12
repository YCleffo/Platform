import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { pathToFileURL } from 'node:url';
import { createServer } from 'vite';

// The production preview tree-shakes DevTools. Exercise the actual development
// prebundle as well, before any application-level storage guards can run.
test('Pinia starts under storage restrictions and still reads the DevTools timeline when allowed', async (t) => {
  const cacheDir = mkdtempSync(join(tmpdir(), 'platform-vite-storage-'));
  const server = await createServer({
    cacheDir,
    logLevel: 'error',
    server: { middlewareMode: true, hmr: false, watch: null },
    optimizeDeps: { include: ['pinia'], noDiscovery: true },
  });
  t.after(async () => {
    await server.close();
    rmSync(cacheDir, { recursive: true, force: true });
  });

  const { metadata } = server.environments.client.depsOptimizer;
  const pinia = metadata.optimized.pinia ?? metadata.discovered.pinia;
  await pinia.processing;
  const url = pathToFileURL(pinia.file);
  for (const key of ['window', 'localStorage']) {
    const descriptor = Object.getOwnPropertyDescriptor(globalThis, key);
    t.after(() => {
      if (descriptor) Object.defineProperty(globalThis, key, descriptor);
      else delete globalThis[key];
    });
  }
  async function start(name, get) {
    globalThis.window = {};
    Object.defineProperty(globalThis, 'localStorage', { configurable: true, get });
    const { createPinia } = await import(`${url.href}?${name}`);
    assert.ok(createPinia());
    assert.equal(Object.getOwnPropertyDescriptor(globalThis, 'localStorage').get, get);
    return window.__VUE_DEVTOOLS_KIT_GLOBAL_STATE__.timelineLayersState.selected;
  }
  const blocked = () => { throw new DOMException('Blocked', 'SecurityError'); };
  assert.equal(await start('blocked', blocked), '');
  assert.equal(await start('read', () => ({ getItem: blocked })), '');
  assert.equal(await start('allowed', () => ({
    getItem: (key) => key === '__VUE_DEVTOOLS_KIT_TIMELINE_LAYERS_STATE__'
      ? JSON.stringify({ selected: 'saved-layer' }) : null,
  })), 'saved-layer');
  await assert.rejects(start('unrelated', () => { throw new TypeError('Unrelated failure'); }), /Unrelated failure/);
});
