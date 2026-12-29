import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'vite';

const root = fileURLToPath(new URL('../', import.meta.url));
const deferredSources = [
  '/src/app/layouts/AppLayout.vue',
  '/src/modules/education/api.ts',
  '/src/modules/education/parent/api.ts',
  '/src/modules/education/fileTransfer.ts',
  '/src/shared/ui/media/MediaPreviewDialog.vue',
  '/src/shared/ui/media/QrCode.vue',
  '/src/modules/notifications/NotificationsCenterView.vue',
];

test('production keeps optional APIs and feature previews out of the startup graph and chunks within budget', () => checkBuild(true));
test('Core excludes disabled Education pages and their API clients', () => checkBuild(false));

async function checkBuild(education) {
  const outDir = await mkdtemp(join(tmpdir(), 'platform-bundle-budget-'));
  try {
    await build({
      root,
      logLevel: 'warn',
      define: { 'import.meta.env.VITE_EDUCATION_ENABLED': JSON.stringify(education ? '1' : '0') },
      build: { outDir, emptyOutDir: false },
      plugins: [
        {
          name: 'platform-bundle-budget',
          generateBundle(_options, bundle) {
            const chunks = Object.values(bundle).filter((item) => item.type === 'chunk');
            const oversized = chunks
              .filter((chunk) => Buffer.byteLength(chunk.code) > 500_000)
              .map((chunk) => chunk.fileName);
            assert.deepEqual(oversized, [], 'JavaScript chunks above the Vite size limit');

            const startup = new Set();
            const pending = chunks.filter((chunk) => chunk.isEntry);
            if (education) {
              // The route table loads before mounting even when it is a separate chunk.
              const routes = chunks.find(chunk => chunk.moduleIds.some(id =>
                id.replaceAll('\\', '/').endsWith('/src/modules/education/routes.ts')));
              assert.ok(routes, 'Enabled Education route registry is missing');
              if (!routes.isEntry) pending.push(routes);
            }
            assert.ok(pending.length, 'Vite emitted the HTML entry');
            while (pending.length) {
              const chunk = pending.pop();
              if (!chunk || startup.has(chunk)) continue;
              startup.add(chunk);
              for (const file of chunk.imports) pending.push(bundle[file]);
            }

            const bytes = [...startup].reduce(
              (total, chunk) => total + Buffer.byteLength(chunk.code),
              0,
            );
            assert.ok(bytes <= 900_000, `Startup JavaScript reached ${bytes} bytes`);
            assert.ok(
              ![...startup].some((chunk) => chunk.moduleIds.some((id) => id.includes('/node_modules/hash-wasm/'))),
              'The transfer hasher must load on demand',
            );
            const contains = (chunk, source) =>
              chunk.moduleIds.some((id) => id.split('?')[0].endsWith(source));
            if (!education) {
              const leaked = chunks.flatMap(chunk => chunk.moduleIds)
                .map(id => id.replaceAll('\\', '/').split('?')[0])
                .filter(id => id.includes('/src/modules/education/'));
              assert.deepEqual([...new Set(leaked)], [], 'Disabled Education emitted module code');
            }
            for (const source of deferredSources) {
              if (!education && source.startsWith('/src/modules/education/')) continue;
              assert.ok(
                chunks.some((chunk) => contains(chunk, source)),
                `Missing feature: ${source}`,
              );
              assert.ok(
                ![...startup].some((chunk) => contains(chunk, source)),
                `Feature loaded during startup: ${source}`,
              );
            }
          },
        },
      ],
    });
    await checkNotices(outDir);
  } finally {
    await rm(outDir, { recursive: true, force: true });
  }
}

async function checkNotices(outDir) {
  const built = (file) => readFile(join(outDir, file), 'utf8');
  assert.match(await built('index.html'), /rel="license"[^>]+href="\/third-party-notices\.txt"/);
  const notices = await built('third-party-notices.txt');
  const linked = [...notices.matchAll(/^.*?\b(licenses\/[\w.-]+\.(?:txt|json))\b/gm)].map((match) => match[1]);
  for (const file of linked) assert.ok((await built(file)).trim(), file);
  assert.ok(linked.includes('licenses/Monkeytype-GPL-3.0.txt'));
  for (const font of ['Inter', 'Roboto', 'SpaceMono']) assert.ok(linked.includes('licenses/' + font + '-OFL.txt'));

  assert.ok(linked.includes('licenses/dependencies.json'));
  const packages = JSON.parse(await built('licenses/dependencies.json'));
  const { dependencies } = JSON.parse(await readFile(join(root, 'package.json'), 'utf8'));
  for (const name of Object.keys(dependencies)) {
    assert.ok(packages.some((entry) => entry.name === name), 'Missing runtime dependency: ' + name);
  }
  for (const entry of packages) {
    assert.ok(entry.name && entry.version && entry.identifier && entry.text?.trim(), entry.name);
  }

  assert.ok(linked.includes('licenses/pdfjs-dist.txt'));
  const pdfNotices = await built('licenses/pdfjs-dist.txt');
  for (const source of [
    'cmaps/LICENSE', 'standard_fonts/LICENSE_FOXIT', 'standard_fonts/LICENSE_LIBERATION',
    'wasm/LICENSE_JBIG2', 'wasm/LICENSE_PDFJS_JBIG2', 'wasm/LICENSE_OPENJPEG', 'wasm/LICENSE_PDFJS_OPENJPEG',
  ]) {
    const original = await readFile(join(root, 'node_modules/pdfjs-dist', source), 'utf8');
    assert.ok(pdfNotices.includes(original), 'Missing PDF.js license: ' + source);
  }
}
