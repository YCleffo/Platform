import { afterEach, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { activityApi as canonicalActivityApi } from '@/modules/activity/activityApi';
import { parentApi } from './parent/api';
import { studentPortalApi } from './student/api';

const org = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
const student = '11111111-2222-3333-4444-555555555555';
const person = '11111111-2222-3333-4444-555555555556';
const attempt = '11111111-2222-3333-4444-555555555557';
const assignment = '11111111-2222-3333-4444-555555555558';
const logicActivity = '11111111-2222-3333-4444-555555555559';
const success = (data: unknown) => Response.json({ status: 'success', data });

afterEach(() => {
  vi.unstubAllGlobals();
  coreAdminSession.clear();
});

it('sends guardian and canonical activity mutations as JSON objects through the real Core transport', async () => {
  const fetch = vi
    .fn<typeof globalThis.fetch>()
    .mockResolvedValueOnce(success({ updated: true }))
    .mockResolvedValueOnce(
      success({
        id: logicActivity,
        code: 'platform-typing',
        name: 'Typing',
        kind: 'typing',
        contractVersion: 1,
        enabled: true,
        config: {},
        metrics: [],
        requiredPermission: 'education.activities.use',
        assignments: [],
      }),
    )
    .mockResolvedValueOnce(
      success({ id: logicActivity, pluginCode: 'platform-logic', title: 'Logic & Patterns Lab' }),
    )
    .mockResolvedValueOnce(
      success({
        id: attempt,
        activityId: logicActivity,
        pluginCode: 'platform-logic',
        state: 'IN_PROGRESS',
        revision: 1,
      }),
    );
  vi.stubGlobal('fetch', fetch);
  coreAdminSession.set({
    accessToken: 'token',
    refreshToken: 'refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: person,
  });

  await parentApi.addGuardian(org, student, person, 'guardian');
  await studentPortalApi.activityConfig(org, 'platform-typing');
  const boot = await canonicalActivityApi.bootstrapPlugin(org, 'platform-logic');
  await canonicalActivityApi.startAttempt(org, boot.id, { assignmentId: assignment });

  expect(
    fetch.mock.calls.map(([url, options]) => ({
      path: new URL(String(url)).pathname,
      method: options?.method,
      body: JSON.parse(String(options?.body ?? '{}')),
      education: new Headers(options?.headers).get('X-Education-Organization'),
      platform: new Headers(options?.headers).get('X-Platform-Organization'),
    })),
  ).toEqual([
    {
      path: `/api/education/students/${student}/guardians`,
      method: 'POST',
      education: null,
      platform: org,
      body: { personId: person, relationship: 'guardian' },
    },
    {
      path: '/api/education/student/activities/platform-typing',
      method: 'GET',
      education: null,
      platform: org,
      body: {},
    },
    {
      path: '/api/activity/plugins/platform-logic/bootstrap',
      method: 'POST',
      education: null,
      platform: org,
      body: {},
    },
    {
      path: `/api/activity/items/${logicActivity}/attempts`,
      method: 'POST',
      education: null,
      platform: org,
      body: { assignmentId: assignment },
    },
  ]);
});
