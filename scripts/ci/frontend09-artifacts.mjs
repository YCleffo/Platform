import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, readFileSync, readdirSync, statSync, unlinkSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { groups } from './browser-verification-groups.mjs';
import { bindBuild, evidenceContext, startEvidence } from './frontend09-provenance.mjs';
import { baseRoutes, captureKey, educationRoutes, profiles, publicCaptures, publicNavigation } from './frontend09-scenarios.mjs';

const capturesRoot = 'frontend09-final/authenticated';
const navigationFile = 'frontend09-closeout-navigation/public-routes.json';
const routeAuditFile = 'frontend09-route-audit.json';
const visualFile = 'frontend09/visual-report.json';

function keyed(entries, key, label) {
  assert.ok(Array.isArray(entries), `Missing ${label} collection`);
  const index = new Map();
  for (const entry of entries) {
    const identity = key(entry);
    assert.ok(typeof identity === 'string' && identity && !index.has(identity), `Invalid or duplicate ${label}: ${identity}`);
    index.set(identity, entry);
  }
  return index;
}

function requiredRoutes(records, educationEnabled, label) {
  const index = keyed(records.filter(({ name }) => name !== null), ({ name }) => name, `${label} route`);
  for (const [name, path] of Object.entries({ ...baseRoutes, ...(educationEnabled ? educationRoutes : {}) })) {
    assert.equal(index.get(name)?.path, path, `Missing or changed ${label} route: ${name} (${path})`);
  }
  if (!educationEnabled) {
    for (const name of Object.keys(educationRoutes)) assert.ok(!index.has(name), `Unexpected ${label} route: ${name}`);
  }
  return index;
}

function sameNamedRoutes(actual, expected, label, production = false) {
  // The component showcase is intentionally present in Vitest and the test-mode
  // preview, and intentionally not registered in the production build.
  const inventory = (entries) => [...entries]
    .filter(([name]) => !production || name !== 'dev-components')
    .map(([name, { path }]) => `${name} ${path}`).sort();
  if (production) assert.ok(!actual.has('dev-components'), `${label} unexpectedly registered the component demo`);
  assert.deepEqual(inventory(actual), inventory(expected), `${label} differs from the audited registry`);
}

function staticInventory(routes, provenance) {
  assert.deepEqual(routes.evidence, provenance, `Wrong run, source or build: ${routeAuditFile}`);
  assert.deepEqual(routes.configurations.map(({ educationEnabled }) => educationEnabled), [false, true], 'Both router configurations are required');
  const [core, education] = routes.configurations.map(({ educationEnabled, records }) => requiredRoutes(records, educationEnabled, `static ${educationEnabled ? 'Education' : 'Core'}`));
  for (const [name, record] of core) assert.deepEqual(education.get(name), record, `Education changed a Core route: ${name}`);
  // AppTabs accepts destination objects without literal RouterLink templates.
  // Those destinations are also exercised by the browser tab suites.
  sameNamedRoutes(requiredRoutes(routes.routes, true, 'route manifest'), education, 'Manifest route inventory');
  assert.ok(routes.links.length > 0 && !routes.links.some(({ status }) => status === 'broken'), 'Missing or broken static links');
  assert.deepEqual(routes.runtimeLinks.map(({ classification, ...link }) => {
    assert.ok(['ROLE_RESTRICTED', 'CONTEXT_DEPENDENT', 'INTERNAL', 'NOT_VERIFIED'].includes(classification));
    return link;
  }), routes.links.filter(({ status }) => status === 'browser-verification'), 'Runtime link inventory is incomplete');
  return { core, education };
}

function captureDetails(record, expected, file) {
  assert.deepEqual(record, expected, `Wrong route, viewport, language or theme for capture: ${file}`);
}

export function sealEvidence(root, profile, provenance) {
  const job = profiles[profile];
  assert.ok(job, 'Unknown evidence profile');
  const artifacts = [];
  const versions = new Set();
  function collect(file) {
    const location = join(root, file);
    assert.ok(existsSync(location), `Missing artifact: ${file}`);
    const stat = statSync(location);
    assert.ok(stat.isFile() && stat.size > 0, `Empty artifact: ${file}`);
    assert.ok(stat.mtimeMs >= provenance.builtAt - 1, `Stale artifact: ${file}`);
    const bytes = readFileSync(location);
    const sha256 = createHash('sha256').update(bytes).digest('hex');
    artifacts.push({ file, sha256, size: bytes.length });
    return { bytes, sha256 };
  }
  const json = (file) => JSON.parse(collect(file).bytes.toString('utf8'));
  function screenshot(folder, file, expected) {
    assert.match(file, /^[a-z0-9-]+\.png$/);
    assert.match(expected, /^[0-9a-f]{64}$/);
    assert.equal(collect(`${folder}/${file}`).sha256, expected, `Screenshot hash mismatch: ${file}`);
  }
  function browser(report, file, educationEnabled) {
    assert.deepEqual(report.evidence?.context, provenance, `Wrong run, source or build: ${file}`);
    assert.ok(typeof report.browserVersion === 'string' && report.browserVersion.trim(), `Missing browser version: ${file}`);
    versions.add(report.browserVersion);
    return requiredRoutes(report.evidence.runtimeRoutes, educationEnabled, `${file} runtime`);
  }
  const { core, education } = staticInventory(json(routeAuditFile), provenance);
  if (profile === 'frontend') {
    const timings = json('verify-timings.json');
    assert.deepEqual(timings.evidence, provenance, 'Wrong run, source or build: verify-timings.json');
    assert.deepEqual(timings.results.map(({ script }) => script).sort(), groups.flatMap(({ scripts }) => scripts).sort(), 'Browser suite is incomplete');
    for (const result of timings.results) {
      assert.equal(result.exitCode, 0, result.script);
      assert.match(result.script, /^verify-[a-z0-9-]+\.mjs$/);
      collect(`verify-logs/${result.script.replace(/\.mjs$/, '.log')}`);
    }
    const navigation = json(navigationFile);
    sameNamedRoutes(browser(navigation, navigationFile, false), core, 'Public navigation runtime route inventory');
    const rows = keyed(navigation.rows, ({ id }) => id, 'public navigation scenario');
    for (const [id, [start, destination, width]] of Object.entries(publicNavigation)) {
      const row = rows.get(id);
      assert.ok(row, `Missing required public navigation scenario: ${id}`);
      assert.equal(row.start, start, id);
      assert.equal(row.expectedUrl, destination, id);
      assert.equal(row.actualUrl, destination, id);
      assert.deepEqual(row.viewport, { width, height: 852 }, id);
      assert.equal(row.mode, 'public-preview', id);
    }
    for (const [id, row] of rows) {
      assert.equal(row.classification, 'VERIFIED', id);
      assert.equal(row.verdict, 'PASS', id);
      assert.ok(row.evidence && Object.keys(row.evidence).length > 0, `Missing browser observations: ${id}`);
    }

    const visual = json(visualFile);
    sameNamedRoutes(browser(visual, visualFile, false), core, 'Public visual runtime route inventory');
    assert.deepEqual(visual.pageErrors, []);
    const captures = keyed(visual.captures, (entry) => captureKey(entry.label, entry.width, entry.height, entry.locale, entry.theme), 'public visual capture');
    for (const { id, ...expected } of publicCaptures) {
      const capture = captures.get(id);
      assert.ok(capture, `Missing required public visual capture: ${id}`);
      captureDetails({ screen: capture.label, route: capture.path, width: capture.width, height: capture.height, locale: capture.locale, theme: capture.theme }, expected, id);
    }
    for (const [id, entry] of captures) {
      assert.deepEqual(entry.violations, [], id);
      assert.equal(entry.file, `${id}.png`);
      screenshot('frontend09', entry.file, entry.sha256);
    }
  } else {
    for (const file of job.results) assert.equal(json(file).passed, true, file);
    for (const [suite, required] of Object.entries(job.captures)) {
      const folder = `${capturesRoot}/${suite}`;
      assert.ok(existsSync(join(root, folder)), `Missing required capture role: ${suite}`);
      const files = new Set(readdirSync(join(root, folder)).filter((file) => file.endsWith('.json') && file !== 'navigation-metrics.json'));
      for (const { id } of required) assert.ok(files.has(`${id}.json`), `Missing required ${suite} capture: ${id}`);
      const byId = new Map(required.map(({ id, ...expected }) => [id, expected]));
      for (const file of [...files].sort()) {
        const location = `${folder}/${file}`;
        const record = json(location);
        assert.equal(record.suite, suite, location);
        assert.equal(record.status, 'PASS', location);
        assert.equal(record.overflow, false, location);
        assert.deepEqual(record.violations, [], location);
        assert.ok(Array.isArray(record.incomplete), location);
        const educationEnabled = profile === 'education';
        sameNamedRoutes(browser(record, location, educationEnabled), educationEnabled ? education : core, `${suite} runtime route inventory`, true);
        const { viewport: [width, height], language: locale, theme } = record.layout;
        const id = captureKey(record.screen, width, height, locale, theme);
        assert.equal(file, `${id}.json`, location);
        assert.equal(record.file, `${id}.png`, location);
        const expected = byId.get(id);
        if (expected) captureDetails({ screen: record.screen, route: record.route, width, height, locale, theme }, expected, id);
        screenshot(folder, record.file, record.sha256);
      }
    }
  }
  return { ...provenance, status: 'PASS', exitCode: 0, profile, environment: job.environment, browserVersions: [...versions], artifacts };
}

if (process.argv[1] && fileURLToPath(import.meta.url) === resolve(process.argv[1])) {
  const [, , action, profile, root = 'screenshots', directory] = process.argv;
  assert.ok(Object.hasOwn(profiles, profile), `Unknown evidence profile: ${profile}`);
  if (action === 'start') {
    startEvidence(root, profile);
  } else if (action === 'bind-build') {
    assert.ok(directory, 'Specify the directory of the disposable preview build');
    bindBuild(root, profile, directory);
  } else if (action === 'route-audit') {
    const evidence = evidenceContext(root, profile, process.env, true);
    const command = spawnSync(process.execPath, ['node_modules/vitest/vitest.mjs', 'run', 'src/app/router/routeAudit.spec.ts'], {
      env: { ...process.env, FRONTEND09_ROUTE_AUDIT: resolve(root, routeAuditFile), FRONTEND09_ROUTE_EVIDENCE: JSON.stringify(evidence) },
      stdio: 'inherit',
    });
    if (command.error) throw command.error;
    assert.equal(command.status, 0, 'Route audit failed');
  } else {
    assert.equal(action, 'seal');
    const target = join(root, `frontend09-${profile}-manifest.json`);
    if (existsSync(target)) unlinkSync(target);
    const provenance = evidenceContext(root, profile, process.env, true);
    const manifest = sealEvidence(root, profile, provenance);
    writeFileSync(target, JSON.stringify(manifest, null, 2) + '\n', { flag: 'wx' });
    console.log(`Verified ${manifest.artifacts.length} fresh artifacts for ${profile} (${provenance.sourceSha}, run ${provenance.runId}/${provenance.attempt}).`);
  }
}
