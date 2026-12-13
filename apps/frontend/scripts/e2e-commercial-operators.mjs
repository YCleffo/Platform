// Two independent real operators, real MFA/HTTP/PG. Only the initial paid recovery case is synthetic setup.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdirSync, writeFileSync } from 'node:fs';
import { guard, actor, uiLogin, verifyOperatorRecovery, fixture, api, sql, env, suffix, observations } from './acceptance-support.mjs';
import { shellAction, launchBrowser, openTableControls, stableScreenshot, virtualPasskey } from './e2e-support.mjs';
import { captureAuthenticated, observeAuthenticated } from './frontend09-authenticated-evidence.mjs';
await guard();
const owner = await actor('operator-owner'); const first = await actor('operator-first'); const second = await actor('operator-second');
for (const operator of [first, second]) {
  sql(`INSERT INTO commercial.financial_operators(control_user_id,authorization_reference) VALUES ('${operator.id}','urn:test:financial-authorization'); INSERT INTO commercial.privacy_operators(control_user_id,authorization_reference) VALUES ('${operator.id}','urn:test:privacy-authorization');`);
}
await api('/api/control/operator/me', { token: owner.token, expected: 403 });
fixture('catalog');
const recovery = fixture('recovery', { owner: owner.id });
async function selectRowAction(page, label, rowId) {
  if (rowId) {
    // List refreshes temporarily remove every row. Wait for this exact trigger
    // so a completed dialog cannot race a count() against an empty list.
    await page.locator(`[data-row-key="${rowId}"]`).getByRole('button', { name: /^Actions for / }).click();
    await page.getByRole('menu').getByRole('menuitem', { name: label, exact: true }).click();
    return;
  }
  const buttons = page.getByRole('button', { name: /^Actions for / });
  await buttons.first().waitFor();
  for (let i = 0; i < await buttons.count(); i++) {
    await buttons.nth(i).click();
    const menu = page.getByRole('menu');
    await menu.waitFor();
    const item = menu.getByRole('menuitem', { name: label, exact: true });
    if (await item.count()) {
      await item.click();
      return;
    }
    await page.keyboard.press('Escape');
  }
  throw new Error('Expected an authorized row action: ' + label);
}

const browser = await launchBrowser();
const contexts = await Promise.all([0, 1].map(async () => {
  const c = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1440, height: 1000 } });
  await c.addInitScript(() => { localStorage.setItem('platform.locale', 'en'); localStorage.setItem('platform.theme', 'dark'); }); return c;
}));
const pages = await Promise.all(contexts.map((c) => c.newPage()));
const tokens = []; const errors = []; const states = [];
for (const [index, page] of pages.entries()) {
  page.on('pageerror', (error) => errors.push(error.message));
  page.on('response', async (r) => { if (new URL(r.url()).pathname === '/api/control/auth/mfa/login/verify' && r.ok()) tokens[index] = (await r.json()).access_token; });
}
const [a, b] = pages;
const hash = createHash('sha256').update('Synthetic external transfer evidence ' + suffix).digest('hex');
const evidence = { externalTransactionReference: 'urn:test:transfer:' + suffix, documentReference: 'urn:test:document:' + suffix, documentSha256: hash };
mkdirSync('screenshots', { recursive: true });
async function tab(page, name) {
  const navigation = page.locator('.operator-console__tabs');
  const button = navigation.getByRole('tab', { name, exact: true });
  await button.click();
  await button.and(navigation.locator('[aria-selected="true"]')).waitFor();
  assert.equal(await navigation.locator('[aria-selected="true"]').count(), 1);
}
async function fill(page, values) { for (const [name, value] of Object.entries(values)) await page.getByRole('dialog').locator(`[data-field="${name}"] input`).fill(value); }
async function confirm(page) { const d = page.getByRole('dialog'); const check = d.getByRole('checkbox', { name: 'I checked the target and confirm this action.', exact: true }); if (await check.count()) await check.check(); }
async function save(page, expected = [200, 201]) {
  await confirm(page);
  const response = page.waitForResponse((r) => r.request().method() === 'POST' && /\/api\/control\/(finance|privacy\/operator)\//.test(new URL(r.url()).pathname));
  await page.getByRole('dialog').getByRole('button', { name: 'Save', exact: true }).click();
  const result = await response; assert.ok(expected.includes(result.status()), 'Operator write HTTP ' + result.status()); return result;
}
async function dismiss(page) { await page.locator('.app-dialog--full').waitFor(); await page.keyboard.press('Escape'); await page.getByRole('dialog').waitFor({ state: 'hidden' }); }
try {
  await uiLogin(a, first, true); await uiLogin(b, second, true);
  await virtualPasskey(a);
  const button = name => a.getByRole('button', { name, exact: true });
  await button('Operator session security').click();
  await button('Add a passkey').click();
  await a.locator('#core-passkey-label').fill('Operator authenticator');
  await button('Continue on this device').click();
  await button('Rename Operator authenticator').waitFor();
  await shellAction(a, 'logout', 'Sign out operator');
  const [assertion] = await Promise.all([
    a.waitForResponse(r => new URL(r.url()).pathname === '/api/control/auth/passkeys/authentication/complete'),
    button('Sign in with a passkey').click(),
  ]);
  assert.equal(assertion.status(), 200);
  assert.equal(await assertion.headerValue('set-cookie'), null);
  const challenge = await assertion.json();
  assert.deepEqual(Object.keys(challenge).sort(), ['challenge_token', 'expires_in', 'status']);
  assert.equal(challenge.status, 'mfa_required');
  assert.equal(await a.locator('.operator-console__tabs').count(), 0);
  await verifyOperatorRecovery(a, first);
  assert.equal((await api('/api/control/operator/me', { token: tokens[0] })).user.id, first.id);
  assert.equal(sql(`SELECT count(*) FROM commercial.control_sessions WHERE control_user_id='${first.id}' AND revoked_at IS NULL AND authentication_method='passkey_recovery'`), '1');
  await button('Operator session security').click();
  await button('Remove passkey Operator authenticator').click();
  await a.getByRole('dialog').getByRole('button', { name: 'Remove passkey', exact: true }).click();
  await a.getByText('Passkey removed.', { exact: true }).waitFor();
  await button('Operator session security').click();
  states.push('operator passkey enrollment, bearer-only sign-in, recovery factor, capabilities and revocation');
  await observeAuthenticated(a);
  const operatorCapture = {
    suite: 'commercial-operator', screen: 'privacy-queue',
  };
  const requests = a.locator('.operator-console__tabs [aria-selected="true"]');
  await requests.getByText('Subject requests', { exact: true }).waitFor();
  await a.getByRole('button', { name: 'Register a request', exact: true }).and(a.locator('button:enabled')).waitFor();
  await captureAuthenticated(a, operatorCapture);

  await a.setViewportSize({ width: 393, height: 852 });
  await openTableControls(a);
  await a.getByRole('button', { name: 'Register a request', exact: true }).waitFor();
  await a.getByRole('button', { name: 'Open menu', exact: true }).click();
  const menu = a.getByRole('dialog', { name: 'Menu', exact: true });
  await menu.getByRole('button', { name: 'Light theme', exact: true }).click();
  await menu.getByRole('button', { name: /^Language EN\b/ }).click();
  await a.waitForFunction(() => document.documentElement.lang === 'ru' && document.documentElement.dataset.theme === 'light');
  await a.keyboard.press('Escape');
  await menu.waitFor({ state: 'hidden' });
  assert.notEqual(await requests.textContent(), 'Subject requests');
  assert.equal(new URL(a.url()).pathname, '/operator');
  assert.ok(await a.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1), 'Operator workspace overflows at 393px');
  await captureAuthenticated(a, operatorCapture);
  await a.setViewportSize({ width: 1440, height: 1000 });
  await shellAction(a, 'locale', 'RU: Сменить язык');
  await a.waitForFunction(() => document.documentElement.lang === 'en');
  await requests.getByText('Subject requests', { exact: true }).waitFor();
  states.push('operator tabs expose one active section; real authenticated workspace retains it across mobile locale and theme changes');

  const refresh = a.getByRole('button', { name: 'Refresh', exact: true });
  const before = await refresh.boundingBox();
  await tab(a, 'External compensation');
  const after = await refresh.boundingBox();
  assert.ok(Math.abs(before.x - after.x) < 1 && Math.abs(before.y - after.y) < 1, 'Refresh stays anchored across registers with different actions');
  await selectRowAction(a, 'Propose compensation'); await fill(a, evidence);
  sql(`UPDATE commercial.control_sessions SET primary_authenticated_at=now()-interval '1 hour',mfa_authenticated_at=now()-interval '1 hour' WHERE control_user_id='${first.id}' AND revoked_at IS NULL AND mfa_authenticated_at IS NOT NULL`);
  const step = await save(a, [403]); assert.ok(['recent_authentication_required', 'recent_mfa_required'].includes((await step.json()).error.code));
  const security = a.getByRole('dialog').locator('.operator-security'); await security.locator('.app-disclosure__trigger').click();
  await security.locator('input[type=password]').fill(env.E2E_PASSWORD);
  await security.getByRole('button', { name: 'Recover access using a backup code', exact: true }).click();
  await security.getByRole('textbox', { name: 'Recovery code', exact: true }).fill(first.recovery.shift());
  const reauth = a.waitForResponse((r) => r.url().endsWith('/auth/reauthenticate'));
  await security.getByRole('button', { name: 'Confirm operator identity', exact: true }).click(); assert.equal((await reauth).status(), 200);
  assert.equal(sql(`SELECT count(*) FROM commercial.external_compensation_attestations WHERE plan_change_id='${recovery.change_id}'`), '0', 'Step-up must not auto-submit a financial action');
  assert.equal(await a.getByRole('dialog').locator('[data-field=documentSha256] input').inputValue(), hash);
  await save(a); await dismiss(a);
  let proposal = JSON.parse(sql(`SELECT json_build_object('id',id,'status',status) FROM commercial.external_compensation_attestations WHERE plan_change_id='${recovery.change_id}' ORDER BY proposed_at DESC LIMIT 1`));
  assert.equal(proposal.status, 'proposed');
  await selectRowAction(a, 'View attestation');
  const current = a.waitForResponse((r) => r.request().method() === 'GET' && r.url().endsWith('/finance/plan-change-compensations/' + recovery.change_id));
  await a.getByRole('dialog').getByRole('button', { name: 'Open', exact: true }).click();
  assert.equal((await current).status(), 200); await dismiss(a);
  await api(`/api/control/finance/plan-change-compensations/attestations/${proposal.id}/approve`, { method: 'POST', token: tokens[0], body: evidence, expected: [403, 404] });
  states.push('two real MFA operators; expired authentication preserves evidence; explicit re-submit after step-up; self-review denied by HTTP');

  await tab(b, 'External compensation'); await selectRowAction(b, 'Approve compensation');
  assert.equal(await b.getByRole('dialog').locator('[data-field=documentSha256] input').isEditable(), false);
  sql(`UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id='${second.id}'`);
  await save(b, [403, 404]);
  await b.getByRole('dialog').waitFor({ state: 'hidden' });
  assert.equal(await b.getByRole('tab', { name: 'External compensation', exact: true }).count(), 0);
  assert.equal(sql(`SELECT status FROM commercial.external_compensation_attestations WHERE id='${proposal.id}'`), 'proposed');
  sql(`UPDATE commercial.financial_operators SET revoked_at=NULL WHERE control_user_id='${second.id}'`);
  await shellAction(b, 'logout', 'Sign out operator'); await uiLogin(b, second, true); await tab(b, 'External compensation');
  await api(`/api/control/finance/plan-change-compensations/attestations/${proposal.id}/approve`, { method: 'POST', token: tokens[1], body: { ...evidence, documentSha256: '0'.repeat(64) }, expected: 409 });
  await selectRowAction(b, 'Reject compensation'); await fill(b, { rejectionReason: 'Document requires correction.' }); await save(b); await dismiss(b);
  assert.equal(sql(`SELECT status FROM commercial.external_compensation_attestations WHERE id='${proposal.id}'`), 'rejected');
  assert.equal(sql(`SELECT compensation_status FROM commercial.subscription_plan_changes WHERE id='${recovery.change_id}'`), 'recovery_required');
  await a.getByRole('button', { name: 'Refresh', exact: true }).click(); await selectRowAction(a, 'Propose compensation'); await fill(a, evidence); await save(a); await dismiss(a);
  proposal = JSON.parse(sql(`SELECT json_build_object('id',id,'status',status) FROM commercial.external_compensation_attestations WHERE plan_change_id='${recovery.change_id}' ORDER BY proposed_at DESC LIMIT 1`));
  await b.getByRole('button', { name: 'Refresh', exact: true }).click(); await selectRowAction(b, 'Approve compensation'); await save(b); await dismiss(b);
  assert.equal(sql(`SELECT status||'/'||compensation_status FROM commercial.subscription_plan_changes WHERE id='${recovery.change_id}'`), 'refunded/succeeded');
  assert.equal(sql(`SELECT count(*) FROM commercial.refunds WHERE payment_id='${recovery.payment_id}'`), '0');
  await stableScreenshot(b, 'screenshots/operators-real-finance.png');
  states.push('permission revoked during open review evicts the form and finance UI; wrong hash rejected; reject/correct/repropose/independent approve reaches refunded once');

  await tab(a, 'Subject requests'); await a.getByRole('button', { name: 'Register a request', exact: true }).click();
  const d = a.getByRole('dialog');
  async function choose(name, value) { await d.locator(`[data-field=${name}] .app-dropdown__trigger`).click(); await a.getByRole('menu').last().locator(`[data-menu-id="${value}"]`).click(); }
  await choose('subjectKind', 'other'); await choose('requestType', 'access'); await choose('sourceChannel', 'paper');
  const now = new Date(Date.now() - 60000); const local = `${now.getFullYear()}-${String(now.getMonth()+1).padStart(2,'0')}-${String(now.getDate()).padStart(2,'0')}T${String(now.getHours()).padStart(2,'0')}:${String(now.getMinutes()).padStart(2,'0')}`;
  await fill(a, { subjectReference: 'urn:test:subject:' + suffix, identityEvidenceReference: 'urn:test:identity:' + suffix, receivedAt: local });
  await save(a); await dismiss(a);
  await selectRowAction(a, 'Resolve request'); await fill(a, { responseEvidenceReference: 'urn:test:response:' + suffix }); await save(a); await dismiss(a);
  assert.equal(sql(`SELECT status FROM commercial.privacy_subject_requests WHERE subject_reference='urn:test:subject:${suffix}'`), 'completed');
  states.push('privacy intake and evidence-bound resolution via actual operator UI/HTTP/PG');
  await stableScreenshot(a, 'screenshots/operators-real-privacy.png');
  await tab(a, 'Incidents'); await a.getByRole('button', { name: 'Register an incident', exact: true }).click();
  await fill(a, { detectedAt: local, estimatedSubjects: '1' });
  await a.getByRole('dialog').locator('[data-field=categories] input').fill('contact.email');
  await a.getByRole('dialog').locator('[data-field=categories]').getByRole('button', { name: 'Add', exact: true }).click();
  const incidentResponse = await save(a); await dismiss(a);
  const { id: incidentId } = await incidentResponse.json();
  assert.match(incidentId, /^[0-9a-f-]{36}$/);
  await selectRowAction(a, 'Close incident', incidentId);
  await save(a, [409]);
  // Response headers arrive before the form finishes handling the rejection.
  // A rejected write leaves a dirty form. Confirm discard through the nested dialog.
  await a.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click();
  await a.getByRole('dialog', { name: 'Unsaved changes', exact: true })
    .getByRole('button', { name: 'Discard changes', exact: true }).click();
  await a.getByRole('dialog').waitFor({ state: 'hidden' });
  for (const code of ['containment', 'investigation', 'initial_notification', 'investigation_notification']) {
    await selectRowAction(a, 'Record incident event', incidentId);
    await choose('eventCode', code); await fill(a, { evidenceReference: 'urn:test:incident:' + code + ':' + suffix });
    await save(a); await dismiss(a);
  }
  await selectRowAction(a, 'Close incident', incidentId); await save(a); await dismiss(a);
  assert.equal(sql(`SELECT status FROM commercial.privacy_incidents WHERE id='${incidentId}' AND created_by_user_id='${first.id}'`), 'closed');
  states.push('incident intake, early close rejected, four required evidence events, completed close via UI/HTTP/PG');
  for (const page of pages) await shellAction(page, 'logout', 'Sign out operator');
  assert.deepEqual(errors, []);
  writeFileSync('screenshots/operators-real-results.json', JSON.stringify({ passed: true, states, observations, syntheticSetup: 'Initial paid recovery fixture and external evidence references only; HTTP/DB/MFA/permissions are real.' }, null, 2));
  console.log(JSON.stringify({ passed: true, groups: states.length, realOperators: 2 }));
} catch (error) { await stableScreenshot(a, 'screenshots/operators-real-failure-a.png'); await stableScreenshot(b, 'screenshots/operators-real-failure-b.png'); throw error; }
finally { await Promise.all(contexts.map((c) => c.close())); await browser.close(); }
