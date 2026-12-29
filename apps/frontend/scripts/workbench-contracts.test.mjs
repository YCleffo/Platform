import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { runnerImport } from 'vite';

async function load(file) {
  const { module } = await runnerImport(resolve(file), { configFile: false, envFile: false });
  return module;
}
const { coreOperations, coreResources } = await load('src/modules/admin/workbench/catalog.ts');

test('all migrated Core methods, paths and permissions match actual server middleware', () => {
  const source = readFileSync(resolve('../backend/config/common/routes.php'), 'utf8');
  const normalize = (path) => path.replace(/\{\w+\}/g, '{}');
  const routes = source.split(/(?=Route::)/).flatMap((block) => {
    const path = /Route::(\w+)\('([^']+)'/.exec(block);
    return path
      ? [
          {
            method: path[1].toUpperCase(),
            path: normalize(path[2]),
            permission: /\$permission\('([^']+)'/.exec(block)?.[1] ?? '',
          },
        ]
      : [];
  });
  for (const op of coreOperations) {
    const route = routes.find(
      (r) => r.method === op.method && r.path === normalize('/api' + op.path),
    );
    assert.ok(route, op.key);
    assert.equal(op.permission, route.permission, op.key);
  }
  for (const resource of coreResources) {
    const route = routes.find((r) => r.method === 'GET' && r.path === '/api' + resource.path);
    assert.equal(resource.permission, route?.permission, resource.key);
  }
});

test('all Core actions use a Solar icon from the local sprite', () => {
  const sprite = readFileSync('src/shared/ui/icons/sprite.svg', 'utf8');
  const ids = new Set([...sprite.matchAll(/<symbol id="([^"]+)"/g)].map((match) => match[1]));
  for (const action of coreOperations) assert.ok(ids.has(action.icon), action.key);
});

test('dynamic workflow action, field and choice labels exist in English and Russian', async () => {
  const { operatorOperations } = await load('src/modules/commercial/operator/operations.ts');
  for (const locale of ['en', 'ru']) {
    const { default: messages } = await load(`src/shared/i18n/messages/${locale}.ts`);
    for (const operation of [...coreOperations, ...operatorOperations]) {
      assert.ok(operation.label.split('.').reduce((value, key) => value?.[key], messages), operation.label);
      for (const field of operation.fields) {
        assert.ok(messages.workbench.fields[field.name], field.name);
        for (const option of field.options ?? []) assert.ok(messages.workbench.options[option], option);
      }
    }
  }
});
