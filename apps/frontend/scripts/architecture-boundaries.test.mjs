import assert from 'node:assert/strict';
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import test from 'node:test';
import ts from 'typescript';
import { parse } from 'vue/compiler-sfc';

const src = resolve(import.meta.dirname, '..', 'src');
const sourceExtensions = new Set(['.ts', '.vue']);
const excludedDirectories = new Set(['Solar icons', 'fonts', 'node_modules']);

function walk(directory) {
  const files = [];
  for (const entry of readdirSync(directory)) {
    if (excludedDirectories.has(entry)) continue;
    const path = join(directory, entry);
    const stat = statSync(path);
    if (stat.isDirectory()) files.push(...walk(path));
    else if (sourceExtensions.has(path.slice(path.lastIndexOf('.')))) files.push(path);
  }
  return files;
}

function scriptText(path) {
  const text = readFileSync(path, 'utf8');
  if (!path.endsWith('.vue')) return text;
  const { descriptor } = parse(text, { filename: path });
  return [descriptor.script?.content, descriptor.scriptSetup?.content].filter(Boolean).join('\n');
}

function runtimeImports(path, includeLazy = false) {
  const source = ts.createSourceFile(
    path,
    scriptText(path),
    ts.ScriptTarget.Latest,
    true,
    ts.ScriptKind.TS,
  );
  const imports = [];
  const visit = (node) => {
    if (ts.isImportDeclaration(node) || ts.isExportDeclaration(node)) {
      const specifier = node.moduleSpecifier;
      const typeOnly =
        (ts.isImportDeclaration(node) && node.importClause?.isTypeOnly) ||
        (ts.isExportDeclaration(node) && node.isTypeOnly);
      if (!typeOnly && specifier && ts.isStringLiteral(specifier)) {
        imports.push({ specifier: specifier.text, text: node.getText(source) });
      }
    } else if (includeLazy && ts.isCallExpression(node) && node.expression.kind === ts.SyntaxKind.ImportKeyword) {
      const specifier = node.arguments[0];
      if (specifier && ts.isStringLiteral(specifier)) {
        imports.push({ specifier: specifier.text, text: node.getText(source) });
      }
    }
    ts.forEachChild(node, visit);
  };
  visit(source);
  return imports;
}

function resolveModule(from, specifier) {
  let base;
  if (specifier.startsWith('@/')) base = join(src, specifier.slice(2));
  else if (specifier.startsWith('.')) base = resolve(dirname(from), specifier);
  else return null;
  for (const candidate of [
    base,
    `${base}.ts`,
    `${base}.vue`,
    join(base, 'index.ts'),
    join(base, 'index.vue'),
  ]) {
    if (existsSync(candidate) && statSync(candidate).isFile()) return candidate;
  }
  return null;
}

function sourceFiles() {
  return walk(src).filter((file) => !file.endsWith('.spec.ts') && !file.endsWith('.d.ts'));
}

test('runtime imports between frontend sources have no cycles', () => {
  const files = sourceFiles();
  const known = new Set(files.map((file) => resolve(file)));
  const graph = new Map();
  for (const file of files) {
    const dependencies = [];
    for (const { specifier } of runtimeImports(file)) {
      const target = resolveModule(file, specifier);
      if (target && known.has(resolve(target))) dependencies.push(resolve(target));
    }
    graph.set(resolve(file), dependencies);
  }

  const state = new Map();
  const stack = [];
  const cycles = [];
  const visit = (node) => {
    state.set(node, 'active');
    stack.push(node);
    for (const dependency of graph.get(node) ?? []) {
      const status = state.get(dependency);
      if (status === undefined) visit(dependency);
      else if (status === 'active') {
        const start = stack.indexOf(dependency);
        cycles.push([...stack.slice(start), dependency]);
      }
    }
    stack.pop();
    state.set(node, 'done');
  };
  for (const node of graph.keys()) {
    if (!state.has(node)) visit(node);
  }

  assert.deepEqual(
    cycles.map((cycle) =>
      cycle.map((file) => relative(src, file).replaceAll('\\', '/')).join(' -> '),
    ),
    [],
    'Static runtime import cycles are forbidden in the SPA',
  );
});

test('Vue components are reachable from the application, not only from tests', () => {
  const reachable = new Set();
  const pending = [join(src, 'main.ts')];
  while (pending.length > 0) {
    const path = pending.pop();
    if (reachable.has(path)) continue;
    reachable.add(path);
    for (const { specifier } of runtimeImports(path, true)) {
      const dependency = resolveModule(path, specifier);
      if (dependency && /\.(ts|vue)$/.test(dependency)) pending.push(resolve(dependency));
    }
  }
  const unreachable = sourceFiles()
    .filter((path) => path.endsWith('.vue') && !reachable.has(path))
    .map((path) => relative(src, path).replaceAll('\\', '/'));
  assert.deepEqual(unreachable, []);
});

test('shared UI stays independent from application and feature layers', () => {
  const violations = [];
  const sharedUi = join(src, 'shared', 'ui');
  for (const file of walk(sharedUi)) {
    for (const { specifier } of runtimeImports(file)) {
      if (specifier.startsWith('@/core') || specifier.startsWith('@/modules')) {
        violations.push(`${relative(src, file).replaceAll('\\', '/')} -> ${specifier}`);
      }
    }
  }
  assert.deepEqual(violations, []);
});

test('Core application code does not statically import feature modules', () => {
  const violations = [];
  for (const file of walk(join(src, 'core'))) {
    for (const { specifier } of runtimeImports(file)) {
      if (specifier.startsWith('@/modules')) {
        violations.push(`${relative(src, file).replaceAll('\\', '/')} -> ${specifier}`);
      }
    }
  }
  assert.deepEqual(violations, []);
});

test('oversized frontend sources are reported as architecture warnings', () => {
  const ignored = new Set([
    'shared/i18n/messages/ru.ts',
    'shared/i18n/messages/en.ts',
    'modules/education/i18n.ts',
  ]);
  const warnings = [];
  for (const file of walk(src)) {
    if (file.endsWith('.spec.ts') || file.endsWith('.d.ts')) continue;
    const relativePath = relative(src, file).replaceAll('\\', '/');
    if (ignored.has(relativePath)) continue;
    const lines = readFileSync(file, 'utf8').split('\n').length;
    if (lines > 800) warnings.push(`${relativePath}: ${lines}`);
  }
  if (warnings.length > 0) {
    console.warn(`Architecture warning: sources above the 800-line guideline:\n${warnings.join('\n')}`);
  }
  assert.ok(true);
});
