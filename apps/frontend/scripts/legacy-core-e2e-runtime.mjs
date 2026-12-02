import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { request } from 'playwright';
import { evaluateCoreMutationGate } from './core-e2e-guard.mjs';

export const legacyArtifacts = fileURLToPath(new URL('../../../runtime/e2e-legacy/', import.meta.url));

function docker(args) {
  try {
    return execFileSync('docker', args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
  } catch {
    throw new Error('Isolated Core Docker operation failed. Private output was withheld.');
  }
}

export async function requireLegacyCoreRuntime(fixtureFile) {
  if (process.argv.includes('--check-guard')) {
    const gate = await evaluateCoreMutationGate({}, () => {
      assert.fail('Incomplete configuration must be refused before requests');
    });
    assert.equal(gate.allowed, false);
    console.log('Legacy Core mutations require explicit disposable runtime proof.');
    process.exit(0);
  }

  const env = process.env;
  const project = env.COMPOSE_PROJECT_NAME;
  assert.ok(project && project !== 'platform', 'A dedicated COMPOSE_PROJECT_NAME is required');
  assert.match(env.CORE_TEST_CONTAINER ?? '', /^[A-Za-z0-9][A-Za-z0-9_.-]*$/, 'CORE_TEST_CONTAINER must identify the test backend');
  const backend = docker(['inspect', '--type', 'container', '--format', '{{.Id}}', env.CORE_TEST_CONTAINER]);
  const ids = docker([
    'ps', '--quiet', '--no-trunc',
    '--filter', `label=com.docker.compose.project=${project}`,
    '--filter', 'label=com.docker.compose.service=backend-test',
  ]).split(/\r?\n/).filter(Boolean);
  assert.ok(ids.includes(backend), 'CORE_TEST_CONTAINER must be a running backend-test container in the dedicated project');

  const proof = await request.newContext({ ignoreHTTPSErrors: true });
  try {
    const gate = await evaluateCoreMutationGate(env, async (url) => {
      const response = await proof.get(url, { maxRedirects: 0, timeout: 5000 });
      return { status: response.status(), json: () => response.json() };
    });
    assert.ok(gate.allowed, gate.reasons.join('; '));
  } finally {
    await proof.dispose();
  }

  const nonce = createHash('sha256').update(env.E2E_ISOLATION_PROOF).digest('hex');
  const fixture = (command, ...args) =>
    JSON.parse(docker(['exec', backend, 'php', fixtureFile, nonce, command, ...args]));
  assert.equal(fixture('probe').isolated, true, 'Core SQL and object storage must be isolated');
  return {
    backendUrl: new URL(env.CORE_API_URL).origin,
    frontendUrl: new URL(env.APP_URL).origin,
    fixture,
  };
}
