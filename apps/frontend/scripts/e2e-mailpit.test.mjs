import assert from 'node:assert/strict';
import { test } from 'node:test';
import { waitForMailToken } from './e2e-support.mjs';

test('Mailpit polling accepts a fresh link only for the exact recipient', async (t) => {
  const requests = [];
  t.mock.method(globalThis, 'fetch', async (url) => {
    requests.push(url.pathname);
    if (url.pathname === '/api/v1/search') {
      assert.equal(url.searchParams.get('query'), 'to:owner@example.test');
      return Response.json({ messages: [
        { ID: 'other', To: [{ Address: 'co-owner@example.test' }] },
        { ID: 'vanished', To: [{ Address: 'owner@example.test' }] },
        { ID: 'old', To: [{ Address: 'owner@example.test' }] },
        { ID: 'new', To: [{ Address: 'Owner@example.test' }] },
      ] });
    }
    if (url.pathname.endsWith('/vanished')) return new Response(null, { status: 404 });
    if (url.pathname.endsWith('/old')) return Response.json({ Text: 'https://host.test/invitation#token=old' });
    return Response.json({ HTML: '<a href="https://host.test/invitation#token=fresh%3Avalue">Open</a>' });
  });

  assert.equal(await waitForMailToken('http://mailpit.test', 'owner@example.test', { exclude: 'old' }), 'fresh:value');
  assert.deepEqual(requests, ['/api/v1/search', '/api/v1/message/vanished', '/api/v1/message/old', '/api/v1/message/new']);
});

test('Mailpit HTTP errors identify the failed stage without inspecting message bodies', async (t) => {
  t.mock.method(globalThis, 'fetch', async () => new Response('private mail body', { status: 503 }));
  await assert.rejects(waitForMailToken('http://mailpit.test', 'owner@example.test'), {
    message: 'Mailpit search failed: HTTP 503',
  });
});
