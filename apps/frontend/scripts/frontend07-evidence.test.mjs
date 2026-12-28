import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdtempSync, readFileSync, unlinkSync, rmdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { maxEvidenceAge, missingScenarios, readEvidence, readEvidenceSet } from './frontend07-evidence.mjs';

const inventory = JSON.parse(readFileSync(new URL('./fixtures/frontend07-coverage.json', import.meta.url), 'utf8'));

test('indirect clients retain a concrete UI source and application services stay outside route counts', () => {
  const row = endpoint => inventory.operations.find(item => item.endpoint === endpoint);
  for (const [endpoint, view, route] of [
    ['GET /api/control/operator/me', 'OperatorConsole.vue'],
    ['POST /api/control/auth/refresh', 'OperatorCatalogView.vue'],
    ['POST /api/auth/password-reset/request', 'CoreRecoveryRequestView.vue'],
    ['POST /api/auth/me/presence/heartbeat', 'usePresenceHeartbeat.ts'],
    ['GET /api/education/student/achievements', 'StudentAchievementsView.vue'],
    ['GET /api/education/student/activities', 'activityCatalog.ts', 'education-student-activities'],
    ['GET /api/education/activities', 'activityCatalog.ts', 'education-group-activities'],
    ['PUT /api/activity/modules/{id}', 'ActivityModulesView.vue', 'activity-modules'],
    ['GET /api/activity/mafia/games', 'useMafiaSession.ts', 'activity-mafia'],
    ['POST /api/activity/mafia/games', 'useMafiaSession.ts', 'activity-mafia'],
    ['GET /api/activity/mafia/games/{id}', 'useMafiaSession.ts', 'activity-mafia-game'],
    ['POST /api/activity/mafia/games/{id}/commands', 'useMafiaSession.ts', 'activity-mafia-game'],
    ['GET /api/education/student/home', 'StudentActivityView.vue'],
    ['GET /api/education/student/curriculum-progress', 'StudentCurriculumProgress.vue'],
    ['POST /api/storage/transfers/{id}/abort', 'useStudentDocuments.ts'],
    ['POST /api/media/reserve', 'useDriveUploads.ts'],
    ['GET /api/realtime/presence', 'useChatSession.ts'],
    ['POST /api/workspace/operations', 'useOperationsCenter.ts'],
  ]) {
    const operation = row(endpoint);
    assert.ok(operation?.ui.some(site => site.file.endsWith('/' + view)
      && (route ? site.routes.includes(route) : site.routes.length)), endpoint);
    assert.equal(operation.evidenceStages.realBrowserE2ePassed, 'NOT_VERIFIED');
  }
  for (const endpoint of ['GET /api/realtime/events', 'POST /api/realtime/ticket']) {
    const operation = row(endpoint);
    assert.ok(operation.ui.some(site => site.appRoot === 'apps/frontend/src/App.vue'
      && site.file.endsWith('/WorkspaceShellOverlays.vue')));
    assert.equal(operation.evidenceStages.applicationConsumerExists, true);
    assert.equal(operation.evidenceStages.routedUiConsumerExists, false);
  }
  assert.deepEqual(row('POST /api/auth/me/identities/{provider}/link/start').ui.flatMap(site => site.routes),
    ['admin-security-identities']);
  assert.deepEqual(row('GET /api/control/accounts/{accountId}/analytics').ui.map(site => site.file.split('/').at(-1)),
    ['AccountAnalyticsView.vue']);
  assert.equal(inventory.static.clientWithoutConsumer, 0);
});

test('customer checkout and its resumption keep their billing permission and MFA evidence', () => {
  for (const action of ['checkout', 'attempts/{attemptId}/resume']) {
    const endpoint = `POST /api/control/accounts/{accountId}/payments/{paymentId}/${action}`;
    const { permission } = inventory.operations.find(row => row.endpoint === endpoint);
    assert.deepEqual(permission.permissions, ['billing.manage'], endpoint);
    assert.ok(permission.authorization.some(evidence => evidence.requirement === 'Recent MFA'), endpoint);
  }
});

test('shared passkey management resolves to each page that binds the matching API client', () => {
  for (const [plane, views] of [
    ['Core', ['AdminPasskeysView.vue']],
    ['Commercial', ['OperatorSecurity.vue', 'SecuritySettingsView.vue']],
  ]) {
    const rows = inventory.operations.filter(row => row.plane === plane && /\/passkeys(?:\/|$)/.test(row.endpoint)
      && !row.endpoint.includes('/authentication/'));
    for (const method of ['passkeys', 'registrationOptions', 'registerPasskey', 'renamePasskey', 'revokePasskey']) {
      const entry = rows.find(row => row.frontendApi.some(client => client.action === method));
      assert.ok(entry, plane + ' ' + method);
      assert.deepEqual(entry.ui.map(page => page.file.split('/').at(-1)).sort(), views, entry.endpoint);
    }
  }
});

test('recipient consent, question management, assignments and operator login have routed actions with contracts', () => {
  for (const [endpoint, component] of [
    ['GET /api/control/accounts/{accountId}/billing-recipients', 'BillingRecipientsCard.vue'],
    ['PUT /api/control/accounts/{accountId}/deployments/{deploymentId}/billing-recipient', 'BillingRecipientsCard.vue'],
    ['DELETE /api/control/accounts/{accountId}/deployments/{deploymentId}/billing-recipient/{bindingId}', 'BillingRecipientsCard.vue'],
    ['GET /api/notifications/billing-recipients/{organizationId}', 'BillingRecipientPreferences.vue'],
    ['PUT /api/notifications/billing-recipients/{organizationId}/{bindingId}', 'BillingRecipientPreferences.vue'],
    ['DELETE /api/notifications/billing-recipients/{organizationId}/{bindingId}', 'BillingRecipientPreferences.vue'],
    ['POST /api/activity/question-bank/import', 'QuestionBankImport.vue'],
    ['POST /api/activity/question-bank/{id}/archive', 'QuestionBankDrawer.vue'],
    ['GET /api/activity/assignments', 'AssessmentListView.vue'],
    ['POST /api/control/auth/passkeys/authentication/start', 'OperatorConsole.vue'],
    ['POST /api/control/auth/passkeys/authentication/complete', 'OperatorConsole.vue'],
  ]) {
    const row = inventory.operations.find(item => item.endpoint === endpoint);
    assert.ok(row?.evidenceStages.contractDocumented && row.evidenceStages.clientCallExists, endpoint);
    assert.ok(row.ui.some(item => item.file.endsWith('/' + component) && item.routes.length), endpoint);
  }
  const status = inventory.operations.find(item => item.endpoint === 'POST /api/m2m/billing/recipient/status');
  assert.equal(status?.coverage, 'INTERNAL');
  assert.equal(status.evidenceStages.clientCallExists, false);
});

test('the web shell uses the browser login pair and leaves native grants to native clients', () => {
  for (const endpoint of ['POST /api/control/me/workspace-login', 'POST /api/auth/workspace-login']) {
    const web = inventory.operations.find(item => item.endpoint === endpoint);
    const native = inventory.operations.find(item => item.endpoint === endpoint + '/native');
    assert.ok(web.evidenceStages.contractDocumented && web.evidenceStages.clientCallExists);
    assert.ok(web.ui.length > 0);
    assert.equal(native.coverage, 'NOT_UI_REQUIRED');
    assert.equal(native.alternative.endpoint, endpoint);
    assert.equal(native.evidenceStages.contractDocumented, true);
    assert.equal(native.evidenceStages.clientCallExists, false);
    assert.equal(native.evidenceStages.realBrowserE2ePassed, 'NOT_VERIFIED');
    assert.ok(native.test.some(item => item.type === 'Integration' && item.file.endsWith('/e2e-platform-session.mjs')));
  }
});

test('alternate operations preserve the distinction between HTTP clients and transport evidence', () => {
  const find = endpoint => inventory.operations.find(row => row.endpoint === endpoint);
  const history = find('GET /api/education/student/typing');
  assert.ok(history.evidenceStages.clientCallExists && history.evidenceStages.routedUiConsumerExists);
  const heartbeat = find('POST /api/realtime/presence');
  assert.equal(heartbeat.transport.protocol, 'WebSocket');
  const typing = find('POST /api/activity/typing/bootstrap');
  assert.equal(typing.alternative.endpoint, 'POST /api/activity/plugins/{}/bootstrap');
  for (const row of [heartbeat, typing]) {
    assert.equal(row.evidenceStages.clientCallExists, false);
    assert.equal(row.evidenceStages.realBrowserE2ePassed, 'NOT_VERIFIED');
  }
});

test('coverage verifies exact, fresh browser artifacts and identifies incomplete runs', () => {
  const directory = mkdtempSync(join(tmpdir(), 'platform-frontend07-test-'));
  const manifestPath = join(directory, 'manifest.json');
  const artifact = 'teacher.json';
  const artifactPath = join(directory, artifact);
  const now = Date.now();
  const revision = { testedSha: 'a'.repeat(40), sourceDigest: 'b'.repeat(64), sourceDirty: true };
  const runId = 'test-run';
  const proofSha256 = 'c'.repeat(64);
  const timestamp = new Date(now).toISOString();
  const id = 'teacher-enrollment-journal';
  const testFile = 'apps/frontend/scripts/e2e-education-roles.mjs';
  const status = 'PASS';
  const attestation = JSON.stringify({
    runId, testedSha: revision.testedSha, sourceDigest: revision.sourceDigest, timestamp,
    proofSha256, id, testFile, status, testArgument: 'teacher', exitCode: 0,
  });
  try {
    writeFileSync(artifactPath, attestation);
    writeFileSync(manifestPath, JSON.stringify({
      version: 1, runId, ...revision, environment: { kind: 'isolated-ci', proofSha256 },
      scenarios: [{
        id, testFile, status, timestamp, artifact,
        artifactSha256: createHash('sha256').update(attestation).digest('hex'),
        userActionReachable: true, persistentResultVerified: true, securityBoundaryVerified: true,
      }],
    }));

    assert.deepEqual(missingScenarios(readEvidence(manifestPath, revision, now)), ['classroom-lifecycle', 'storage-recovery']);
    assert.deepEqual(readEvidenceSet([manifestPath], revision, now).runIds, [runId]);
    assert.throws(() => readEvidenceSet([manifestPath, manifestPath], revision, now), /more than one/);
    assert.throws(() => readEvidence(manifestPath, { ...revision, sourceDigest: 'd'.repeat(64) }, now), /sourceDigest differs/);
    assert.throws(() => readEvidence(manifestPath, revision, now + maxEvidenceAge + 1), /stale timestamp/);

    writeFileSync(artifactPath, JSON.stringify({ ...JSON.parse(attestation), exitCode: 1 }));
    assert.throws(() => readEvidence(manifestPath, revision, now), /Artifact digest mismatch/);
  } finally {
    unlinkSync(artifactPath);
    unlinkSync(manifestPath);
    rmdirSync(directory);
  }
});
