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
// Screen-reader-only clipping offsets are independent of layout density.
const fixedSpacing = new Set([
  'shared/styles/base.css|.visually-hidden|margin|-1px',
]);
for (const relative of readdirSync(root, { recursive: true })) {
  if (!/\.(css|vue)$/.test(relative)) continue;
  const path = resolve(root, relative);
  const source = readFileSync(path, 'utf8');
  const filename = relative.replaceAll('\\', '/');
  if (relative.endsWith('.vue')) {
    const icons = new Set(['AppIcon', 'component']);
    for (const [, names] of source.matchAll(/import\s*\{([^{}]+)\}\s*from\s*['"][^'"]*\/icons['"]/g)) {
      for (const name of names.split(',')) icons.add(name.trim().split(/\s+as\s+/).at(-1));
    }
    for (const [tag, name] of source.matchAll(/<(\w+)\b[^>]*?\s:?size=["']\d+(?:px)?["']/g)) {
      if (icons.has(name)) problems.push(`${relative}: icon size must follow density via an icon token: ${tag}`);
    }
  }
  const styles = relative.endsWith('.vue') ? parseVue(source).descriptor.styles.map(style => style.content) : [source];
  for (const css of styles) {
    if (/\.edu-(?:button|btn|icon-button|card|badge|pills?|tag|input|field|status|modal|state)\b/.test(css)) {
      problems.push(`${relative}: legacy Education control styles must use shared UI owners`);
    }
    if (!filename.startsWith('shared/ui/') && /:deep\(\s*\.app-/.test(css)) {
      problems.push(`${relative}: shared UI roots must not be patched through :deep()`);
    }
    postcss.parse(css, { from: path }).walkDecls(decl => {
      if (decl.prop.startsWith('--')) definitions.add(decl.prop);
      if (decl.prop === 'color' && /^var\(\s*--accent\s*\)$/.test(decl.value)) {
        problems.push(`${relative}: use --accent-text for foreground contrast on interface surfaces: ${decl.toString()}`);
      }
      if (/\b(?:linear|radial|conic)-gradient\s*\(/i.test(decl.value)) {
        problems.push(`${relative}: use flat UI colors instead of gradients: ${decl.toString()}`);
      }
      if (/^(?:(?:scroll-)?(?:padding|margin)(?:-[\w-]+)?|(?:column-|row-)?gap)$/.test(decl.prop)) {
        const value = decl.value.replace(/\b(?:var|env)\([^()]*\)/g, '');
        for (const [length, number] of value.matchAll(/(?<![\w.-])(-?\d*\.?\d+)(?:px|r?em|[sld]?v[hw]|ch|pt|cm|mm|in)\b/g)) {
          if (Number(number) && !fixedSpacing.has(`${filename}|${decl.parent.selector}|${decl.prop}|${length}`)) {
            problems.push(`${relative}: spacing must use a design token: ${decl.toString()}`);
          }
        }
      }
      if (/^border-(?:[a-z-]+-)?radius$/.test(decl.prop)
        && !/^(?:inherit|initial|unset|(?:var\(--radius-[\w-]+\)|0|\/)(?:\s+(?:var\(--radius-[\w-]+\)|0|\/))*)$/.test(decl.value.trim())) {
        problems.push(`${relative}: rounding must use a radius token: ${decl.toString()}`);
      }
      const whiteContentBackground = /^background(?:-color)?$/.test(decl.prop)
        && /^(?:white|#fff(?:fff)?|var\(--color-white\))$/i.test(decl.value.trim())
        && whiteContentSurfaces.has(filename);
      if (/^(?:background(?:-color)?|color|border(?:-[\w-]+)?|box-shadow|stroke|fill)$/.test(decl.prop)
        && /(?:#[\da-f]{3,8}\b|\b(?:rgba?|hsla?)\s*\(|\b(?:white|black)\b|var\(--color-white\))/i.test(decl.value)
        && !whiteContentBackground) {
        problems.push(`${relative}: UI colors must use a semantic theme token: ${decl.toString()}`);
      }
      const fontFace = decl.parent.type === 'atrule' && decl.parent.name === 'font-face';
      if (!fontFace && decl.prop === 'font-family' && !/^(?:var\(|inherit$)/.test(decl.value)) {
        problems.push(`${relative}: font family must follow the interface setting: ${decl.toString()}`);
      }
      if (/^(?:outline|border(?:-[\w-]+)?)$/.test(decl.prop) && /\b\d+(?:\.\d+)?px\s+(?:solid|dotted|dashed)\b/.test(decl.value)) {
        problems.push(`${relative}: border width must use a stroke token: ${decl.toString()}`);
      }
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
      for (const match of decl.value.matchAll(/var\(\s*(--[\w-]+)\s*[,)]/g)) {
        references.push({ name: match[1], file: relative });
      }
      if (/^(transition|animation)(?:-|$)/.test(decl.prop) && !relative.replaceAll('\\', '/').endsWith('styles/appearance.css')) {
        if (/\b(?:steps|cubic-bezier)\(/.test(decl.value) || (decl.prop === 'transition' && /(?:^|,)\s*all\b/.test(decl.value))) {
          problems.push(`${relative}: use shared easing and explicit properties: ${decl.toString()}`);
        }
        if (/\b\d*\.?\d+m?s\b/.test(decl.value)) problems.push(`${relative}: hardcoded motion timing: ${decl.toString()}`);
        if (/^(transition|animation)-(?:duration|delay|timing-function)$/.test(decl.prop)
          && !/^(inherit|initial|unset|revert(?:-layer)?)$/.test(decl.value)
          && !decl.value.includes('var(')) {
          problems.push(`${relative}: motion timing must use a shared token: ${decl.toString()}`);
        }
        if (decl.prop === 'transition' && decl.value !== 'none' && !decl.value.includes('var(--theme-transition)')) {
          problems.push(`${relative}: color transitions must include --theme-transition`);
        }
      }
    });
  }
}
for (const { name, file } of references) if (!definitions.has(name)) problems.push(`${file}: undefined ${name}`);
if (problems.length) { console.error([...new Set(problems)].join('\n')); process.exit(1); }
console.log('STYLE CHECKS PASSED: defined variables, token spacing, radii and typography, shared transitions and centralized motion timings.');
