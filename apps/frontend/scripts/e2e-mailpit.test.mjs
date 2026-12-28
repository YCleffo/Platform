import assert from 'node:assert/strict';
import { test } from 'node:test';
import { registerAndVerify, waitForMailToken } from './e2e-support.mjs';
import { beforeMailAction, waitForVerificationToken } from '../../../scripts/test-support/mailpit.mjs';

test('the owner password is sent only with the token from the registration email', async (t) => {
  const api = 'https://control.test';
  const mailpit = 'http://mailpit.test';
  const email = 'owner@example.test';
  const password = 'Synthetic-confirmation-07';
  const posts = [];
  t.mock.method(globalThis, 'fetch', async (input, options) => {
    const url = new URL(input);
    if (url.origin === api) {
      assert.equal(options.method, 'POST');
      posts.push([url.pathname, JSON.parse(options.body)]);
      return Response.json({}, { status: url.pathname.endsWith('/register') ? 202 : 200 });
    }
    assert.equal(url.origin, mailpit);
    if (url.pathname === '/api/v1/search')
      return Response.json({ messages: [{ ID: 'current', To: [{ Address: email }] }] });
    assert.equal(url.pathname, '/api/v1/message/current');
    return Response.json({ Text: 'https://host.test/verify-email?token=fixture' });
  });
  await registerAndVerify({ api, mailpit, email, password });
  assert.deepEqual(posts, [
    ['/api/control/auth/register', { email }],
    ['/api/control/auth/verify', { token: 'fixture', password }],
  ]);
});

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

test('a verification lookup never opens pre-existing, older, unrelated or wrong-purpose mail', async (t) => {
  const recipient = 'owner@example.test';
  const time = '2026-12-09T04:20:00Z';
  const subject = 'Verify your Platform email address';
  const summary = (ID, { Address = recipient, Subject = subject, Created = time } = {}) => ({ ID, To: [{ Address }], Created, Subject });
  const messageReads = [];
  let searches = 0;
  t.mock.method(globalThis, 'fetch', async (url, options) => {
    assert.equal(options.method, undefined, 'a lookup never deletes or marks all mail');
    if (url.pathname.endsWith('/search')) {
      searches++;
      const messages = [summary('existing')];
      if (searches > 1) messages.push(
        summary('older-outside-the-first-page', { Created: '2026-12-09T04:19:59Z' }),
        summary('unrelated', { Address: 'other@example.test' }),
        summary('reset', { Subject: 'Reset your password' }),
        summary('invalidated-in-transit'),
        summary('current'),
      );
      return Response.json({ messages }, { headers: { date: new Date(time).toUTCString() } });
    }
    messageReads.push(url.pathname);
    const token = url.pathname.endsWith('/invalidated-in-transit') ? 'invalidated' : 'fic-token';
    return Response.json({ Text: `https://host.test/verify-email?token=${token}` });
  });

  const boundary = await beforeMailAction('http://mailpit.test', recipient);
  const token = await waitForVerificationToken('http://mailpit.test', recipient, {
    boundary, matches: (message) => message.Subject === subject, accept: async (value) => value !== 'invalidated',
  });
  assert.equal(token, 'fic-token');
  assert.deepEqual(messageReads, ['/api/v1/message/invalidated-in-transit', '/api/v1/message/current']);
});
