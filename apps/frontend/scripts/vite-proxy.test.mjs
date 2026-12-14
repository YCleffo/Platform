import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { loadConfigFromFile } from 'vite';

const configFile = fileURLToPath(new URL('../vite.config.ts', import.meta.url));

test('Vite shares both API ports with Compose and honors explicit proxy targets', async (t) => {
  const variables = [
    'BACKEND_PORT',
    'CONTROL_PORT',
    'VITE_CORE_PROXY_TARGET',
    'VITE_REALTIME_PROXY_TARGET',
    'VITE_COMMERCIAL_PROXY_TARGET',
    'VITE_HTTPS_KEY',
    'VITE_HTTPS_CERT',
  ];
  for (const name of variables) {
    const previous = process.env[name];
    t.after(() => {
      if (previous === undefined) delete process.env[name];
      else process.env[name] = previous;
    });
    // An empty process value overrides any local Vite dotenv file.
    process.env[name] = '';
  }

  async function readProxy() {
    const result = await loadConfigFromFile({ command: 'serve', mode: 'development' }, configFile);
    assert.ok(result);
    return result.config.server.proxy;
  }

  let proxy = await readProxy();
  assert.equal(proxy['/api'].target, 'http://127.0.0.1:8080');
  assert.equal(proxy['/api/control'].target, 'http://127.0.0.1:8090');
  assert.equal(proxy['/ws'].target, 'ws://127.0.0.1:8080');
  assert.equal(proxy['/ws'].ws, true);

  process.env.BACKEND_PORT = '18083';
  process.env.CONTROL_PORT = '18086';
  proxy = await readProxy();
  assert.equal(proxy['/api'].target, 'http://127.0.0.1:18083');
  const health = Object.keys(proxy).find((pattern) =>
    pattern.startsWith('^') && new RegExp(pattern).test('/health/ready'),
  );
  assert.equal(proxy[health]?.target, proxy['/api'].target);
  assert.equal(proxy['/ws'].target, 'ws://127.0.0.1:18083');
  assert.equal(proxy['/api/control'].target, 'http://127.0.0.1:18086');
  assert.ok(Object.keys(proxy).indexOf('/api/control') < Object.keys(proxy).indexOf('/api'));

  process.env.VITE_CORE_PROXY_TARGET = 'http://127.0.0.1:18081';
  process.env.VITE_REALTIME_PROXY_TARGET = 'ws://127.0.0.1:18084';
  process.env.VITE_COMMERCIAL_PROXY_TARGET = 'http://127.0.0.1:18090';
  proxy = await readProxy();
  assert.equal(proxy['/api'].target, 'http://127.0.0.1:18081');
  assert.equal(proxy['/ws'].target, 'ws://127.0.0.1:18084');
  assert.equal(proxy['/api/control'].target, 'http://127.0.0.1:18090');
});
