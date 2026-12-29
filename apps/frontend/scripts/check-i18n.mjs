import { execSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { format, resolveConfig } from 'prettier';
import ts from 'typescript';

const frontendDir = path.resolve(fileURLToPath(import.meta.url), '..', '..');

// The classic worker must handle push even when no page or network is available.
const worker = path.join(frontendDir, 'public/platform-web-push.js');
const source = readFileSync(worker, 'utf8').replaceAll('\r\n', '\n');
const section = /\/\/ BEGIN generated device locale\n[\s\S]*?\/\/ END generated device locale/;
if (!section.test(source)) throw new Error('Missing device locale section in the Web Push worker.');
const device = readFileSync(path.join(frontendDir, 'src/shared/i18n/device.ts'), 'utf8');
const script = ts
  .transpileModule(device, {
    compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext },
  })
  .outputText.replace(/^export /gm, '');
const js = await format(script, { ...(await resolveConfig(worker)), filepath: worker });
const expected = source.replace(
  section,
  () =>
    '// BEGIN generated device locale\n' +
    '// src/shared/i18n/device.ts · npm run check:i18n -- --write-worker\n' +
    js +
    '// END generated device locale',
);
if (source !== expected) {
  if (!process.argv.includes('--write-worker'))
    throw new Error('Web Push locale is stale. Run npm run check:i18n -- --write-worker.');
  writeFileSync(worker, expected);
}

try {
  execSync('npx vitest run src/shared/i18n/i18n-parity.spec.ts', {
    cwd: frontendDir,
    stdio: 'inherit',
    shell: true,
  });
  console.log(
    'CHECK I18N OK — RU/EN keys, placeholders, module messages and Vue template copy checked.',
  );
} catch (error) {
  process.exit(error.status ?? 1);
}
