import { readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { parse as parseVue } from '@vue/compiler-sfc';
import postcss from 'postcss';

const root = resolve('src');
const definitions = new Set();
const references = [];
const problems = [];
const whiteContentSurfaces = new Set([
  'modules/admin/AdminMfaView.vue',
  'modules/commercial/security/MfaSetupDialog.vue',
  'shared/ui/media/DocumentPreview.vue',
]);
for (const relative of readdirSync(root, { recursive: true })) {
  if (!/\.(css|vue)$/.test(relative)) continue;
  const path = resolve(root, relative);
  const source = readFileSync(path, 'utf8');
  const filename = relative.replaceAll('\\', '/');
  const styles = relative.endsWith('.vue') ? parseVue(source).descriptor.styles.map(style => style.content) : [source];
  for (const css of styles) {
    postcss.parse(css, { from: path }).walkDecls(decl => {
      if (decl.prop.startsWith('--')) definitions.add(decl.prop);
      if (/^background(?:-color)?$/.test(decl.prop)
        && /^(?:white|#fff(?:fff)?|var\(--color-white\))$/i.test(decl.value.trim())
        && !whiteContentSurfaces.has(filename)) {
        problems.push(`${relative}: UI backgrounds must use a semantic theme token: ${decl.toString()}`);
      }
      const fontFace = decl.parent.type === 'atrule' && decl.parent.name === 'font-face';
      if (!fontFace && /^(font-size|font-weight|line-height|letter-spacing)$/.test(decl.prop)
        && !decl.value.includes('var(') && !/^(inherit|normal|initial|unset)(?:\s*!important)?$/.test(decl.value)) {
        // Uppercase navigation/table labels may deliberately use fixed em tracking.
        if (decl.prop !== 'letter-spacing') problems.push(`${relative}: typography must use a design token: ${decl.toString()}`);
      }
      if (decl.prop === 'font-size' && /^var\(--type-[\w-]+-size\)$/.test(decl.value)
        && decl.parent.type === 'rule' && !decl.parent.nodes.some(node => node.type === 'decl' && node.prop === 'line-height')) {
        problems.push(`${relative}: font-size needs its own token line-height: ${decl.parent.selector}`);
      }
      if (decl.prop === 'font-size' && /^var\(--type-[\w-]+-size\)$/.test(decl.value)
        && decl.parent.type === 'rule' && !decl.parent.nodes.some(node => node.type === 'decl' && node.prop === 'font-weight')) {
        problems.push(`${relative}: font-size needs its own token weight: ${decl.parent.selector}`);
      }
      for (const match of decl.value.matchAll(/var\(\s*(--[\w-]+)\s*([,)])/g)) {
        if (match[2] === ')') references.push({ name: match[1], file: relative });
      }
      if (/^(transition|animation)(?:-|$)/.test(decl.prop) && !relative.replaceAll('\\', '/').endsWith('styles/appearance.css')) {
        if (/\b\d*\.?\d+m?s\b/.test(decl.value)) problems.push(`${relative}: hardcoded motion timing: ${decl.toString()}`);
        if (decl.prop === 'transition' && decl.value !== 'none' && !decl.value.includes('var(--theme-transition)')) {
          problems.push(`${relative}: color transitions must include --theme-transition`);
        }
      }
    });
  }
}
for (const { name, file } of references) if (!definitions.has(name)) problems.push(`${file}: undefined ${name}`);
if (problems.length) { console.error([...new Set(problems)].join('\n')); process.exit(1); }
console.log('STYLE CHECKS PASSED: defined variables, token typography and line-heights, shared transitions and centralized motion timings.');
