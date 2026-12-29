import assert from 'node:assert/strict';
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import test from 'node:test';
import ts from 'typescript';
import { parse } from 'vue/compiler-sfc';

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

const canonicalPage =
  /(?:pages\/App(?:Page|PageHeader|PageSection|CollectionPage|EntityPage|FormPage)|settings\/AppSettings(?:Page|Section|Row)|surfaces\/App(?:FormShell|SignInForm))\.vue$/;
const canonicalFrame =
  /^shared\/ui\/(?:pages\/App(?:Page|PageSection|CollectionPage|EntityPage|FormPage)|settings\/AppSettings(?:Page|Section)|surfaces\/App(?:FormShell|SignInForm))\.vue$/;
const headingOwner =
  /(?:pages\/App(?:PageHeader|PageSection|CollectionPage|EntityPage|FormPage)|settings\/AppSettings(?:Page|Section)|surfaces\/App(?:FormShell|SignInForm))\.vue$/;
const forbiddenScrollHelp =
  /tableScrollHint|scrollHelp|прокрутите\s+таблицу|смахните.{0,35}столбц|scroll (?:the )?table|swipe.{0,35}(?:columns|table)/iu;
const sharedControlTokens =
  /(?:^|[;{\s])--(?:accent(?:-hover|-pressed)?|on-accent|surface(?:-hover)?|text-[123]|border|control-h-[sml]|focus-ring)\s*:/m;

function imports(code) {
  const ast = ts.createSourceFile('component.ts', code, ts.ScriptTarget.Latest, true);
  const references = [];
  function visit(node) {
    if (ts.isImportDeclaration(node) && ts.isStringLiteral(node.moduleSpecifier)) {
      references.push({
        path: node.moduleSpecifier.text,
        component: node.importClause?.name?.text,
      });
    } else if (
      ts.isExportDeclaration(node) &&
      node.moduleSpecifier &&
      ts.isStringLiteral(node.moduleSpecifier)
    ) {
      references.push({ path: node.moduleSpecifier.text });
    } else if (
      ts.isImportTypeNode(node) &&
      ts.isLiteralTypeNode(node.argument) &&
      ts.isStringLiteral(node.argument.literal)
    ) {
      references.push({ path: node.argument.literal.text });
    } else if (
      ts.isCallExpression(node) &&
      node.expression.kind === ts.SyntaxKind.ImportKeyword &&
      node.arguments.length === 1 &&
      ts.isStringLiteral(node.arguments[0])
    ) {
      references.push({ path: node.arguments[0].text });
    }
    ts.forEachChild(node, visit);
  }
  visit(ast);
  return references;
}

function sourcePath(owner, target) {
  if (target.startsWith('@/')) return join(source, target.slice(2));
  if (target.startsWith('.')) return resolve(dirname(owner), target);
  return null;
}

function templateElements(root) {
  if (!root || !Array.isArray(root.children)) return [];
  return root.children.flatMap((node) =>
    node.type === 1 ? [node, ...templateElements(node)] : [],
  );
}

function templateRoots(root) {
  return (root?.children ?? []).flatMap((node) =>
    node.type !== 1 ? [] : node.tag === 'template' ? templateRoots(node) : [node],
  );
}

function componentTag(name) {
  return name.replace(/\B([A-Z])/g, '-$1').toLowerCase();
}

function inspectVue(file) {
  const { descriptor, errors } = parse(file.text, { filename: file.name });
  assert.deepEqual(errors, [], file.name);
  const references = imports(
    [descriptor.script?.content, descriptor.scriptSetup?.content].filter(Boolean).join('\n'),
  );
  const elements = templateElements(descriptor.template?.ast);
  const bindings = new Map(
    references
      .filter(({ component }) => component)
      .map(({ path, component }) => [componentTag(component), path]),
  );
  const roots = templateRoots(descriptor.template?.ast);
  const owner = (node) => {
    const reference = bindings.get(componentTag(node.tag));
    const target = reference && sourcePath(file.path, reference);
    return target ? normalized(target) : '';
  };
  const hasLocalPageRoot = roots.some(
    (node) => node.tagType === 0 || owner(node) === 'shared/ui/pages/AppPageHeader.vue',
  );
  const renderedPage = !hasLocalPageRoot && roots.some((node) => canonicalFrame.test(owner(node)));
  return { descriptor, references, elements, bindings, roots, hasLocalPageRoot, renderedPage };
}

test('analytics consumers render the shared metric, chart and capacity surfaces', () => {
  const expected = {
    'modules/admin/AdminDashboardView.vue': ['AppMetricGrid', 'AppMetricCard'],
    'modules/admin/AdminCountChart.vue': ['AppBarChart'],
    'modules/admin/superadmin/SuperadminHealthGrid.vue': ['AppCapacityMeter'],
    'modules/workspace/WorkspaceDashboardView.vue': ['AppMetricGrid', 'AppMetricCard'],
    'modules/commercial/analytics/AccountAnalyticsView.vue': [
      'AppMetricGrid',
      'AppMetricCard',
      'AppBarChart',
    ],
    'modules/commercial/usage/UsageCounters.vue': ['AppCapacityMeter'],
    'modules/education/ActivityProgressPanel.vue': [
      'AppMetricGrid',
      'AppMetricCard',
      'AppTimeSeries',
    ],
    'modules/education/StudentView.vue': ['AppMetricGrid', 'AppMetricCard'],
    'modules/education/portal/LearningAnalytics.vue': ['AppMetricGrid', 'AppBarChart'],
    'modules/education/portal/PortalSectionView.vue': ['AppMetricGrid', 'AppMetricCard'],
    'modules/education/homework/HomeworkSummary.vue': ['AppMetricGrid', 'AppMetricCard'],
    'modules/activity/ActivityCatalogView.vue': ['AppMetricGrid', 'AppMetricCard'],
    'modules/activity/components/UnifiedAttemptResultPanel.vue': ['AppMetricGrid', 'AppMetricCard'],
    'modules/activity/typing/TypingHistory.vue': [
      'AppMetricGrid',
      'AppMetricCard',
      'AppTimeSeries',
    ],
    'modules/activity/typing/TypingResults.vue': [
      'AppMetricGrid',
      'AppMetricCard',
      'AppTimeSeries',
    ],
  };
  for (const [name, components] of Object.entries(expected)) {
    const file = files.find((item) => item.name === name);
    assert.ok(file, name);
    const { bindings, elements } = inspectVue(file);
    for (const component of components) {
      assert.ok(
        elements.some(({ tag }) => {
          const target = bindings.get(componentTag(tag));
          return (
            target &&
            sourcePath(file.path, target) === join(source, 'shared/ui/data', `${component}.vue`)
          );
        }),
        `${name} must render ${component}`,
      );
    }
  }
  const localMetricStyles = modules
    .filter((file) => file.name.endsWith('.vue'))
    .filter((file) =>
      inspectVue(file).descriptor.styles.some((style) =>
        /--type-metric-number-/.test(style.content),
      ),
    )
    .map((file) => file.name);
  assert.deepEqual(localMetricStyles, [], 'metric typography belongs to AppMetricCard');
});

test('module forms and shared form surfaces use the canonical native form and actions', () => {
  const rawForms = modules
    .filter((file) => file.name.endsWith('.vue'))
    .filter((file) => inspectVue(file).elements.some(({ tag }) => tag === 'form'))
    .map(({ name }) => name);
  assert.deepEqual(rawForms, []);

  const singleFormDialogs = [];
  for (const file of modules.filter(({ name }) => name.endsWith('.vue'))) {
    const { elements, bindings } = inspectVue(file);
    for (const dialog of elements.filter(({ tag }) =>
      /(?:^|\/)overlays\/AppDialog\.vue$/.test(bindings.get(componentTag(tag)) ?? ''),
    )) {
      const forms = templateElements(dialog).filter(({ tag }) =>
        /(?:^|\/)pages\/AppFormPage\.vue$/.test(bindings.get(componentTag(tag)) ?? ''),
      );
      if (forms.length === 1) singleFormDialogs.push(file.name);
    }
  }
  assert.deepEqual(singleFormDialogs, [], 'standalone modal forms render AppFormDialog');

  const formOwner = 'shared/ui/surfaces/AppForm.vue';
  const actionsOwner = 'shared/ui/surfaces/AppFormActions.vue';
  const consumers = [
    ['shared/ui/pages/AppFormPage.vue', formOwner],
    ['shared/ui/surfaces/AppFormShell.vue', formOwner],
    ['shared/ui/overlays/AppFormDialog.vue', formOwner],
    ['shared/ui/overlays/AppFormDialog.vue', actionsOwner],
    ['shared/ui/overlays/AppConfirmDialog.vue', actionsOwner],
    [formOwner, actionsOwner],
  ];
  for (const [consumer, owner] of consumers) {
    const file = files.find(({ name }) => name === consumer);
    assert.ok(file, consumer);
    const { elements, bindings } = inspectVue(file);
    assert.ok(
      elements.some(({ tag }) => {
        const target = bindings.get(componentTag(tag));
        return target && sourcePath(file.path, target) === join(source, owner);
      }),
      `${consumer} must render ${owner}`,
    );
  }
});

function routeRendersPage(path, visiting = new Set()) {
  if (visiting.has(path)) return false;
  const name = normalized(path);
  const { renderedPage, roots, bindings, hasLocalPageRoot } = inspectVue({
    name,
    path,
    text: read(path),
  });
  if (renderedPage) return true;
  if (hasLocalPageRoot) return false;
  visiting.add(path);
  return roots.some((root) => {
    const reference = bindings.get(componentTag(root.tag));
    const target = reference ? sourcePath(path, reference) : null;
    if (target === join(source, 'app/layouts/AppWorkspaceShell.vue'))
      return templateElements(root).some(({ tag }) => componentTag(tag) === 'router-view');
    if (target === join(source, 'app/layouts/AppWorkspaceSection.vue')) {
      // A section contributes controls through its parent's persistent shell.
      // Verify the actual outlet at both ends of this composition.
      const owner = join(source, 'app/layouts/AppLayout.vue');
      const section = inspectVue({ name: normalized(target), path: target, text: read(target) });
      return section.roots.length === 1 && section.roots[0].tag === 'slot' &&
        templateElements(root).some(({ tag }) => componentTag(tag) === 'router-view') &&
        read(owner).includes('provideWorkspaceSection()') &&
        routeRendersPage(owner, new Set(visiting));
    }
    return (
      target?.endsWith('.vue') && existsSync(target) && routeRendersPage(target, new Set(visiting))
    );
  });
}

function standardPageViolations(file, { route = false, specializedTable = false } = {}) {
  const { descriptor, references, elements, bindings, renderedPage } = inspectVue(file);
  const violations = new Set();
  if (route && !renderedPage) violations.add('missing rendered page template');
  if (
    elements.some(
      (node) =>
        headingOwner.test(bindings.get(componentTag(node.tag)) ?? '') &&
        node.props.some((prop) =>
          ['description', 'subtitle'].includes(prop.type === 7 ? prop.arg?.content : prop.name),
        ),
    )
  )
    violations.add('prose below a standard heading');
  if (
    elements.some(
      (node) =>
        /(?:^|\/)feedback\/AppErrorState\.vue$/.test(bindings.get(componentTag(node.tag)) ?? '') &&
        node.props.some((prop) => {
          const name = prop.type === 7 ? prop.arg?.content : prop.name;
          return (
            (prop.type === 7 && prop.name === 'on' && name === 'action') ||
            /^(?:action-label|actionLabel)$/.test(name ?? '')
          );
        }),
    )
  )
    violations.add('outdated error retry contract');
  if (
    file.name.startsWith('shared/ui/') &&
    references.some(({ path }) => {
      const target = sourcePath(file.path, path);
      return target !== null && normalized(target).startsWith('modules/');
    })
  )
    violations.add('shared UI depends on a feature');
  if (file.name.startsWith('modules/')) {
    for (const node of elements) {
      if (
        node.tag === 'input' &&
        node.props.some(
          (prop) =>
            prop.type === 6 &&
            prop.name === 'type' &&
            ['search', 'checkbox', 'radio'].includes(prop.value?.content),
        )
      )
        violations.add('native copy of a canonical control');
      if (node.tag === 'h1') violations.add('native page heading');
      if (node.tag === 'table' && !specializedTable) violations.add('local table');
      if (
        /\/pages\/AppCollectionPage\.vue$/.test(bindings.get(componentTag(node.tag)) ?? '') &&
        node.children.some((child) => child.type === 1 && /(?:Dialog|Modal)$/.test(child.tag))
      )
        violations.add('collection overlay inside the stateful content slot');
      const attr = (name) =>
        node.props.find((prop) => prop.type === 6 && prop.name === name)?.value?.content;
      const component = bindings.get(componentTag(node.tag)) ?? '';
      if (/(?:\/|^)App(?:CollectionPage|Pagination)\.vue$/.test(component)) {
        const cursor = attr('mode') === 'cursor';
        if (
          node.props.some(
            (prop) =>
              prop.type === 7 &&
              prop.name === 'on' &&
              (prop.arg?.content === 'prev' || (!cursor && prop.arg?.content === 'next')),
          )
        )
          violations.add('local pagination direction handler');
      }
      if (
        (node.tag === 'nav' || attr('role') === 'navigation') &&
        templateElements(node).some(
          (child) =>
            child.props.some(
              (prop) =>
                prop.type === 6 && prop.name === 'aria-current' && prop.value?.content === 'page',
            ) ||
            child.props.some(
              (prop) =>
                prop.type === 7 &&
                prop.arg?.content === 'aria-current' &&
                /['"]page['"]/.test(prop.exp?.content ?? ''),
            ),
        ) &&
        templateElements(node).some((child) => child.tag === 'button')
      )
        violations.add('local pagination');
      if (node.props.some((prop) => prop.type === 7 && prop.name === 'for')) {
        const row = templateElements(node);
        const labelled = row.some((child) => child.tag === 'label');
        const control = row.some(
          (child) =>
            ['select', 'input'].includes(child.tag) ||
            /\/fields\/App(?:Dropdown|Switch|Checkbox|Input)\.vue$/.test(
              bindings.get(componentTag(child.tag)) ?? '',
            ),
        );
        if (
          labelled &&
          control &&
          (node.tag === 'div' || node.tag === 'li') &&
          elements.some((element) =>
            /\/settings\/AppSettings(?:Page|Section)\.vue$/.test(
              bindings.get(componentTag(element.tag)) ?? '',
            ),
          )
        ) {
          violations.add('repeated local settings row');
        }
      }
    }
    if (
      descriptor.styles.some(({ content }) =>
        /:deep\(|\.(?:app-(?:page(?:-header|-section)?|collection-page|entity-page|form-page|settings-(?:row|section|page)|data-table|pagination))__[\w-]+[^{}]*\{/.test(
          content,
        ),
      )
    )
      violations.add('shared UI styles overridden');
    if (descriptor.styles.some(({ content }) => sharedControlTokens.test(content)))
      violations.add('module redefines a semantic control token');
  }
  return [...violations];
}

function invalidCanonicalSlots(file) {
  const { elements, bindings } = inspectVue(file);
  return elements.flatMap((element) => {
    const component = bindings.get(componentTag(element.tag));
    if (!canonicalPage.test(component ?? '')) return [];
    const target = sourcePath(file.path, component);
    if (!target || !existsSync(target)) return [];
    const { descriptor } = parse(read(target));
    const slots = templateElements(descriptor.template?.ast).filter(({ tag }) => tag === 'slot');
    if (
      slots.some((slot) =>
        slot.props.some((prop) => prop.type === 7 && prop.arg?.content === 'name'),
      )
    )
      return [];
    const slotNames = new Set(
      slots.map(
        (slot) =>
          slot.props.find((prop) => prop.type === 6 && prop.name === 'name')?.value?.content ??
          'default',
      ),
    );
    return element.children.flatMap((child) =>
      child.type === 1 && child.tag === 'template'
        ? child.props
            .filter((prop) => prop.type === 7 && prop.name === 'slot' && prop.arg?.isStatic)
            .map((prop) => prop.arg.content)
            .filter((name) => !slotNames.has(name))
            .map((name) => `${file.name}: ${element.tag} does not consume #${name}`)
        : [],
    );
  });
}

function rendersAdaptiveWorklist(file, layout) {
  const { elements, bindings } = inspectVue(file);
  return elements.some(
    (element) =>
      /\/data\/AppDataTable\.vue$/.test(bindings.get(componentTag(element.tag)) ?? '') &&
      element.props.some(
        (prop) =>
          prop.type === 6 && prop.name === 'mobile-layout' && prop.value?.content === layout,
      ) &&
      element.props.some(
        (prop) => prop.type === 7 && prop.name === 'bind' && prop.arg?.content === 'rows',
      ),
  );
}

test('page-level h1 headings belong to canonical page headers', () => {
  const offenders = modules
    .filter((file) => file.name.endsWith('.vue') && /<h1[\s>]/.test(file.text))
    .map((file) => file.name);
  assert.deepEqual(
    offenders,
    [],
    'render the page title through AppPageHeader/AppCollectionPage/AppEntityPage/AppFormPage/AppSettingsPage',
  );
});

test('Activity components and models work without the Education module', () => {
  const offenders = modules
    .filter(({ name }) => name.startsWith('modules/activity/') && /\.(ts|vue)$/.test(name))
    .flatMap((file) => {
      const references = file.name.endsWith('.vue')
        ? inspectVue(file).references
        : imports(file.text);
      return references.flatMap(({ path }) => {
        const target = sourcePath(file.path, path);
        return target && normalized(target).startsWith('modules/education/')
          ? [`${file.name} imports ${path}`]
          : [];
      });
    });
  assert.deepEqual(offenders, []);
});

test('typical pages do not re-implement settings shells', () => {
  const shells = files
    .filter((file) => file.name.startsWith('modules/'))
    .filter((file) => file.name.endsWith('.vue'))
    .filter((file) =>
      /class="[^"]*(?:settings-page__header|settings-view__header|settings-layout__header)/.test(
        file.text,
      ),
    )
    .map((file) => file.name);
  assert.deepEqual(
    shells,
    [],
    'settings pages must use AppSettingsPage/AppSettingsSection/AppSettingsRow',
  );
});

test('AppDataTable owns the only native table and frame', () => {
  const owners = files
    .filter((file) => file.name.endsWith('.vue') && /<table[\s>]/.test(file.text))
    .map((file) => file.name);
  assert.deepEqual(owners, ['shared/ui/data/AppDataTable.vue']);
});

test('page containers do not redeclare canonical page widths', () => {
  const pattern = /(?:^|[;{\s])max-width:\s*(?:1080|1120|1200|1440)px/;
  const allow = new Set(['modules/admin/AdminLayout.vue']);
  const offenders = modules
    .filter(
      (file) =>
        (file.name.endsWith('.vue') || file.name.endsWith('.css')) && pattern.test(file.text),
    )
    .filter((file) => !allow.has(file.name))
    .map((file) => file.name);
  assert.deepEqual(
    offenders,
    [],
    'page width belongs to AppPage variants; application shells keep their own width',
  );
});

test('module styles do not patch shared UI internals', () => {
  const offenders = modules
    .filter((file) => file.name.endsWith('.vue') && /:deep\(/.test(file.text))
    .map((file) => file.name);
  assert.deepEqual(
    offenders,
    [],
    'extend the canonical shared component instead of reaching into it',
  );
});

test('module and shared UI styles do not bypass tokens or transitions', () => {
  const important = files
    .filter((file) => file.name.startsWith('modules/') || file.name.startsWith('shared/ui/'))
    .filter(
      (file) =>
        (file.name.endsWith('.vue') || file.name.endsWith('.css')) && /!important/.test(file.text),
    )
    .map((file) => file.name);
  assert.deepEqual(important, [], 'fix the owning component styles instead of using !important');

  const transitions = files
    .filter(
      (file) =>
        (file.name.endsWith('.vue') || file.name.endsWith('.css')) &&
        /transition:\s*all\b/.test(file.text),
    )
    .map((file) => file.name);
  assert.deepEqual(transitions, [], 'use explicit transition properties with --theme-transition');
});

test('tabs are rendered by AppTabs', () => {
  const offenders = files
    .filter(
      (file) => file.name.endsWith('.vue') && file.name !== 'shared/ui/navigation/AppTabs.vue',
    )
    .filter((file) => /role="tablist"/.test(file.text))
    .map((file) => file.name);
  assert.deepEqual(offenders, [], 'tab semantics belong to AppTabs');
});

test('only canonical shells render navigation and main landmarks, including aliased imports', () => {
  const workspace = 'app/layouts/AppWorkspaceShell.vue';
  const auth = 'app/layouts/AuthLayout.vue';
  const owners = {
    'shared/ui/navigation/AppHeader.vue': [workspace, auth],
    'shared/ui/navigation/AppBottomNav.vue': [workspace],
    'app/layouts/AppMobileMenu.vue': [workspace],
    'app/layouts/AppWorkspaceSidebar.vue': [workspace],
  };
  const views = files
    .filter(({ name }) => name.endsWith('.vue'))
    .map((file) => ({ file, ...inspectVue(file) }));
  for (const [component, expected] of Object.entries(owners)) {
    const consumers = views.flatMap(({ file, elements, bindings }) =>
      elements.flatMap((element) => {
        const target = bindings.get(componentTag(element.tag));
        return target && sourcePath(file.path, target) === join(source, component)
          ? [file.name]
          : [];
      }),
    );
    assert.deepEqual(consumers.sort(), expected.sort(), component);
  }
  const mainOwners = views.flatMap(({ file, elements }) =>
    elements
      .filter(
        (element) =>
          element.tag === 'main' ||
          element.props.some(
            (prop) => prop.type === 6 && prop.name === 'role' && prop.value?.content === 'main',
          ),
      )
      .map(() => file.name),
  );
  assert.deepEqual(mainOwners.sort(), [workspace, auth].sort());
});

test('specialized workspaces retain canonical frames, controls and content states', () => {
  const expected = {
    'modules/chat/UniversalChatPage.vue': ['pages/AppPage'],
    'modules/chat/ChatConversationList.vue': ['feedback/AppContentState', 'navigation/AppTabs'],
    'modules/chat/UniversalMessenger.vue': ['feedback/AppContentState'],
    'modules/chat/ChatNewChatDialog.vue': ['feedback/AppContentState'],
    'modules/storage/CloudDriveView.vue': ['pages/AppPage'],
    'modules/storage/DriveToolbar.vue': ['navigation/AppBreadcrumbs', 'data/AppTableToolbar'],
    'modules/education/student/StudentDocumentsToolbar.vue': [
      'navigation/AppToolbar',
      'fields/AppFileDropzone',
    ],
    'modules/activity/ActivityRunnerView.vue': ['pages/AppPage', 'pages/AppPageHeader'],
    'modules/activity/AssessmentConstructor.vue': ['pages/AppPage', 'feedback/AppContentState'],
    'modules/activity/components/AssessmentPreviewPane.vue': ['pages/AppPage'],
    'modules/activity/components/AssessmentQuestionList.vue': [
      'navigation/AppToolbar',
      'feedback/AppContentState',
    ],
    'modules/education/CalendarView.vue': ['calendar/AppCalendar'],
    'modules/education/portal/LearningCalendar.vue': ['calendar/AppCalendar'],
    'modules/education/devices/DevicesView.vue': ['pages/AppCollectionPage', 'data/AppDataTable'],
  };
  for (const [name, components] of Object.entries(expected)) {
    const file = files.find((item) => item.name === name);
    assert.ok(file, name);
    const { bindings, elements } = inspectVue(file);
    for (const component of components) {
      assert.ok(
        elements.some(({ tag }) => {
          const target = bindings.get(componentTag(tag));
          return (
            target &&
            sourcePath(file.path, target) === join(source, 'shared/ui', `${component}.vue`)
          );
        }),
        `${name} must render ${component}`,
      );
    }
  }
});

test('route-focus landmarks own a canonical keyboard skip link', () => {
  const offenders = files
    .filter(({ name }) => name.endsWith('.vue'))
    .flatMap((file) => {
      const { bindings, elements } = inspectVue(file);
      const value = (element, name) =>
        element.props.find((prop) => prop.type === 6 && prop.name === name)?.value?.content;
      const target = (element, name) => {
        const literal = value(element, name);
        if (literal) return ['literal', literal];
        const binding = element.props
          .find(
            (prop) =>
              prop.type === 7 &&
              prop.name === 'bind' &&
              prop.arg?.isStatic &&
              prop.arg.content === name,
          )
          ?.exp?.content?.trim();
        return binding && /^[A-Za-z_$][\w$]*$/.test(binding) ? ['binding', binding] : [];
      };
      return elements
        .filter(
          (element) =>
            element.tag === 'main' &&
            element.props.some((prop) => prop.type === 6 && prop.name === 'data-route-focus'),
        )
        .filter((landmark) => {
          const [kind, id] = target(landmark, 'id');
          return (
            !id ||
            value(landmark, 'tabindex') !== '-1' ||
            !elements.some((element) => {
              const [targetKind, link] = target(element, 'target');
              return (
                /\/navigation\/AppSkipLink\.vue$/.test(
                  bindings.get(componentTag(element.tag)) ?? '',
                ) &&
                targetKind === kind &&
                link === id
              );
            })
          );
        })
        .map(() => file.name);
    });
  assert.deepEqual(
    offenders,
    [],
    'route focus and skip links should target the same main landmark',
  );
});

test('route components adopt a canonical page or section at the rendered root', () => {
  const routeFiles = [
    'app/router/index.ts',
    'modules/education/routes.ts',
    'modules/settings/interfaceRoutes.ts',
  ].map((name) => join(source, name));
  const components = new Set();
  for (const routeFile of routeFiles) {
    for (const { path } of imports(read(routeFile))) {
      if (!path.endsWith('.vue')) continue;
      const target = sourcePath(routeFile, path);
      assert.ok(target && existsSync(target), `Unresolved route component ${path}`);
      components.add(target);
    }
  }

  // The public authentication layout owns the navigation and route landmark;
  // its leaf routes own the form shell.
  const authLayout = join(source, 'app/layouts/AuthLayout.vue');
  const shell = inspectVue(files.find((file) => file.path === authLayout));
  const frame = shell.elements.find((node) =>
    /\/surfaces\/AppAuthFrame\.vue$/.test(shell.bindings.get(componentTag(node.tag)) ?? ''),
  );
  assert.ok(
    frame && templateElements(frame).some(({ tag }) => componentTag(tag) === 'router-view'),
  );
  const offenders = [];
  for (const path of components) {
    const name = normalized(path);
    if (path === authLayout) continue;
    if (!routeRendersPage(path)) offenders.push(name);
  }
  assert.deepEqual(
    offenders,
    [],
    'route components must compose AppPage/AppCollectionPage/AppEntityPage/AppFormPage/AppSettingsPage or their canonical sections',
  );
});

test('rendered templates preserve shared UI boundaries and ownership', () => {
  const matrices = new Map([
    ['modules/education/JournalView.vue', 'Grade journal grouped columns and keyboard cells'],
    ['modules/education/AttendanceView.vue', 'Date-by-student attendance matrix'],
    ['modules/admin/rbac/RbacMatrixView.vue', 'Role-by-permission relationship matrix'],
  ]);
  const findings = files
    .filter(({ name }) => name.endsWith('.vue'))
    .flatMap((file) =>
      standardPageViolations(file, { specializedTable: matrices.has(file.name) }).map(
        (violation) => `${file.name}: ${violation}`,
      ),
    );
  assert.deepEqual(findings, []);
});

test('ordinary collections use the shared collection page and canonical card grid', () => {
  const collections = [
    'activity/ActivityCatalogView.vue',
    'admin/AdminModulesView.vue',
    'admin/privacy/PrivacyOperatorRequests.vue',
    'admin/profile/CorePrivacyRequestsView.vue',
    'admin/workbench/ResourceTable.vue',
    'commercial/account/AccountCabinetView.vue',
    'commercial/account/AccountMembersView.vue',
    'commercial/audit/AccountAuditView.vue',
    'commercial/billing/BillingHistoryCard.vue',
    'commercial/catalog/CatalogView.vue',
    'commercial/catalog/PlanComparisonView.vue',
    'commercial/invitations/InvitationsView.vue',
    'commercial/operator/OperatorCatalogView.vue',
    'commercial/operator/OperatorConsole.vue',
    'education/PeopleView.vue',
    'education/ProgramsView.vue',
    'education/MaterialsView.vue',
    'education/assessment/AssessmentListView.vue',
    'education/devices/DevicesView.vue',
    'education/homework/HomeworkListView.vue',
    'education/student/StudentActivitiesView.vue',
    'education/student/StudentAchievementsView.vue',
    'education/student/StudentDocumentsView.vue',
    'notifications/NotificationsCenterView.vue',
    'workspace/GlobalSearchView.vue',
    'workspace/TrashView.vue',
    'workspace/WorkspaceModulesView.vue',
  ];
  for (const name of collections) {
    const file = files.find((file) => file.name === `modules/${name}`);
    assert.ok(file, name);
    const { bindings, elements } = inspectVue(file);
    assert.ok(
      elements.some((element) =>
        /\/pages\/AppCollectionPage\.vue$/.test(bindings.get(componentTag(element.tag)) ?? ''),
      ),
      name,
    );
  }
  const sessionSection = files.find(
    (file) => file.name === 'shared/ui/settings/AppSessionSettingsSection.vue',
  );
  assert.ok(sessionSection);
  const { bindings: sessionBindings, elements: sessionElements } = inspectVue(sessionSection);
  assert.ok(
    sessionElements.some((element) =>
      /\/pages\/AppCollectionPage\.vue$/.test(sessionBindings.get(componentTag(element.tag)) ?? ''),
    ),
  );
  for (const name of [
    'modules/admin/AdminSessionsView.vue',
    'modules/commercial/security/SecuritySettingsView.vue',
  ]) {
    const file = files.find((file) => file.name === name);
    assert.ok(file, name);
    const { bindings, elements } = inspectVue(file);
    assert.ok(
      elements.some((element) =>
        /\/settings\/AppSessionSettingsSection\.vue$/.test(
          bindings.get(componentTag(element.tag)) ?? '',
        ),
      ),
      name,
    );
  }
  for (const name of [
    'activity/ActivityCatalogView.vue',
    'admin/configuration/ConfigCollectionPanel.vue',
    'admin/privacy/PrivacyOperatorRequests.vue',
    'admin/profile/CorePrivacyRequestsView.vue',
    'commercial/account/AccountList.vue',
    'commercial/catalog/CatalogView.vue',
    'education/student/StudentActivitiesView.vue',
    'workspace/WorkspaceModulesView.vue',
  ]) {
    const file = files.find((file) => file.name === `modules/${name}`);
    assert.ok(file, name);
    assert.ok(
      inspectVue(file).elements.some((element) =>
        element.props.some(
          (prop) =>
            prop.type === 6 &&
            prop.name === 'class' &&
            prop.value?.content.split(/\s+/).includes('app-card-grid'),
        ),
      ),
      name,
    );
  }
  for (const name of [
    'activity/ActivityCatalogView.vue',
    'admin/configuration/ConfigEntryCard.vue',
    'admin/privacy/PrivacyRequestCard.vue',
    'commercial/account/AccountCard.vue',
    'commercial/catalog/PlanCard.vue',
    'education/student/StudentActivitiesView.vue',
    'workspace/WorkspaceModulesView.vue',
  ]) {
    const file = files.find((file) => file.name === `modules/${name}`);
    assert.ok(file, name);
    const { bindings, elements } = inspectVue(file);
    assert.ok(
      elements.some(
        (element) =>
          /\/surfaces\/AppCard\.vue$/.test(bindings.get(componentTag(element.tag)) ?? '') &&
          (element.props.some(
            (prop) =>
              prop.name === 'heading' || (prop.name === 'bind' && prop.arg?.content === 'heading'),
          ) ||
            element.children.some(
              (child) =>
                child.type === 1 &&
                child.props.some((prop) => prop.name === 'slot' && prop.arg?.content === 'heading'),
            )),
      ),
      name,
    );
  }
});

test('security and profile surfaces render the shared settings scenarios', () => {
  const expected = new Map([
    ['modules/admin/AdminSecurityView.vue', ['AppPasswordChangeForm']],
    ['modules/admin/AdminMfaView.vue', ['AppMfaSettingsSection', 'AppMfaCodeForm']],
    [
      'modules/commercial/security/SecuritySettingsView.vue',
      ['AppMfaSettingsSection', 'AppSessionSettingsSection', 'AppPasskeys'],
    ],
    ['modules/commercial/security/PasswordChangeDialog.vue', ['AppPasswordChangeForm']],
    ['modules/commercial/security/MfaSetupDialog.vue', ['AppMfaCodeForm']],
    [
      'modules/commercial/operator/OperatorSecurity.vue',
      ['AppIdentityConfirmationForm', 'AppMfaCodeForm', 'AppPasskeys'],
    ],
    ['shared/ui/overlays/AppIdentityConfirmationDialog.vue', ['AppIdentityConfirmationForm']],
    [
      'modules/admin/profile/CorePersonalProfileView.vue',
      ['AppProfileAvatarField', 'AppSettingsRow'],
    ],
    ['modules/education/EducationProfileView.vue', ['AppProfileAvatarField', 'AppSettingsRow']],
    ['modules/admin/AdminIdentitiesView.vue', ['AppSettingsSection']],
    ['shared/ui/settings/AppPasskeys.vue', ['AppSettingsSection']],
  ]);
  for (const [name, components] of expected) {
    const file = files.find((file) => file.name === name);
    assert.ok(file, name);
    const { bindings, elements } = inspectVue(file);
    for (const component of components) {
      assert.ok(
        elements.some(
          (element) =>
            (bindings.get(componentTag(element.tag)) ?? '').endsWith(
              `/settings/${component}.vue`,
            ) ||
            (name.startsWith('shared/ui/settings/') &&
              (bindings.get(componentTag(element.tag)) ?? '') ===
                `@/shared/ui/settings/${component}.vue`),
        ),
        `${name} must render ${component}`,
      );
    }
  }
});

test('entity routes and embedded record views render the shared entity template', () => {
  const views = [
    'admin/AdminModulesView.vue',
    'admin/privacy/PrivacyOperatorRequestView.vue',
    'admin/profile/CorePrivacyRequestView.vue',
    'activity/components/UnifiedAttemptResultPanel.vue',
    'commercial/account/AccountLayout.vue',
    'commercial/billing/BillingDocumentsCard.vue',
    'commercial/catalog/PlanDetailView.vue',
    'education/GroupView.vue',
    'education/LessonView.vue',
    'education/ProgramView.vue',
    'education/StudentView.vue',
    'education/assessment/AssessmentResultsWorkspaceView.vue',
    'education/devices/DeviceDetailsPanel.vue',
    'education/homework/HomeworkDetailView.vue',
    'education/homework/HomeworkReviewView.vue',
    'education/homework/StudentHomeworkView.vue',
    'education/student/StudentLessonView.vue',
  ];
  for (const name of views) {
    const file = modules.find((module) => module.name === `modules/${name}`);
    assert.ok(file, name);
    const { elements, bindings } = inspectVue(file);
    assert.ok(
      elements.some(({ tag }) =>
        /\/pages\/AppEntityPage\.vue$/.test(bindings.get(componentTag(tag)) ?? ''),
      ),
      name,
    );
  }

  const recordConsumers = modules
    .filter(({ name }) => name.endsWith('.vue'))
    .filter((file) =>
      inspectVue(file).references.some(({ path }) => /(?:^|\/)RecordView\.vue$/.test(path)),
    )
    .map(({ name }) => name);
  assert.deepEqual(recordConsumers, ['modules/admin/workbench/RecordDetailsDialog.vue']);
  for (const name of [
    'modules/admin/workbench/RecordDetailsDialog.vue',
    'modules/commercial/audit/AccountAuditView.vue',
  ]) {
    const file = modules.find((module) => module.name === name);
    assert.ok(file, name);
    const { elements, bindings } = inspectVue(file);
    assert.ok(
      elements.some(({ tag }) =>
        /\/overlays\/AppRecordDetailsDialog\.vue$/.test(bindings.get(componentTag(tag)) ?? ''),
      ),
      name,
    );
  }
});

test('canonical page slot names match the declaring template', () => {
  assert.deepEqual(
    modules.filter(({ name }) => name.endsWith('.vue')).flatMap(invalidCanonicalSlots),
    [],
  );
});

test('file and folder name and path actions share the name dialog', () => {
  const expectedDialogs = [
    [
      'modules/storage/CloudDriveView.vue',
      ['drive.newFolder', 'drive.renameFile', 'drive.moveFile'],
    ],
    ['modules/education/student/StudentDocumentsView.vue', ['education.renameFile']],
  ];
  for (const [name, titles] of expectedDialogs) {
    const file = modules.find((module) => module.name === name);
    assert.ok(file, name);
    const { elements, bindings } = inspectVue(file);
    const dialogs = elements.filter(({ tag }) =>
      /\/overlays\/AppNameDialog\.vue$/.test(bindings.get(componentTag(tag)) ?? ''),
    );
    for (const title of titles) {
      assert.ok(
        dialogs.some(({ props }) =>
          props.some(
            (prop) =>
              prop.type === 7 &&
              prop.name === 'bind' &&
              prop.arg?.content === 'title' &&
              prop.exp?.content.includes(`'${title}'`),
          ),
        ),
        `${name}: ${title} must use AppNameDialog`,
      );
    }
  }
});

test('search result actions share the same option presentation', () => {
  for (const name of [
    'modules/workspace/GlobalSearchView.vue',
    'modules/workspace/CommandPalette.vue',
    'modules/chat/ChatMessageSearchResults.vue',
  ]) {
    const file = modules.find((module) => module.name === name);
    assert.ok(file, name);
    const { elements, bindings } = inspectVue(file);
    assert.ok(
      elements.some(({ tag }) =>
        /\/fields\/AppSearchOption\.vue$/.test(bindings.get(componentTag(tag)) ?? ''),
      ),
      name,
    );
  }
});

test('modules do not teach users to scroll tables or redefine control tokens', () => {
  assert.deepEqual(
    modules.filter(({ text }) => forbiddenScrollHelp.test(text)).map(({ name }) => name),
    [],
  );
  assert.deepEqual(
    modules
      .filter(({ name, text }) => name.endsWith('.css') && sharedControlTokens.test(text))
      .map(({ name }) => name),
    [],
  );
});

test('student and lesson worklists render a canonical responsive table with real rows', () => {
  for (const [view, layout] of [
    ['AttendanceView', 'list'],
    ['JournalView', 'accordion'],
    ['PeopleView', 'accordion'],
    ['GroupView', 'list'],
  ]) {
    const file = modules.find(({ name }) => name === `modules/education/${view}.vue`);
    assert.ok(file && rendersAdaptiveWorklist(file, layout), view);
  }
  const name = 'modules/example/Fixture.vue';
  const sample = (template) => ({
    name,
    path: join(source, name),
    text: `<script setup>import Table from '@/shared/ui/data/AppDataTable.vue';</script><template>${template}</template>`,
  });
  assert.ok(
    rendersAdaptiveWorklist(sample('<Table :rows="participants" mobile-layout="list" />'), 'list'),
  );
  assert.ok(
    rendersAdaptiveWorklist(
      sample('<Table :rows="participants" mobile-layout="accordion" />'),
      'accordion',
    ),
  );
  assert.equal(rendersAdaptiveWorklist(sample('<Table :rows="participants" />'), 'list'), false);
  assert.equal(
    rendersAdaptiveWorklist(sample('<Table mobile-layout="accordion" />'), 'accordion'),
    false,
  );
  assert.equal(rendersAdaptiveWorklist(sample('<div mobile-layout="list" />'), 'list'), false);
});

test('architecture checks reject unused imports and structurally duplicated UI', () => {
  const header = "import Heading from '@/shared/ui/pages/AppPageHeader.vue';";
  const settings = "import Settings from '@/shared/ui/settings/AppSettingsSection.vue';";
  const collection = "import Collection from '@/shared/ui/pages/AppCollectionPage.vue';";
  const pagination = "import Pager from '@/shared/ui/navigation/AppPagination.vue';";
  const errorState = "import ErrorState from '@/shared/ui/feedback/AppErrorState.vue';";
  const fixtures = [
    [header, '<main>Page</main>', '', 'missing rendered page template'],
    [header, '<Heading title="Page" />', '', 'missing rendered page template'],
    [collection, '<section><Collection /></section>', '', 'missing rendered page template'],
    [collection, '<Collection /><div>Local page frame</div>', '', 'missing rendered page template'],
    [header, '<Heading title="Page" :description="intro" />', '', 'prose below a standard heading'],
    [
      header,
      '<main><Heading title="Page" /><header><h1>Page</h1></header></main>',
      '',
      'native page heading',
    ],
    [
      settings,
      '<Settings><div v-for="item in items" :key="item.id" class="whatever"><label :for="item.id">{{ item.title }}</label><input :id="item.id" /></div></Settings>',
      '',
      'repeated local settings row',
    ],
    [
      collection,
      '<Collection><nav><button>1</button><button :aria-current="page === 2 ? \'page\' : undefined">2</button></nav></Collection>',
      '',
      'local pagination',
    ],
    [collection, '<Collection @prev="previousPage" />', '', 'local pagination direction handler'],
    [pagination, '<Pager @next="nextPage" />', '', 'local pagination direction handler'],
    [
      collection,
      '<Collection><table><tbody><tr><td>Item</td></tr></tbody></table></Collection>',
      '',
      'local table',
    ],
    [
      collection,
      '<Collection empty="No records"><AddRecordDialog /></Collection>',
      '',
      'collection overlay inside the stateful content slot',
    ],
    [
      errorState,
      '<ErrorState :action-label="retryText" @action="reload" />',
      '',
      'outdated error retry contract',
    ],
    [
      header,
      '<Heading title="Page" />',
      '.example .app-page-header__title { color: red }',
      'shared UI styles overridden',
    ],
    [
      header,
      '<Heading title="Page" />',
      '.example { --control-h-m: 16px }',
      'module redefines a semantic control token',
    ],
    [
      header,
      '<main><Heading title="Page" /><input type="search" /></main>',
      '',
      'native copy of a canonical control',
    ],
  ];
  for (const [script, template, style, expected] of fixtures) {
    const name = 'modules/example/Fixture.vue';
    const text = `<script setup>${script}</script><template>${template}</template><style>${style}</style>`;
    assert.ok(
      standardPageViolations({ name, text, path: join(source, name) }, { route: true }).includes(
        expected,
      ),
      expected,
    );
  }
  const name = 'shared/ui/Fixture.vue';
  const text =
    '<script setup>import Feature from "../../modules/example/Feature.vue";</script><template><Feature /></template>';
  assert.deepEqual(standardPageViolations({ name, path: join(source, name), text }), [
    'shared UI depends on a feature',
  ]);
  const moduleName = 'modules/example/Fixture.vue';
  const sample = (template) => ({
    name: moduleName,
    path: join(source, moduleName),
    text: `<script setup>${collection}</script><template>${template}</template>`,
  });
  assert.deepEqual(
    invalidCanonicalSlots(
      sample('<Collection><template #toolbar><input type="hidden" /></template></Collection>'),
    ),
    [],
  );
  assert.deepEqual(
    standardPageViolations(sample('<Collection><input type="file" hidden /></Collection>')),
    [],
  );
  assert.deepEqual(
    standardPageViolations(sample('<Collection mode="cursor" @next="loadMore" />')),
    [],
  );
  assert.equal(
    invalidCanonicalSlots(
      sample('<Collection><template #header-action>Save</template></Collection>'),
    ).length,
    1,
  );
  assert.equal(forbiddenScrollHelp.test("const value = t('education.tableScrollHint')"), true);
  assert.equal(forbiddenScrollHelp.test('Прокрутите таблицу по горизонтали'), true);
  assert.equal(forbiddenScrollHelp.test('Show attendance for the selected lesson'), false);
});
