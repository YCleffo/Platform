import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'vite';

const root = fileURLToPath(new URL('../', import.meta.url));
const previewSources = [
  '/src/shared/ui/media/MediaPreviewDialog.vue',
  '/src/shared/ui/media/QrCode.vue',
  '/src/modules/notifications/NotificationsCenterView.vue',
];

test('production keeps feature previews out of the startup graph and chunks within budget', async () => {
  const outDir = await mkdtemp(join(tmpdir(), 'platform-bundle-budget-'));
  try {
    await build({
      root,
      logLevel: 'warn',
      define: { 'import.meta.env.VITE_EDUCATION_ENABLED': JSON.stringify('1') },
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
            const contains = (chunk, source) =>
              chunk.moduleIds.some((id) => id.split('?')[0].endsWith(source));
            for (const source of previewSources) {
              assert.ok(
                chunks.some((chunk) => contains(chunk, source)),
                `Missing feature: ${source}`,
              );
              assert.ok(
                ![...startup].some((chunk) => contains(chunk, source)),
                `Preview loaded during startup: ${source}`,
              );
            }
          },
        },
      ],
    });
  } finally {
    await rm(outDir, { recursive: true, force: true });
  }
});
