import { strict as assert } from 'node:assert';
import { dirname, resolve } from 'node:path';
import { test } from 'node:test';
import { indexConsumers, parseSource } from './frontend06-calls.mjs';

// Compile in-memory modules with the same symbol resolver used by the inventory.
function trace(files) {
  const sources = Object.entries(files).map(([file, code]) => parseSource(resolve(file), code));
  const byFile = new Set(sources.map(source => source.file));
  const calls = indexConsumers(sources, (from, specifier) => {
    const path = resolve(dirname(from), specifier + '.ts');
    return byFile.has(path) ? path : undefined;
  }, expression => [expression.text ?? '{}']);
  return (file, owner, action) => [...calls(resolve(file), { owner, action }).keys()];
}

test('matches the imported client and actually invoked callbacks, not similar names or unused references', () => {
  const find = trace({
    'student.ts': 'export const api = { load() {}, save() {}, unused() {}, alias() {} };',
    'staff.ts': 'export const api = { load() {}, save() {} };',
    'loader.ts': 'export function load(first, second) { return second() }',
    'Student.vue': `<script setup lang="ts">
        import { api as client } from './student'
        import { load } from './loader'
        load(client.unused, client.load)
        const submit = flag ? client.save : client.alias
        submit()
        function other(client) { client.unused() }
        // client.unused()
      </script>`,
    'Staff.vue': `<script setup lang="ts">import { api } from './staff'</script>
      <template><button @click="api.save()">api.load()</button></template>`,
  });
  for (const action of ['load', 'save', 'alias']) {
    assert.deepEqual(find('student.ts', 'api', action), [resolve('Student.vue')]);
  }
  assert.deepEqual(find('staff.ts', 'api', 'save'), [resolve('Staff.vue')]);
  assert.deepEqual(find('staff.ts', 'api', 'load'), []);
  assert.deepEqual(find('student.ts', 'api', 'unused'), []);
});

test('tracks a destructured lazy import by module, export and local alias', () => {
  const find = trace({
    'api.ts': 'export const educationApi = { header() {}, profile() {}, unused() {} };',
    'other.ts': 'export const educationApi = { header() {} };',
    'workspace.ts': `
      export async function refresh(preferences) {
        const { educationApi: client } = await import('./api')
        return preferences ? client.profile() : client.header()
      }
      async function shadow(client) { return client.unused() }
    `,
  });
  assert.deepEqual(find('api.ts', 'educationApi', 'header'), [resolve('workspace.ts')]);
  assert.deepEqual(find('api.ts', 'educationApi', 'profile'), [resolve('workspace.ts')]);
  assert.deepEqual(find('api.ts', 'educationApi', 'unused'), []);
  assert.deepEqual(find('other.ts', 'educationApi', 'header'), []);
});

test('follows only the callback actually invoked by the selected store action', () => {
  const find = trace({
    'auth.ts': 'export const auth = { issue() {}, skipped() {}, preview() {} };',
    'store.ts': `
      export const useSession = defineStore('session', () => {
        function exchange(first, second) { return request(async () => second()) }
        function preview(first, second) { return first() }
        return { exchange, preview }
      })
    `,
    'shell.ts': `
      import { useSession } from './store'
      import { auth } from './auth'
      const session = useSession()
      session.exchange(auth.skipped, auth.issue)
      function unused(session) { session.preview(auth.preview) }
    `,
  });
  assert.deepEqual(find('auth.ts', 'auth', 'issue'), [resolve('shell.ts')]);
  assert.deepEqual(find('auth.ts', 'auth', 'skipped'), []);
  assert.deepEqual(find('auth.ts', 'auth', 'preview'), []);
});

test('follows class, local function and object aliases through cycles to real callers', () => {
  const find = trace({
    'transfers.ts': `
      export class Transfers {
        reserve() {}
        send() { this.reserve(); if (retry) this.send() }
        unused() {}
      }
      const client = new Transfers()
      function uploadFile() { client.send() }
      export const api = { upload: uploadFile }
    `,
    'Drive.vue': `<script setup lang="ts">import { api } from './transfers'; api.upload()</script>`,
  });
  assert.deepEqual(find('transfers.ts', 'Transfers', 'reserve'), [resolve('Drive.vue')]);
  assert.deepEqual(find('transfers.ts', 'Transfers', 'unused'), []);
  assert.deepEqual(find('transfers.ts', undefined, 'uploadFile'), [resolve('Drive.vue')]);
});
