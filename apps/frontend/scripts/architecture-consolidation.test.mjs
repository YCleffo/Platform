import assert from 'node:assert/strict';
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import test from 'node:test';

const repo = resolve(import.meta.dirname, '..', '..', '..');
const skipDirs = new Set(['node_modules', 'vendor', 'runtime', 'bin', 'obj', '.git', 'screenshots']);
const codeExtensions = new Set(['.php', '.ts', '.vue', '.mjs', '.js', '.json', '.yml', '.yaml', '.cs', '.csproj', '.sln', '.ps1']);

function walk(directory) {
  if (!existsSync(directory)) return [];
  const files = [];
  for (const entry of readdirSync(directory)) {
    if (skipDirs.has(entry)) continue;
    const path = join(directory, entry);
    const stat = statSync(path);
    if (stat.isDirectory()) files.push(...walk(path));
    else if (codeExtensions.has(path.slice(path.lastIndexOf('.')))) files.push(path);
  }
  return files;
}

function text(path) {
  return readFileSync(path, 'utf8');
}

function matching(root, pattern) {
  const hits = [];
  for (const file of walk(join(repo, root))) {
    if (/(^|[\\/])migrations[\\/]/.test(file)) continue;
    if (pattern.test(text(file))) hits.push(relative(repo, file).replaceAll('\\', '/'));
  }
  return hits;
}

test('removed assessment and runtime facades do not reappear', () => {
  for (const path of [
    'apps/backend/src/Education/Application/AssessmentService.php',
    'apps/backend/src/Education/Api/AssessmentAction.php',
    'apps/frontend/src/modules/education/assessment/assessmentApi.ts',
    'apps/frontend/src/modules/education/assessment/AssessmentResultView.vue',
    'apps/frontend/scripts/legacy-core-e2e-runtime.mjs',
    'contracts/openapi/education-assessments.yaml',
  ]) {
    assert.equal(existsSync(join(repo, path)), false, `${path} must stay removed`);
  }
});

test('Education routes expose the canonical Activity API only', () => {
  const routes = text(join(repo, 'apps/backend/config/common/education-routes.php'));
  assert.doesNotMatch(routes, /AssessmentAction|'\/assessments|'\/question-bank/);
});

test('legacy activity identifiers and config adapters do not return', () => {
  assert.deepEqual(matching('apps/backend/src', /kiberone-(typing|logic)/), []);
  assert.deepEqual(matching('apps/backend/config', /kiberone-(typing|logic)/), []);
  assert.deepEqual(matching('apps/frontend/src', /kiberone-(typing|logic)/), []);
  const code = text(join(repo, 'apps/backend/src/Education/Application/ActivityCode.php'));
  assert.doesNotMatch(code, /configAliases|toEducationConfig|durationSeconds|roundCount/);
});

test('module-specific messenger runtimes stay removed', () => {
  assert.deepEqual(matching('apps/backend/src', /EducationMessenger|CommercialMessenger|FamilyMessenger|SupportMessenger/), []);
  assert.deepEqual(matching('apps/backend/config', /EducationMessenger|CommercialMessenger|FamilyMessenger|SupportMessenger/), []);
});

test('the retired KiberOne agent is not referenced by the canonical agent tree or CI', () => {
  const hits = [];
  for (const root of ['apps/agent', '.github', 'scripts']) {
    for (const file of walk(join(repo, root))) {
      if (/KiberOne\.Agent/.test(text(file))) hits.push(relative(repo, file).replaceAll('\\', '/'));
    }
  }
  assert.deepEqual(hits, []);
});

test('frontend consumers do not reintroduce the removed assessment client', () => {
  assert.deepEqual(matching('apps/frontend/src', /assessmentApi|requireLegacyCoreRuntime/), []);
});

test('notifications keep one store, one realtime client and one Service Worker', () => {
  assert.deepEqual(
    matching('apps/frontend/src', /defineStore\(['"]notifications['"]/),
    ['apps/frontend/src/modules/notifications/useNotifications.ts'],
  );
  assert.deepEqual(
    matching('apps/frontend/src', /new WebSocket\(/),
    ['apps/frontend/src/shared/realtime/realtimeClient.ts'],
  );
  const pushWorkers = matching('apps/frontend/public', /addEventListener\(['"]push['"]/);
  assert.deepEqual(pushWorkers, ['apps/frontend/public/platform-web-push.js']);
});

test('notification creation and Web Push transport stay canonical', () => {
  assert.deepEqual(
    matching('apps/backend/src', /INSERT INTO notifications\.items/),
    ['apps/backend/src/Notifications/Application/NotificationDeliveryService.php'],
  );
  assert.deepEqual(
    matching('apps/backend/src', /new WebPush\(|Minishlink\\WebPush/),
    ['apps/backend/src/Notifications/Application/WebPushDelivery.php'],
  );
});

test('shared UI primitives keep one canonical implementation', () => {
  for (const path of [
    'apps/frontend/src/modules/commercial/account/AccountPagination.vue',
    'apps/frontend/src/modules/notifications/NotificationPagination.vue',
    'apps/frontend/src/modules/notifications/NotificationCategoryTabs.vue',
  ]) {
    assert.equal(existsSync(join(repo, path)), false, `${path} must stay removed`);
  }
  assert.deepEqual(
    matching('apps/frontend/src', /role="tablist"|['"]tablist['"]/).filter((file) => file.endsWith('.vue')),
    ['apps/frontend/src/shared/ui/navigation/AppTabs.vue'],
  );
  assert.deepEqual(
    matching('apps/frontend/src', /role="progressbar"/).filter((file) => file.endsWith('.vue')),
    ['apps/frontend/src/shared/ui/feedback/AppProgress.vue'],
  );
  assert.deepEqual(
    matching('apps/frontend/src', /\.account-layout__tabs|\.settings-layout__tabs|\.core-security__tabs/),
    [],
  );
});