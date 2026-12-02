import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';

export function checkCoreBrowserFixture(env, feature) {
  assert.ok(env.CORE_TEST_CONTAINER, 'CORE_TEST_CONTAINER must be explicitly supplied');
  let result;
  try {
    result = JSON.parse(execFileSync('docker', [
      'exec', env.CORE_TEST_CONTAINER, 'php', 'tests/e2e/core-auth-fixture.php',
      'check-runtime', feature, new URL(env.APP_URL).origin,
    ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }));
  } catch {
    throw new Error('Disposable Core browser fixture could not verify its runtime. Private output suppressed.');
  }
  const expected = createHash('sha256').update(env.E2E_ISOLATION_PROOF).digest('hex');
  assert.equal(result.nonce, expected, 'The Core fixture and browser runtime must have the same isolation proof');
  const unavailable = Object.entries(result.checks).filter(([, passed]) => passed !== true).map(([name]) => name);
  assert.equal(unavailable.length, 0, `Core ${feature} browser prerequisites are missing: ${unavailable.join(', ')}`);
}
