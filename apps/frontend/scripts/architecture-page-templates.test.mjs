import assert from 'node:assert/strict';
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, normalize, relative, resolve } from 'node:path';
import test from 'node:test';

const frontend = resolve(import.meta.dirname, '..');
const source = join(frontend, 'src');

function walk(directory) {
  const files = [];
  for (const entry of readdirSync(directory)) {
    const path = join(directory, entry);
    const stat = statSync(path);
    if (stat.isDirectory()) files.push(...walk(path));
    else if (/\.(vue|css|ts)$/.test(entry)) files.push(path);
  }
  return files;
}

function normalized(path) {
  return relative(source, path).replaceAll('\\', '/');
}

function read(path) {
  return readFileSync(path, 'utf8').replaceAll('\r\n', '\n');
}

const files = walk(source).map((path) => ({ path, name: normalized(path), text: read(path) }));
const modules = files.filter((file) => file.name.startsWith('modules/'));

test('page-level h1 headings belong to canonical page headers', () => {
  const allow = new Set(['modules/admin/AdminTopbar.vue']);
  const offenders = modules
    .filter((file) => file.name.endsWith('.vue') && /<h1[\s>]/.test(file.text))
    .filter((file) => !allow.has(file.name))
    .map((file) => file.name);
  assert.deepEqual(offenders, [], 'render the page title through AppPageHeader/AppCollectionPage/AppEntityPage/AppFormPage/AppSettingsPage');
});

test('typical pages do not re-implement settings shells', () => {
  const shells = files
    .filter((file) => file.name.startsWith('modules/'))
    .filter((file) => file.name.endsWith('.vue'))
    .filter((file) => /class="[^"]*(?:settings-page__header|settings-view__header|settings-layout__header)/.test(file.text))
    .map((file) => file.name);
  assert.deepEqual(shells, [], 'settings pages must use AppSettingsPage/AppSettingsSection/AppSettingsRow');
});

test('tables are owned by AppTable/AppDataTable', () => {
  const allow = new Set([
    'modules/education/JournalView.vue',
    'modules/education/AttendanceView.vue',
    'modules/admin/rbac/RbacMatrixView.vue',
  ]);
  const offenders = modules
    .filter((file) => file.name.endsWith('.vue') && /<table[\s>]/.test(file.text))
    .filter((file) => !allow.has(file.name))
    .map((file) => file.name);
  assert.deepEqual(offenders, [], 'use AppDataTable or AppTable; specialized matrices require an explicit allowlist entry');
});

test('page containers do not redeclare canonical page widths', () => {
  const pattern = /(?:^|[;{\s])max-width:\s*(?:1080|1120|1200|1440)px/;
  const allow = new Set(['modules/admin/AdminLayout.vue']);
  const offenders = modules
    .filter((file) => (file.name.endsWith('.vue') || file.name.endsWith('.css')) && pattern.test(file.text))
    .filter((file) => !allow.has(file.name))
    .map((file) => file.name);
  assert.deepEqual(offenders, [], 'page width belongs to AppPage variants; application shells keep their own width');
});

test('module styles do not patch shared UI internals', () => {
  const offenders = modules
    .filter((file) => file.name.endsWith('.vue') && /:deep\(/.test(file.text))
    .map((file) => file.name);
  assert.deepEqual(offenders, [], 'extend the canonical shared component instead of reaching into it');
});

test('module styles do not bypass tokens or transitions', () => {
  const important = modules
    .filter((file) => (file.name.endsWith('.vue') || file.name.endsWith('.css')) && /!important/.test(file.text))
    .map((file) => file.name);
  assert.deepEqual(important, [], 'fix the owning component styles instead of using !important');

  const transitions = files
    .filter((file) => (file.name.endsWith('.vue') || file.name.endsWith('.css')) && /transition:\s*all\b/.test(file.text))
    .map((file) => file.name);
  assert.deepEqual(transitions, [], 'use explicit transition properties with --theme-transition');
});

test('tabs are rendered by AppTabs', () => {
  const offenders = files
    .filter((file) => file.name.endsWith('.vue') && file.name !== 'shared/ui/navigation/AppTabs.vue')
    .filter((file) => /role="tablist"/.test(file.text))
    .map((file) => file.name);
  assert.deepEqual(offenders, [], 'tab semantics belong to AppTabs');
});

test('route components adopt a canonical page or section template', () => {
  const routeFiles = ['app/router/index.ts', 'modules/education/routes.ts'].map((name) =>
    join(source, name),
  );
  const components = new Set();
  for (const routeFile of routeFiles) {
    const routeSource = read(routeFile);
    for (const match of routeSource.matchAll(/import\(\s*['"]([^'"]+\.vue)['"]\s*\)/g)) {
      const target = match[1];
      const path = target.startsWith('@/')
        ? join(source, target.slice(2))
        : normalize(join(dirname(routeFile), target));
      if (existsSync(path)) components.add(path);
    }
    for (const match of routeSource.matchAll(/from\s+['"]([^'"]+\.vue)['"]/g)) {
      const target = match[1];
      if (!target.startsWith('@/')) continue;
      const path = join(source, target.slice(2));
      if (existsSync(path)) components.add(path);
    }
  }

  const allow = new Set([
    'app/layouts/AppLayout.vue',
    'app/layouts/AuthLayout.vue',
    'modules/admin/AdminLayout.vue',
    'modules/education/EducationLayout.vue',
    'modules/admin/AdminResourcePageView.vue',
    'modules/chat/UniversalChatPage.vue',
    'modules/education/assessment/StudentAssessmentRunner.vue',
    'modules/education/assessment/AssessmentEditorView.vue',
  ]);
  const canonical =
    /from\s+['"]@\/shared\/ui\/(?:pages\/(?:AppPage|AppPageHeader|AppPageSection|AppCollectionPage|AppEntityPage|AppFormPage)\.vue|settings\/(?:AppSettingsPage|AppSettingsSection|AppSettingsRow)\.vue|surfaces\/AppFormShell\.vue)['"]/;
  const offenders = [];
  for (const path of components) {
    const name = normalized(path);
    if (allow.has(name)) continue;
    if (!canonical.test(read(path))) offenders.push(name);
  }
  assert.deepEqual(offenders, [], 'route components must compose AppPage/AppCollectionPage/AppEntityPage/AppFormPage/AppSettingsPage or their canonical sections');
});
