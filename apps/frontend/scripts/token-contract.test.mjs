import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import postcss from 'postcss';
import { buildTokensCss } from './generate-tokens.mjs';

const appRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const srcRoot = join(appRoot, 'src');

function sourceFiles() {
  const files = [];
  for (const relative of readdirSync(srcRoot, { recursive: true })) {
    if (/\.(css|vue)$/.test(relative)) files.push(join(srcRoot, relative));
  }
  return files;
}

test('generated page padding delegates to one scaled source', () => {
  const css = buildTokensCss();
  assert.match(
    css,
    /--pad-page-mobile-horizontal: calc\(18px \* var\(--ui-density-scale, 1\) \* var\(--ui-spacing-scale, 1\)\);/,
  );
  assert.match(
    css,
    /--pad-page-desktop: calc\(32px \* var\(--ui-density-scale, 1\) \* var\(--ui-spacing-scale, 1\)\);/,
  );
  assert.doesNotMatch(css, /--page-pad-/);
  for (const file of sourceFiles()) {
    assert.doesNotMatch(
      readFileSync(file, 'utf8'),
      /--page-pad-/,
      `${file} must use --pad-page-* so page fields scale once`,
    );
  }
});

test('layout spacing and control geometry apply each scale exactly once', () => {
  const css = buildTokensCss();
  const spacing = /--(?:space|gap)-[\w-]+: calc\(([^;]+)\);/g;
  let match;
  while ((match = spacing.exec(css)) !== null) {
    const value = match[1];
    assert.equal(value.match(/--ui-density-scale/g)?.length, 1, match[0]);
    assert.equal(value.match(/--ui-spacing-scale/g)?.length, 1, match[0]);
  }
  const page = /--pad-page-[\w-]+: calc\(([^;]+)\);/g;
  while ((match = page.exec(css)) !== null) {
    const value = match[1];
    assert.equal(value.match(/--ui-density-scale/g)?.length, 1, match[0]);
    assert.equal(value.match(/--ui-spacing-scale/g)?.length, 1, match[0]);
  }
  const controlHeight = /--control-h-[\w-]+: calc\(([^;]+)\);/g;
  while ((match = controlHeight.exec(css)) !== null) {
    assert.equal(match[1].match(/--ui-density-scale/g)?.length, 1, match[0]);
    assert.doesNotMatch(match[1], /--ui-spacing-scale/, match[0]);
  }
  const buttonPadding = /--pad-button-[\w-]+: calc\(([^;]+)\);/g;
  while ((match = buttonPadding.exec(css)) !== null) {
    assert.equal(match[1].match(/--ui-density-scale/g)?.length, 1, match[0]);
    assert.doesNotMatch(match[1], /--ui-spacing-scale/, match[0]);
  }
});

test('generated token blocks do not declare a property twice', () => {
  const root = postcss.parse(buildTokensCss());
  root.walkRules((rule) => {
    const seen = new Set();
    rule.walkDecls((declaration) => {
      if (!declaration.prop.startsWith('--')) return;
      assert.equal(
        seen.has(declaration.prop),
        false,
        `${rule.selector} declares ${declaration.prop} twice`,
      );
      seen.add(declaration.prop);
    });
  });
});
