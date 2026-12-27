import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, realpathSync, rmSync, unlinkSync, utimesSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { groups } from './browser-verification-groups.mjs';
import { sealEvidence } from './frontend09-artifacts.mjs';
import { bindBuild, browserEvidence, buildMarker, startEvidence } from './frontend09-provenance.mjs';
import { baseRoutes, educationRoutes, profiles, publicCaptures, publicNavigation } from './frontend09-scenarios.mjs';

const base = Object.entries(baseRoutes).map(([name, path]) => ({ name, path }));
const full = [...base, ...Object.entries(educationRoutes).map(([name, path]) => ({ name, path }))];
const browserVersion = 'fixture-browser';
const image = 'fixture image bytes';
const sha256 = createHash('sha256').update(image).digest('hex');
const auditPath = 'frontend09-route-audit.json';
const navigationPath = 'frontend09-closeout-navigation/public-routes.json';
const visualPath = 'frontend09/visual-report.json';

test('each browser verification script runs exactly once in CI', () => {
  const scripts = readdirSync(new URL('../../apps/frontend/scripts/', import.meta.url))
    .filter(name => /^verify-.*\.mjs$/.test(name));
  assert.deepEqual(groups.flatMap(group => group.scripts).sort(), scripts.sort());
});

function workspace(t) {
  const tmp = realpathSync(tmpdir());
  const root = mkdtempSync(join(tmp, 'platform-frontend09-test-'));
  t.after(() => {
    assert.equal(dirname(realpathSync(root)), tmp);
    rmSync(root, { recursive: true });
  });
  return root;
}

function file(root, name, data) {
  const path = join(root, name);
  mkdirSync(dirname(path), { recursive: true });
  writeFileSync(path, typeof data === 'string' ? data : JSON.stringify(data));
  return path;
}

function browser(context, runtimeRoutes = base) {
  return { evidence: { context, runtimeRoutes }, browserVersion };
}

function routeAuditFixture(root, context) {
  const runtimeLink = { source: 'src/useNav.ts:1', target: 'target.value', status: 'browser-verification' };
  const audit = {
    evidence: context,
    configurations: [{ educationEnabled: false, records: base }, { educationEnabled: true, records: full }],
    routes: full,
    links: [runtimeLink],
    runtimeLinks: [{ ...runtimeLink, classification: 'CONTEXT_DEPENDENT' }],
  };
  file(root, auditPath, audit);
  return audit;
}

function frontendFixture(root, context) {
  const results = groups.flatMap(({ scripts }) => scripts.map((script) => ({ script, exitCode: 0 })));
  for (const { script } of results) file(root, `verify-logs/${script.replace(/\.mjs$/, '.log')}`, 'fixture log');
  file(root, 'verify-timings.json', { evidence: context, results });
  const audit = routeAuditFixture(root, context);
  const rows = Object.entries(publicNavigation).map(([id, [start, destination, width]]) => ({
    id, start, expectedUrl: destination, actualUrl: destination, viewport: { width, height: 852 },
    mode: 'public-preview', classification: 'VERIFIED', verdict: 'PASS', evidence: { history: true },
  }));
  const navigation = { ...browser(context), rows };
  file(root, navigationPath, navigation);
  const captures = publicCaptures.map(({ id, screen, route, ...variant }) => ({
    label: screen, path: route, ...variant, file: `${id}.png`, sha256, violations: [],
  }));
  const visual = { ...browser(context), captures, pageErrors: [] };
  file(root, visualPath, visual);
  for (const entry of captures) file(root, `frontend09/${entry.file}`, image);
  return { audit, navigation, visual };
}

function authenticatedFixture(root, profile, context) {
  routeAuditFixture(root, context);
  for (const result of profiles[profile].results) file(root, result, { passed: true });
  for (const [suite, records] of Object.entries(profiles[profile].captures)) {
    for (const { id, screen, route, width, height, locale, theme } of records) {
      const capture = {
        ...browser(context, profile === 'education' ? full : base), suite, screen, route, file: `${id}.png`, sha256,
        status: 'PASS', overflow: false, violations: [], incomplete: [], layout: { viewport: [width, height], language: locale, theme },
      };
      file(root, `frontend09-final/authenticated/${suite}/${id}.json`, capture);
      file(root, `frontend09-final/authenticated/${suite}/${id}.png`, image);
    }
  }
}

test('CLI rejects missing/stale artifacts, removed named routes/scenarios, and foreign builds even with a fresh mtime', (t) => {
  // An isolated Git repository exercises the real CLI, including a dirty worktree
  // with unchanged HEAD. This never modifies the checkout or its artifacts.
  const repo = workspace(t);
  const repositoryRoot = fileURLToPath(new URL('../../', import.meta.url));
  for (const path of [
    'scripts/ci/frontend09-artifacts.mjs', 'scripts/ci/frontend09-provenance.mjs', 'scripts/ci/frontend09-scenarios.mjs',
    'scripts/ci/browser-verification-groups.mjs', 'apps/frontend/scripts/frontend07-evidence.mjs', 'apps/frontend/scripts/core-e2e-guard.mjs',
  ]) {
    const destination = file(repo, path, '');
    copyFileSync(join(repositoryRoot, path), destination);
  }
  const env = Object.fromEntries(Object.entries(process.env).filter(([key]) => !['GITHUB_SHA', 'GITHUB_RUN_ID', 'GITHUB_RUN_ATTEMPT'].includes(key)));
  const run = (command, ...args) => spawnSync(command, args, { cwd: repo, env, encoding: 'utf8' });
  const success = ({ status, stderr }) => assert.equal(status, 0, stderr);
  const cli = (action, ...args) => run(process.execPath, 'scripts/ci/frontend09-artifacts.mjs', action, 'frontend', 'evidence', ...args);
  const failure = (pattern) => {
    const result = cli('seal');
    assert.equal(result.status, 1, result.stderr);
    assert.match(result.stderr, pattern);
    assert.equal(existsSync(join(repo, 'evidence/frontend09-frontend-manifest.json')), false);
  };
  success(run('git', 'init', '--quiet'));
  file(repo, 'apps/example.txt', 'committed source');
  success(run('git', 'add', '--all'));
  success(run('git', '-c', 'user.email=fixture@example.invalid', '-c', 'user.name=Frontend fixture', '-c', 'commit.gpgsign=false', 'commit', '--quiet', '-m', 'Fixture'));
  file(repo, 'apps/example.txt', 'dirty source tested by the build');
  success(cli('start'));
  file(repo, 'dist/index.html', '<title>Fixture</title>');
  file(repo, 'dist/assets/index.js', '// fixture bundle');
  success(cli('bind-build', 'dist'));
  const root = join(repo, 'evidence');
  const { context } = JSON.parse(readFileSync(join(root, 'frontend09-frontend-build.json'), 'utf8'));
  assert.equal(context.execution, 'local');
  assert.equal(context.sourceDirty, true);
  assert.match(context.sourceDigest, /^[0-9a-f]{64}$/);
  assert.match(context.buildDigest, /^[0-9a-f]{64}$/);
  failure(/Missing artifact: frontend09-route-audit\.json/);

  const { audit, navigation, visual } = frontendFixture(root, context);
  success(cli('seal'));
  const proof = JSON.parse(readFileSync(join(root, 'frontend09-frontend-manifest.json'), 'utf8'));
  assert.equal(proof.runId, context.runId);
  assert.equal(proof.buildDigest, context.buildDigest);

  const [required, ...others] = navigation.rows;
  file(root, navigationPath, { ...navigation, rows: [{ ...required, id: 'unrelated-scenario-with-same-count' }, ...others] });
  failure(/Missing required public navigation scenario: desktop-primary-settings/);
  file(root, navigationPath, { ...navigation, evidence: { ...navigation.evidence, context: { ...context, runId: 'a-different-run' } } });
  failure(/Wrong run, source or build/);
  file(root, navigationPath, navigation);

  const [core, education] = audit.configurations;
  file(root, auditPath, { ...audit, configurations: [{ ...core, records: core.records.map((r) => r.name === 'trash' ? { name: 'filler', path: '/unrelated' } : r) }, education] });
  failure(/Missing or changed static Core route: trash/);
  file(root, auditPath, audit);
  utimesSync(join(root, auditPath), new Date(1000), new Date(1000));
  failure(/Stale artifact: frontend09-route-audit\.json/);
  file(root, auditPath, audit);

  const screenshot = `frontend09/${visual.captures[0].file}`;
  unlinkSync(join(root, screenshot));
  failure(/Missing artifact: frontend09\//);
  file(root, screenshot, 'changed image');
  failure(/Screenshot hash mismatch/);
  file(root, screenshot, image);
  file(repo, 'dist/assets/index.js', '// different bundle');
  failure(/Frontend build changed after binding/);
  file(repo, 'dist/assets/index.js', '// fixture bundle');
  file(repo, 'apps/example.txt', 'different dirty source with the same HEAD');
  failure(/Evidence does not match current worktree \(sourceDigest\)/);
  file(repo, 'apps/example.txt', 'dirty source tested by the build');
  success(cli('seal'));
});

test('browser reads the build marker on a dedicated connection and rejects a different run', async (t) => {
  const root = workspace(t);
  const evidence = join(root, 'screenshots');
  const profile = 'education';
  const { startedAt } = startEvidence(evidence, profile);
  const build = join(root, 'dist');
  const entry = file(root, 'dist/index.html', '<title>Fixture</title>');
  // A synthetic one-write build can finish in the same filesystem clock tick
  // as startEvidence. Exercise both sides of the production freshness check.
  const stale = new Date(startedAt - 2);
  utimesSync(entry, stale, stale);
  assert.throws(() => bindBuild(evidence, profile, build), /Stale or empty frontend build/);
  assert.equal(existsSync(join(build, buildMarker)), false);
  const fresh = new Date(startedAt);
  utimesSync(entry, fresh, fresh);
  const context = bindBuild(evidence, profile, build);
  const cwd = process.cwd();
  const previous = process.env.FRONTEND09_PROFILE;
  try {
    process.chdir(root);
    process.env.FRONTEND09_PROFILE = profile;
    let marker = context;
    let status = 200;
    const page = {
      url: () => 'https://e2e.platform.test/calendar',
      request: {
        async get(url, options) {
          assert.equal(url, `https://e2e.platform.test/${buildMarker}`);
          assert.equal(options.maxRedirects, 0);
          assert.equal(options.headers?.Connection, 'close');
          return { ok: () => status === 200, status: () => status, json: async () => marker };
        },
      },
      evaluate: async () => full,
    };
    assert.deepEqual(await browserEvidence(page), { context, runtimeRoutes: full });
    marker = { ...context, runId: 'another-run' };
    await assert.rejects(browserEvidence(page), /different build or run/);
    status = 302;
    await assert.rejects(browserEvidence(page), /marker unavailable \(302\)/);
  } finally {
    process.chdir(cwd);
    if (previous === undefined) delete process.env.FRONTEND09_PROFILE;
    else process.env.FRONTEND09_PROFILE = previous;
  }
});

test('isolated profiles require their named roles, screens, routes and presentation variants', (t) => {
  const root = workspace(t);
  for (const profile of Object.keys(profiles).filter((name) => name !== 'frontend')) {
    const context = { profile, builtAt: Date.now() - 1000 };
    authenticatedFixture(root, profile, context);
    const manifest = sealEvidence(root, profile, context);
    assert.equal(manifest.status, 'PASS');
    assert.equal(manifest.profile, profile);

    const [suite, [required]] = Object.entries(profiles[profile].captures)[0];
    const name = `frontend09-final/authenticated/${suite}/${required.id}.json`;
    const record = JSON.parse(readFileSync(join(root, name), 'utf8'));
    file(root, name, { ...record, route: '/unrelated' });
    assert.throws(() => sealEvidence(root, profile, context), /Wrong route, viewport, language or theme/);
    file(root, name, record);
    unlinkSync(join(root, name));
    assert.throws(() => sealEvidence(root, profile, context), new RegExp(`Missing required ${suite} capture: ${required.id}`));
    file(root, name, record);
  }
});
