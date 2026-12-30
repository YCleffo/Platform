import assert from 'node:assert/strict';
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import test from 'node:test';

const repo = resolve(import.meta.dirname, '..', '..', '..');
const skipDirs = new Set([
  'node_modules',
  'vendor',
  'runtime',
  'bin',
  'obj',
  '.git',
  'screenshots',
]);
const codeExtensions = new Set([
  '.php',
  '.ts',
  '.vue',
  '.mjs',
  '.js',
  '.json',
  '.yml',
  '.yaml',
  '.cs',
  '.csproj',
  '.sln',
  '.ps1',
]);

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

test('browser upload progress, abort and idle handling have one transport owner', () => {
  assert.deepEqual(
    matching('apps/frontend/src', /new\s+(?:(?:window|globalThis)\.)?XMLHttpRequest\s*\(/),
    ['apps/frontend/src/shared/api/binaryTransfer.ts'],
  );
});

test('browser file downloads and clipboard writes have one owner each', () => {
  assert.deepEqual(
    matching(
      'apps/frontend/src',
      /document\.createElement\(['"]a['"]\)[\s\S]{0,360}(?:\.download\s*=|\.setAttribute\(['"]download['"])/,
    ).filter((path) => !path.endsWith('.spec.ts')),
    ['apps/frontend/src/shared/browser/download.ts'],
  );
  assert.deepEqual(
    matching('apps/frontend/src', /(?:navigator\.)?clipboard\??\.writeText\s*\(/).filter(
      (path) => !path.endsWith('.spec.ts'),
    ),
    ['apps/frontend/src/shared/browser/clipboard.ts'],
  );
});

test('Core and Commercial present recovery codes through the shared component', () => {
  for (const path of [
    'apps/frontend/src/modules/admin/AdminMfaView.vue',
    'apps/frontend/src/modules/commercial/security/MfaSetupDialog.vue',
    'apps/frontend/src/modules/commercial/security/SecuritySettingsView.vue',
    'apps/frontend/src/modules/commercial/operator/OperatorSecurity.vue',
  ]) {
    assert.match(text(join(repo, path)), /<AppRecoveryCodes\b/);
  }
  assert.equal(
    existsSync(join(repo, 'apps/frontend/src/modules/commercial/security/RecoveryCodesPanel.vue')),
    false,
  );
});

test('Vue tooltip consumers import the shared directive in script setup', () => {
  const consumers = matching('apps/frontend/src', /\bv-tooltip\b/).filter((path) =>
    path.endsWith('.vue'),
  );
  for (const path of consumers) {
    assert.match(
      text(join(repo, path)),
      /import\s*\{[^}]*\bvTooltip\b[^}]*\}\s*from\s*['"][^'"]*\/tooltip['"]/,
      path,
    );
  }
});

test('workspace and authentication share the header and only the workspace owns primary navigation', () => {
  const frontend = 'apps/frontend/src';
  const workspace = `${frontend}/app/layouts/AppWorkspaceShell.vue`;
  const consumers = (pattern) =>
    matching(frontend, pattern).filter((path) => path.endsWith('.vue'));
  assert.deepEqual(consumers(/<AppHeader\b/), [
    workspace,
    `${frontend}/app/layouts/PublicLayout.vue`,
  ]);
  assert.deepEqual(consumers(/<AppBottomNav\b/), [workspace]);
  assert.deepEqual(consumers(/<AppMobileMenu\b/), [workspace]);
  assert.deepEqual(consumers(/<AppWorkspaceSidebar\b/), [workspace]);
  assert.deepEqual(consumers(/<h1\b/i), [], 'Page titles must go through AppPageHeader');
  assert.deepEqual(consumers(/<select\b/i), [], 'Use the shared dropdown controls');
  assert.deepEqual(consumers(/<(?:details|summary)\b/i), [], 'Use AppDisclosure');
  assert.deepEqual(consumers(/<input\b[^>]*\btype="range"/), [
    `${frontend}/shared/ui/fields/AppColorField.vue`,
    `${frontend}/shared/ui/fields/AppRange.vue`,
  ]);
});

test('workspace shells share account controls and device preferences', () => {
  const frontend = 'apps/frontend/src';
  assert.deepEqual(matching(frontend, /<AppShellPreferences\b/), [
    `${frontend}/app/layouts/AppWorkspaceShell.vue`,
    `${frontend}/app/layouts/PublicLayout.vue`,
  ]);
  assert.deepEqual(
    matching(frontend, /setAccountInterfacePolicy\(/).filter((path) => path.endsWith('.vue')),
    [`${frontend}/app/layouts/AppWorkspaceShell.vue`],
  );
});

test('Core and Commercial share account security presentation', () => {
  const modules = 'apps/frontend/src/modules';
  const shared = 'apps/frontend/src/shared/ui/settings';
  assert.deepEqual(
    matching('apps/frontend/src', /<AppSessionList\b/).filter((path) => path.endsWith('.vue')),
    [`${shared}/AppSessionSettingsSection.vue`],
  );
  assert.deepEqual(matching(modules, /<AppSessionSettingsSection\b/), [
    `${modules}/admin/AdminSessionsView.vue`,
    `${modules}/commercial/security/SecuritySettingsView.vue`,
  ]);
  assert.deepEqual(
    matching('apps/frontend/src', /<AppAuthenticatorSetup\b/).filter((path) =>
      path.endsWith('.vue'),
    ),
    [`${shared}/AppMfaCodeForm.vue`],
  );
  assert.deepEqual(matching(modules, /<AppMfaCodeForm\b/), [
    `${modules}/admin/AdminMfaView.vue`,
    `${modules}/commercial/operator/OperatorSecurity.vue`,
    `${modules}/commercial/security/MfaSetupDialog.vue`,
  ]);
});

test('Education and admin use the account language and time zone form, and device settings share the language field', () => {
  const modules = 'apps/frontend/src/modules';
  assert.deepEqual(matching(modules, /<AccountLocaleTimeSettings\b/), [
    `${modules}/admin/profile/CorePreferencesView.vue`,
    `${modules}/education/EducationProfileView.vue`,
  ]);
  assert.deepEqual(matching(modules, /<AppLanguageSetting\b/), [
    `${modules}/admin/profile/AccountLocaleTimeSettings.vue`,
    `${modules}/settings/AppearanceThemeSection.vue`,
  ]);
  assert.deepEqual(matching('apps/frontend/src', /core\/admin\/CoreLocaleTimeSettings/), []);
});

test('notification preference reads stay with the scoped notification store', () => {
  assert.deepEqual(
    matching(
      'apps/frontend/src/modules',
      /notificationsApi\.(?:getPreferences|deliverySettings)\s*\(/,
    ),
    ['apps/frontend/src/modules/notifications/useNotifications.ts'],
  );
});

test('homework dates and student file sizes use the shared display formatters', () => {
  const education = 'apps/frontend/src/modules/education';
  assert.deepEqual(matching(`${education}/homework`, /new\s+Intl\.DateTimeFormat\(/), []);
  assert.equal(existsSync(join(repo, education, 'student/studentDocumentsFormat.ts')), false);
  for (const component of [
    'StudentDocumentRow',
    'StudentDocumentVersionsDialog',
    'StudentDocumentsToolbar',
    'StudentDocumentsView',
  ]) {
    assert.match(
      text(join(repo, education, 'student', `${component}.vue`)),
      /from ['"]@\/shared\/formatting\/fileSize['"]/,
    );
  }
});

test('file browsing and attachments share the file identity and folder path presentation', () => {
  const frontend = 'apps/frontend/src';
  for (const component of [
    'modules/storage/DriveFileLink.vue',
    'modules/education/student/StudentDocumentRow.vue',
    'shared/ui/media/FileAttachment.vue',
  ]) {
    const source = text(join(repo, frontend, component));
    assert.match(source, /<AppFileIdentity\b/);
    assert.doesNotMatch(source, /<AppFilePreview\b/);
  }
  for (const component of [
    'modules/storage/DriveToolbar.vue',
    'modules/education/student/StudentDocumentList.vue',
  ]) {
    const source = text(join(repo, frontend, component));
    assert.match(source, /<AppBreadcrumbs\b/);
    assert.doesNotMatch(source, /<nav\b/);
  }
});

test('removed duplicate assessment, storage and tooltip implementations do not reappear', () => {
  for (const path of [
    'apps/backend/src/Education/Application/AssessmentService.php',
    'apps/backend/src/Education/Api/AssessmentAction.php',
    'apps/frontend/src/modules/education/assessment/assessmentApi.ts',
    'apps/frontend/src/modules/education/assessment/AssessmentResultView.vue',
    'apps/frontend/src/shared/api/storage/drive.ts',
    'apps/frontend/src/shared/ui/learning/QuizBuilder.vue',
    'apps/frontend/src/shared/ui/learning/InteractiveQuiz.vue',
    'apps/frontend/src/shared/ui/learning/useQuizEngine.ts',
    'apps/frontend/src/shared/ui/overlays/AppTooltip.vue',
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
  assert.deepEqual(
    matching(
      'apps/backend/src',
      /EducationMessenger|CommercialMessenger|FamilyMessenger|SupportMessenger/,
    ),
    [],
  );
  assert.deepEqual(
    matching(
      'apps/backend/config',
      /EducationMessenger|CommercialMessenger|FamilyMessenger|SupportMessenger/,
    ),
    [],
  );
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
  assert.deepEqual(matching('apps/frontend/src', /defineStore\(['"]notifications['"]/), [
    'apps/frontend/src/modules/notifications/useNotifications.ts',
  ]);
  assert.deepEqual(matching('apps/frontend/src', /new WebSocket\(/), [
    'apps/frontend/src/shared/realtime/realtimeClient.ts',
  ]);
  const pushWorkers = matching('apps/frontend/public', /addEventListener\(['"]push['"]/);
  assert.deepEqual(pushWorkers, ['apps/frontend/public/platform-web-push.js']);
});

test('notification creation and Web Push transport stay canonical', () => {
  assert.deepEqual(matching('apps/backend/src', /INSERT INTO notifications\.items/), [
    'apps/backend/src/Notifications/Application/NotificationDeliveryService.php',
  ]);
  assert.deepEqual(matching('apps/backend/src', /new WebPush\(|Minishlink\\WebPush/), [
    'apps/backend/src/Notifications/Application/WebPushDelivery.php',
  ]);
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
    matching('apps/frontend/src', /role="tablist"|['"]tablist['"]/).filter((file) =>
      file.endsWith('.vue'),
    ),
    ['apps/frontend/src/shared/ui/navigation/AppTabs.vue'],
  );
  assert.deepEqual(
    matching('apps/frontend/src', /role="progressbar"|<progress\b/).filter((file) =>
      file.endsWith('.vue'),
    ),
    ['apps/frontend/src/shared/ui/feedback/AppProgress.vue'],
  );
  assert.deepEqual(
    matching('apps/frontend/src', /<table\b/).filter((file) => file.endsWith('.vue')),
    ['apps/frontend/src/shared/ui/data/AppDataTable.vue'],
  );
  assert.deepEqual(
    matching(
      'apps/frontend/src',
      /\.account-layout__tabs|\.settings-layout__tabs|\.core-security__tabs/,
    ),
    [],
  );
});

test('appearance choices use shared radio fields and Education uses the same theme picker', () => {
  assert.deepEqual(
    matching('apps/frontend/src/modules/settings', /<input\b[^>]*\btype=["']radio["']/).filter(
      (file) => file.endsWith('.vue'),
    ),
    [],
  );
  for (const path of [
    'apps/frontend/src/modules/settings/AppearanceThemeSection.vue',
    'apps/frontend/src/modules/education/EducationProfileView.vue',
  ]) {
    assert.match(text(join(repo, path)), /<ThemePreferenceField\b/);
  }
});

test('Superadmin links to the canonical account and organization workbench', () => {
  const view = text(
    join(repo, 'apps/frontend/src/modules/admin/superadmin/PlatformSuperadminView.vue'),
  );
  for (const route of ['admin-accounts', 'admin-organizations']) assert.ok(view.includes(route));
  assert.deepEqual(
    matching(
      'apps/frontend/src/modules/admin/superadmin',
      /\/core\/(?:accounts|organizations)\b/,
    ).filter((path) => !path.endsWith('.spec.ts')),
    [],
  );
  assert.doesNotMatch(
    text(join(repo, 'apps/frontend/src/shared/api/core/platformAdmin.ts')),
    /\/core\/(?:accounts|organizations)\b/,
  );
});

test('forms use Platform dialogs for in-app confirmations', () => {
  assert.deepEqual(
    matching('apps/frontend/src/modules', /\b(?:globalThis|window)\.confirm\s*\(/),
    [],
  );
});

test('configuration and workbench use the same structured-data view', () => {
  for (const path of [
    'apps/frontend/src/modules/admin/configuration/ConfigValueView.vue',
    'apps/frontend/src/modules/admin/workbench/RecordView.vue',
  ]) {
    const view = text(join(repo, path));
    assert.match(view, /<AppStructuredData\b/);
    assert.doesNotMatch(view, /<(?:dl|ul|ConfigValueView|RecordView)\b/);
  }
  const presenter = text(join(repo, 'apps/frontend/src/shared/ui/surfaces/AppStructuredData.vue'));
  assert.match(presenter, /<AppMetadataList\b/);
});

test('student and family sections use one portal layout, route component and shared calendar', () => {
  const education = join(repo, 'apps/frontend/src/modules/education');
  const routes = text(join(education, 'routes.ts'));
  assert.match(routes, /const portalSection = [^;]+portal\/PortalSectionView\.vue/);
  assert.match(routes, /component: portalSection,\s+meta: \{ parentSection: section/);
  for (const section of ['home', 'diary', 'schedule', 'progress']) {
    const record = routes.split("name: 'education-student-" + section + "',")[1]?.split('},')[0];
    assert.match(record, /component: portalSection/);
    assert.ok(record.includes("studentSection: '" + section + "'"));
  }
  for (const entry of ['student/StudentLayout.vue', 'parent/ParentLayout.vue']) {
    assert.match(text(join(education, entry)), /<EducationPortalLayout\b/);
  }
  for (const entry of ['CalendarView.vue', 'portal/LearningCalendar.vue']) {
    assert.match(text(join(education, entry)), /@\/shared\/ui\/calendar\/AppCalendar\.vue/);
  }
  for (const entry of walk(join(repo, 'apps/frontend/src/shared/ui/calendar'))) {
    assert.doesNotMatch(text(entry), /modules\/education\/|\bedu-/);
  }
  for (const retired of [
    'education.css',
    'parent/parent.css',
    'CalendarMonthView.vue',
    'CalendarTimeGrid.vue',
  ]) {
    assert.equal(existsSync(join(education, retired)), false);
  }
});
