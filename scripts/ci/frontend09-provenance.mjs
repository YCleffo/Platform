import assert from 'node:assert/strict';
import { createHash, randomUUID } from 'node:crypto';
import { mkdirSync, readFileSync, readdirSync, statSync, writeFileSync } from 'node:fs';
import { join, relative, resolve, sep } from 'node:path';
import { revision } from '../../apps/frontend/scripts/frontend07-evidence.mjs';

export const buildMarker = '__frontend09-evidence.json';
const maximumRunAge = 24 * 60 * 60 * 1000;
const hash = (bytes) => createHash('sha256').update(bytes).digest('hex');
const read = (file) => JSON.parse(readFileSync(file, 'utf8'));
const write = (file, data) => writeFileSync(file, `${JSON.stringify(data, null, 2)}\n`, { flag: 'wx' });
const stamp = (root, profile) => join(root, `frontend09-${profile}.start.json`);
const binding = (root, profile) => join(root, `frontend09-${profile}-build.json`);

function ciIdentity(env) {
  const { GITHUB_SHA: sourceSha, GITHUB_RUN_ID: runId, GITHUB_RUN_ATTEMPT: attempt } = env;
  if (!sourceSha && !runId && !attempt) return null;
  assert.match(sourceSha ?? '', /^[0-9a-f]{40}$/, 'Invalid GitHub source SHA');
  assert.match(runId ?? '', /^\d+$/, 'Invalid GitHub run ID');
  assert.match(attempt ?? '', /^\d+$/, 'Invalid GitHub run attempt');
  return { sourceSha, runId, attempt };
}

function sourceIdentity() {
  const { testedSha, sourceDigest, sourceDirty } = revision();
  return { sourceSha: testedSha, sourceDigest, sourceDirty };
}

function requireActualSource(context) {
  for (const [key, value] of Object.entries(sourceIdentity()))
    assert.equal(context[key], value, `Evidence does not match current worktree (${key})`);
}

function requireTime(value, name, earliest = 0) {
  assert.ok(Number.isSafeInteger(value) && value >= earliest && value <= Date.now(), `Invalid ${name}`);
  assert.ok(Date.now() - value <= maximumRunAge, `Stale ${name}`);
}

export function startEvidence(root, profile, env = process.env) {
  const source = sourceIdentity();
  const ci = ciIdentity(env);
  if (ci) assert.equal(ci.sourceSha, source.sourceSha, 'GitHub SHA differs from the checked-out commit');
  const provenance = { ...source, ...ci, execution: ci ? 'github-actions' : 'local', runId: ci?.runId ?? randomUUID(), attempt: ci?.attempt ?? '1', profile, startedAt: Date.now() };
  mkdirSync(root, { recursive: true });
  write(stamp(root, profile), provenance);
  return provenance;
}

function readStart(root, profile, env) {
  const provenance = read(stamp(root, profile));
  const ci = ciIdentity(env);
  assert.equal(provenance.execution, ci ? 'github-actions' : 'local', 'Wrong evidence execution environment');
  if (ci) {
    for (const [key, value] of Object.entries(ci)) assert.equal(provenance[key], value, `Wrong evidence run (${key})`);
  } else {
    assert.match(provenance.runId, /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/);
    assert.equal(provenance.attempt, '1');
  }
  assert.equal(provenance.profile, profile);
  assert.match(provenance.sourceSha, /^[0-9a-f]{40}$/);
  assert.match(provenance.sourceDigest, /^[0-9a-f]{64}$/);
  assert.equal(typeof provenance.sourceDirty, 'boolean');
  requireTime(provenance.startedAt, 'evidence start');
  return provenance;
}

function buildDigest(dir) {
  const digest = createHash('sha256');
  function walk(folder) {
    for (const item of readdirSync(folder, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name, 'en'))) {
      const path = join(folder, item.name);
      const name = relative(dir, path).split(sep).join('/');
      if (name === buildMarker) continue;
      if (item.isDirectory()) walk(path);
      else {
        assert.ok(item.isFile(), `Unexpected build entry: ${name}`);
        digest.update(name).update('\0').update(hash(readFileSync(path))).update('\0');
      }
    }
  }
  walk(dir);
  return digest.digest('hex');
}

export function bindBuild(root, profile, directory, env = process.env) {
  const context = readStart(root, profile, env);
  requireActualSource(context);
  const buildDirectory = resolve(directory);
  const entry = statSync(join(buildDirectory, 'index.html'));
  // Windows and Linux use filesystem-specific timestamp precision. The start stamp
  // predates an actual Vite build by seconds, so only allow 1 ms rounding.
  assert.ok(entry.isFile() && entry.size > 0 && entry.mtimeMs >= context.startedAt - 1, 'Stale or empty frontend build');
  const built = { ...context, builtAt: Date.now(), buildDigest: buildDigest(buildDirectory) };
  write(join(buildDirectory, buildMarker), built);
  write(binding(root, profile), { context: built, buildDirectory });
  return built;
}

export function evidenceContext(root, profile, env = process.env, verifyCurrent = false) {
  const started = readStart(root, profile, env);
  const { context, buildDirectory } = read(binding(root, profile));
  const { builtAt, buildDigest: digest, ...identity } = context;
  assert.deepEqual(identity, started, 'Build belongs to a different evidence run');
  requireTime(builtAt, 'evidence build', started.startedAt);
  assert.match(digest, /^[0-9a-f]{64}$/);
  if (verifyCurrent) {
    requireActualSource(context);
    assert.equal(buildDigest(buildDirectory), digest, 'Frontend build changed after binding');
    assert.deepEqual(read(join(buildDirectory, buildMarker)), context, 'Frontend build marker changed after binding');
  }
  return context;
}

// Called only by browser verification scripts, not the application. The marker is
// written into disposable preview output and must be served by that same runtime.
export async function browserEvidence(page) {
  if (!process.env.FRONTEND09_PROFILE) return undefined;
  const context = evidenceContext('screenshots', process.env.FRONTEND09_PROFILE);
  const url = new URL(`/${buildMarker}`, page.url());
  // Captures can span the preview server's idle timeout. Do not pool marker connections across them.
  const response = await page.request.get(url.href, { maxRedirects: 0, headers: { Connection: 'close' } });
  assert.ok(response.ok(), `Evidence build marker unavailable (${response.status()})`);
  assert.deepEqual(await response.json(), context, 'Browser reached a different build or run');
  const runtimeRoutes = await page.evaluate(() => {
    const routes = document.querySelector('#app')?.__vue_app__?.config.globalProperties.$router.getRoutes();
    if (!Array.isArray(routes)) throw new Error('Running Vue Router unavailable');
    return routes.flatMap(({ name, path }) => typeof name === 'string' ? [{ name, path }] : []);
  });
  return { context, runtimeRoutes };
}
