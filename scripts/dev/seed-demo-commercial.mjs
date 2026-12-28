import { createHash } from 'node:crypto';
import { beforeMailAction, waitForVerificationToken } from '../test-support/mailpit.mjs';
import { fixtureRuntime, testRecipient } from './demo-fixture-runtime.mjs';

const defaultEmail = 'demo-owner@example.test';

async function seed() {
  const email = testRecipient(process.env.DEMO_EMAIL ?? defaultEmail);
  const password = process.env.DEMO_PASSWORD;
  if (!password || password.length < 12) throw new Error('Set a synthetic DEMO_PASSWORD of at least 12 characters.');
  const { api, mailpit } = await fixtureRuntime('commercial');
  const request = (path, options, deadline) => {
    const timeout = AbortSignal.timeout(15_000);
    return fetch(`${api}/api/control${path}`, {
      ...options, redirect: 'error', signal: deadline ? AbortSignal.any([timeout, deadline]) : timeout,
    });
  };
  const post = (path, body, headers, deadline) => request(path, {
    method: 'POST', headers: { 'Content-Type': 'application/json', ...headers }, body: JSON.stringify(body),
  }, deadline);

  async function login() {
    const credentials = { email, password };
    let response = await post('/auth/login', credentials);
    if (response.status === 401) {
      let boundary = await beforeMailAction(mailpit, email);
      const registration = await post('/auth/register', { ...credentials, locale: 'en' });
      if (registration.status !== 202) {
        const { error } = await registration.json().catch(() => ({}));
        if (![400, 409].includes(registration.status) || error?.code !== 'email_unavailable') {
          throw new Error(`Commercial demo registration failed: HTTP ${registration.status}.`);
        }
        boundary = await beforeMailAction(mailpit, email);
        const resent = await post('/auth/verification/resend', { email, locale: 'en' });
        if (resent.status !== 202) throw new Error(`Commercial demo resend failed: HTTP ${resent.status}.`);
      }
      await waitForVerificationToken(mailpit, email, {
        boundary,
        matches: (message) => message.Subject === 'Verify your Platform email address' && !message.MessageID?.startsWith('preview-'),
        pattern: /\/verify-email\?(?:[^\s"'<>]*?(?:&|&amp;))?token=(v1\.[0-9a-f-]{36}\.[A-Za-z0-9_-]{43})(?=[\s"'<>&]|$)/,
        accept: async (token, deadline) => {
          const verified = await post('/auth/verify', { token, password }, undefined, deadline);
          if (verified.status === 200) return true;
          const { error } = await verified.json().catch(() => ({}));
          // An older email already in transit may arrive after its token was invalidated by the resend.
          if (verified.status === 400 && ['verification_invalid', 'verification_expired', 'verification_used'].includes(error?.code)) return false;
          throw new Error(`Commercial demo verification failed: HTTP ${verified.status}.`);
        },
      });
      response = await post('/auth/login', credentials);
    }
    if (response.status !== 200) throw new Error(`Commercial demo login failed: HTTP ${response.status}.`);
    const result = await response.json();
    if (typeof result.access_token !== 'string') throw new Error('Commercial demo login did not return an access token.');
    return result.access_token;
  }

  const headers = { Authorization: `Bearer ${await login()}` };
  const suffix = email === defaultEmail ? '' : `-${createHash('sha256').update(email).digest('hex').slice(0, 12)}`;

  async function findAccount(code) {
    for (let offset = 0; ; offset += 100) {
      const response = await request(`/accounts?limit=100&offset=${offset}`, { headers });
      if (!response.ok) throw new Error(`Account list failed: HTTP ${response.status}.`);
      const body = await response.json();
      const account = body.items.find((item) => item.code === code);
      if (account || offset + body.items.length >= body.total || !body.items.length) return account;
    }
  }

  async function ensureAccount(code, displayName) {
    if (await findAccount(code)) return code;
    const response = await post('/accounts', { code, display_name: displayName, legal_name: null }, {
      ...headers, 'Idempotency-Key': `fixture-${code}`,
    });
    if (response.status !== 201 && response.status !== 409) throw new Error(`Commercial demo account creation failed: HTTP ${response.status}.`);
    if (!await findAccount(code)) throw new Error('The Commercial demo account is not visible to the synthetic user.');
    return code;
  }

  const workspace = await ensureAccount(`demo-workspace${suffix}`, 'Demo Workspace');
  const lab = await ensureAccount(`demo-lab${suffix}`, 'Demo Lab');
  console.log(JSON.stringify({ seeded: true, login: email, accounts: [workspace, lab] }));
}

seed().catch((error) => {
  console.error(error.message);
  process.exitCode = 1;
});
