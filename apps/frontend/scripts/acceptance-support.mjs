import assert from 'node:assert/strict';
import dns from 'node:dns';
import { randomBytes, createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { evaluateMutationGate } from './e2e-guard.mjs';
import { evaluateCoreMutationGate } from './core-e2e-guard.mjs';
import { registerAndVerify, totp } from './e2e-support.mjs';

export const env = process.env;
export const APP = env.APP_URL;
export const API = env.CONTROL_API_URL;
export const suffix = randomBytes(5).toString('hex');
export const observations = [];
let databaseContainer;
let appContainer;
function docker(args, input) {
  try { return execFileSync('docker', args, { input, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] }).trim(); }
  catch (error) {
    if (env.E2E_DOCKER_ERROR_FILE) writeFileSync(env.E2E_DOCKER_ERROR_FILE, String(error.stdout ?? '') + String(error.stderr ?? ''));
    throw new Error('Isolated Docker operation failed; credentials and arguments suppressed.');
  }
}

function inspectService(service) {
  const ids = docker(['ps', '-q', '--filter', `label=com.docker.compose.project=${env.COMPOSE_PROJECT_NAME}`,
    '--filter', `label=com.docker.compose.service=${service}`, '--filter', 'label=com.docker.compose.oneoff=False'])
    .split(/\r?\n/).filter(Boolean);
  assert.equal(ids.length, 1, `Expected one running Compose service container for ${service}.`);
  return JSON.parse(docker(['inspect', ids[0]]))[0];
}

function assertLoopbackBinding(container, internalPort, url) {
  const { port, protocol } = new URL(url);
  const hostPort = port || (protocol === 'https:' ? '443' : '80');
  assert.ok(container.NetworkSettings.Ports[`${internalPort}/tcp`]?.some(
    (binding) => binding.HostIp === '127.0.0.1' && binding.HostPort === hostPort,
  ), `${container.Config.Labels['com.docker.compose.service']} URL does not match its isolated port binding.`);
}

export async function guard({ billingClock = false } = {}) {
  if (process.argv.includes('--check-guard')) {
    const gate = await evaluateMutationGate(env, { verifyRuntime: false });
    assert.equal(gate.allowed, false, 'Guard check requires an unconfigured runtime');
    if (!billingClock) {
      const core = await evaluateCoreMutationGate(env);
      assert.equal(core.allowed, false, 'Core must refuse an unconfigured runtime');
    }
    console.log('ACCEPTANCE GUARD PASSED: refuses without explicit isolation and nonce proof.');
    process.exit(0);
  }
  // A process-local reserved test alias, useful on Windows without editing the machine hosts file.
  if (env.E2E_LOOPBACK_ALIAS === '1') {
    assert.equal(env.E2E_RUNTIME, 'isolated-ci');
    const lookup = dns.lookup;
    dns.lookup = function (host, options, callback) {
      if (host !== 'e2e.platform.test') return lookup.apply(this, arguments);
      if (typeof options === 'function') { callback = options; options = {}; }
      queueMicrotask(() => options?.all ? callback(null, [{ address: '127.0.0.1', family: 4 }]) : callback(null, '127.0.0.1', 4));
    };
  }
  const gate = await evaluateMutationGate(env);
  assert.ok(gate.allowed, gate.reasons.join('; '));
  if (billingClock) {
    // Only the dedicated scheduler fixture runs with its Core proxy disabled.
    assert.equal(env.COMPOSE_PROJECT_NAME, 'platform-billing-ci');
    assert.ok(env.BILLING_TEST_CLOCK_DIRECTORY && !env.CORE_API_URL);
  } else {
    // The shared browser login creates a Core session, even in a Commercial flow.
    const core = await evaluateCoreMutationGate(env);
    assert.ok(core.allowed, core.reasons.join('; '));
  }
  assert.ok(env.COMPOSE_PROJECT_NAME && env.COMPOSE_PROJECT_NAME !== 'platform', 'A dedicated COMPOSE_PROJECT_NAME is required');
  const database = inspectService('control-postgres-test');
  const application = inspectService('control-plane-test');
  const mailpit = inspectService('mailpit-test');
  const network = `${env.COMPOSE_PROJECT_NAME}_control_test_net`;
  const networkId = application.NetworkSettings.Networks[network]?.NetworkID;
  assert.ok(networkId, 'Commercial API is not attached to the isolated network.');
  for (const container of [database, mailpit]) {
    assert.equal(container.NetworkSettings.Networks[network]?.NetworkID, networkId);
  }
  assertLoopbackBinding(application, 8000, API);
  assertLoopbackBinding(mailpit, 8025, env.MAILPIT_URL);
  assert.ok(database.Config.Env.includes('POSTGRES_DB=platform_commercial_test'));
  assert.ok(application.Config.Env.includes('APP_ENV=test'));
  assert.ok(application.Config.Env.includes('CONTROL_TEST_ISOLATED=1'));
  assert.ok(application.Config.Env.includes('CONTROL_E2E_ISOLATION_NONCE=' + env.E2E_ISOLATION_PROOF));
  assert.ok(application.Config.Env.includes('CONTROL_BROWSER_PAYMENT_FIXTURE=1'));
  assert.ok(application.Config.Env.includes('CONTROL_MAILER_DSN=smtp://mailpit-test:1025'));
  if (env.BILLING_TEST_CLOCK_DIRECTORY) {
    for (const meta of [database, application]) {
      assert.equal(meta.Config.Labels['org.platform.testing.clock'], '1');
      assert.ok(meta.Config.Env.includes('PLATFORM_TEST_CLOCK=1'));
      assert.ok(meta.Config.Env.includes('CONTROL_E2E_ISOLATION_NONCE=' + env.E2E_ISOLATION_PROOF));
      const mount = meta.Mounts.find((item) => item.Destination === '/run/platform-test-clock');
      assert.ok(mount && !mount.RW);
      const source = mount.Source.replaceAll('\\', '/').toLowerCase().replace(/^\/run\/desktop\/mnt\/host\/([a-z])\//, '$1:/');
      assert.equal(source, env.BILLING_TEST_CLOCK_DIRECTORY.replaceAll('\\', '/').toLowerCase());
    }
  }
  databaseContainer = database.Id;
  appContainer = application.Id;
  try {
    command('control:ops:health', ['control-outbox-worker']);
  } catch (cause) {
    throw new Error('The isolated Commercial outbox worker heartbeat is unavailable.', { cause });
  }
}
export function sql(query) {
  assert.ok(databaseContainer);
  return docker(['exec', '-i', databaseContainer, 'sh', '-c', 'exec psql -X -qAt -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"'], query);
}
const php = () => env.BILLING_TEST_CLOCK_DIRECTORY ? ['/opt/platform-test/entrypoint', 'php'] : ['php'];
export function fixture(mode, extra = {}) {
  const ownerUrl = `postgresql://${encodeURIComponent(env.CONTROL_TEST_USER)}:${encodeURIComponent(env.CONTROL_TEST_PASSWORD)}@control-postgres-test:5432/platform_commercial_test?serverVersion=18&charset=utf8`;
  return JSON.parse(docker(['exec', '-i', appContainer, ...php(), 'tests/Support/browser-financial-fixture.php'], JSON.stringify({ mode, suffix, owner_database_url: ownerUrl, ...extra })));
}
export function command(name, args = []) { return docker(['exec', appContainer, ...php(), 'bin/console', name, ...args]); }
export function startScheduler() { return docker(['exec', '-d', appContainer, ...php(), 'bin/console', 'control:scheduler:run']); }
export function setBillingClock(value) {
  assert.ok(env.BILLING_TEST_CLOCK_DIRECTORY && appContainer && databaseContainer);
  assert.match(value, /^\+\d+s\n$/);
  // Pause both clock readers while updating the small shared file. This also
  // works with Docker Desktop mounts that cannot atomically replace open files.
  const paused = [];
  try {
    for (const id of [appContainer, databaseContainer]) { docker(['pause', id]); paused.push(id); }
    writeFileSync(join(env.BILLING_TEST_CLOCK_DIRECTORY, 'time'), value, 'ascii');
  } finally { for (const id of paused.reverse()) docker(['unpause', id]); }
}
export function provider(change = null) {
  const path = '/tmp/platform-browser-provider-' + createHash('sha256').update(env.E2E_ISOLATION_PROOF).digest('hex') + '.json';
  const program = '$p=$argv[1];$f=fopen($p,"c+");flock($f,LOCK_EX);$v=stream_get_contents($f);$s=$v?json_decode($v,true,flags:JSON_THROW_ON_ERROR):[];$c=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);if(is_array($c)){$s=array_replace_recursive($s,$c);rewind($f);ftruncate($f,0);fwrite($f,json_encode($s,JSON_THROW_ON_ERROR));}echo json_encode($s,JSON_THROW_ON_ERROR);flock($f,LOCK_UN);fclose($f);';
  return JSON.parse(docker(['exec', '-i', appContainer, ...php(), '-r', program, path], JSON.stringify(change)));
}
export async function api(path, { method = 'GET', body, token, expected = 200, key, headers: extraHeaders } = {}) {
  const headers = { ...extraHeaders, Accept: 'application/json' };
  if (token) headers.Authorization = 'Bearer ' + token;
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (key) headers['Idempotency-Key'] = key;
  let response;
  try { response = await fetch(API + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body), signal: AbortSignal.timeout(25000) }); }
  catch { throw new Error('Acceptance API unavailable; request credentials suppressed.'); }
  const value = response.status === 204 ? null : await response.json();
  expectApiResponse(method, path, expected, response.status, value);
  return value;
}
function expectApiResponse(method, path, expected, status, value) {
  observations.push({ method, path, status });
  assert.ok((Array.isArray(expected) ? expected : [expected]).includes(status), `${method} ${path}: HTTP ${status} ${value?.error?.code ?? 'unexpected status'}`);
}
export async function browserApi(page, actor, path, { method = 'GET', body, expected = 200, key } = {}) {
  assert.ok(appContainer, 'Browser API assertions require a proven isolated runtime');
  assert.ok(path.startsWith('/api/control/'));
  const origin = new URL(APP).origin;
  assert.equal(new URL(path, origin).origin, origin);
  assert.equal(new URL(page.url()).origin, origin);
  const { status, value } = await page.evaluate(async ({ origin, user, path, method, body, key }) => {
    if (location.origin !== origin) throw new Error('Commercial page changed origin before the API assertion.');
    const headers = {
      Accept: 'application/json',
      'X-Platform-Commercial-Session': '1',
      'X-Platform-Expected-Control-User': user,
    };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (key) headers['Idempotency-Key'] = key;
    const response = await fetch(path, {
      method,
      headers,
      body: body === undefined ? undefined : JSON.stringify(body),
      credentials: 'same-origin',
      redirect: 'error',
      signal: AbortSignal.timeout(25000),
    });
    return { status: response.status, value: response.status === 204 ? null : await response.json() };
  }, { origin, user: actor.id, path, method, body, key });
  expectApiResponse(method, path, expected, status, value);
  return value;
}
export { totp } from './e2e-support.mjs';
export async function actor(name) {
  assert.match(name, /^[a-z0-9-]+$/);
  const email = `${name}-${suffix}@example.test`;
  try {
    await registerAndVerify({ api: API, mailpit: env.MAILPIT_URL, email, password: env.E2E_PASSWORD });
  } catch (cause) {
    const delivery = sql(`SELECT e.status || ' (' || e.attempts || ' attempts)' FROM commercial.outbox_events e
      JOIN commercial.control_users u ON u.id=e.aggregate_id
      WHERE u.email_normalized='${email}' AND e.event_type='control_user.email_verification_requested'
      ORDER BY e.created_at DESC LIMIT 1;`);
    throw new Error(`Commercial email verification failed. Outbox event: ${delivery || 'absent'}.`, { cause });
  }
  const login = await api('/api/control/auth/login', { method: 'POST', body: { email, password: env.E2E_PASSWORD } });
  const token = login.access_token;
  const me = await api('/api/control/me', { token });
  const setup = await api('/api/control/auth/mfa/totp/setup', { method: 'POST', body: {}, token, expected: 201 });
  const codes = await api('/api/control/auth/mfa/totp/confirm', { method: 'POST', token, body: { factor_id: setup.factor_id, code: totp(setup.secret) } });
  return { email, id: me.id, token, recovery: codes.recovery_codes };
}
export async function verifyOperatorRecovery(page, actor) {
  await page.locator('#operator-code').waitFor();
  await page.locator('#operator-recovery').click();
  await page.locator('#operator-recovery-code').fill(actor.recovery.shift());
  await page.locator('.app-sign-in button[type=submit]').click();
  await page.locator('.operator-console__tabs').waitFor();
}
export async function uiLogin(page, actor, operator = false) {
  await page.goto(APP + (operator ? '/operator' : '/login'));
  await page.locator(operator ? '#operator-email' : '#login-email').fill(actor.email);
  await page.locator(operator ? '#operator-password' : '#login-password').fill(env.E2E_PASSWORD);
  await page.locator('.app-sign-in button[type=submit]').click();
  if (operator) {
    await verifyOperatorRecovery(page, actor);
  } else {
    const recoveryInput = page.locator('#mfa-recovery');
    if (!(await recoveryInput.isVisible())) {
      await page.locator('#mfa-toggle-recovery').click();
    }
    await recoveryInput.fill(actor.recovery.shift());
    await page.locator('form button[type=submit]').click();
    await page.waitForURL((url) => url.pathname === '/cabinet');
  }
}
