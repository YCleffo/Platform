import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { ApiResponseError } from '@/shared/api/errors';
import { activityApi as canonicalActivityApi } from '@/modules/activity/activityApi';
import { educationApi } from './api';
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

it.each([
  ['platform-typing', 'TypingConfig', 'typing'],
  ['platform-logic', 'LogicConfig', 'web-game'],
] as const)(
  'accepts the documented defaults, choices and limits for %s assignments',
  async (code, schema, kind) => {
    const contract = JSON.parse(
      readFileSync(resolve('../../contracts/openapi/education-activities.yaml'), 'utf8'),
    );
    const fields: Record<
      string,
      { default?: unknown; enum?: string[]; minimum?: number; maximum?: number }
    > = contract.components.schemas[schema].properties;
    const defaults = Object.fromEntries(
      Object.entries(fields).map(([name, rule]) => [
        name,
        name === 'maxAttempts' ? 1 : rule.default,
      ]),
    );
    const definition = (config: Record<string, unknown>) => ({
      id: logicActivity,
      code,
      name: code,
      kind,
      contractVersion: 1,
      enabled: true,
      config: {},
      metrics: [],
      requiredPermission: 'education.activities.use',
      assignments: [
        {
          id: assignment,
          activityId: logicActivity,
          activityCode: code,
          activityName: code,
          studentId: student,
          groupId: null,
          config,
          effectiveConfig: { ...defaults, ...config },
          opensAt: null,
          dueAt: null,
          completion: null,
        },
      ],
    });
    const request = vi.fn<typeof globalThis.fetch>();
    vi.stubGlobal('fetch', request);
    coreAdminSession.set({
      accessToken: 'token',
      refreshToken: 'refresh',
      accessExpiresAt: '',
      sessionExpiresAt: '',
      sessionId: person,
    });
    async function check(config: Record<string, unknown>, valid: boolean) {
      const data = definition(config);
      request.mockResolvedValueOnce(success(data));
      const response = expect(studentPortalApi.activityConfig(org, code), JSON.stringify(config));
      if (valid) await response.resolves.toEqual(data);
      else await response.rejects.toBeInstanceOf(ApiResponseError);
    }
    await check({}, true);
    for (const [name, { enum: choices, minimum, maximum }] of Object.entries(fields)) {
      if (choices) {
        for (const value of choices) await check({ [name]: value }, true);
        await check({ [name]: 'unknown' }, false);
      }
      if (minimum !== undefined && maximum !== undefined) {
        for (const value of [minimum, maximum]) await check({ [name]: value }, true);
        for (const value of [minimum - 1, minimum + 0.5, maximum + 1])
          await check({ [name]: value }, false);
      }
    }
    if (code === 'platform-typing') {
      await check({ mode: 'time' }, false);
      await check({ numbers: 1 }, false);
      await check({ punctuation: 'false' }, false);
      await check({ customText: '𝟙'.repeat(4000) }, true);
      await check({ customText: 'a'.repeat(4001) }, false);
    }
  },
);

it('reads the updated assignment page immediately after a revocation through Activity', async () => {
  const createdAt = '2026-12-21T10:15:00Z';
  const entry = {
    id: assignment,
    activityId: logicActivity,
    activityName: 'Logic',
    activityCode: 'platform-logic',
    groupId: null,
    groupName: null,
    studentId: student,
    studentPersonId: person,
    studentName: 'Student',
    config: {},
    completion: null,
    canRevoke: true,
    createdAt,
    opensAt: null,
    dueAt: null,
  };
  const page = { items: [entry], limit: 50, offset: 0, nextOffset: null };
  const request = vi
    .fn<typeof globalThis.fetch>()
    .mockResolvedValueOnce(success(page))
    .mockResolvedValueOnce(success({ id: assignment, status: 'CANCELLED', revokedAt: createdAt }))
    .mockResolvedValueOnce(success({ ...page, items: [] }));
  vi.stubGlobal('fetch', request);
  coreAdminSession.set({
    accessToken: 'token',
    refreshToken: 'refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: person,
  });
  const group = '11111111-2222-4333-8444-555555555560';
  expect((await educationApi.activityAssignments(org, 0, undefined, group)).items).toEqual([entry]);
  await canonicalActivityApi.revokeAssignment(org, assignment);
  expect((await educationApi.activityAssignments(org, 0, undefined, group)).items).toEqual([]);
  expect(request).toHaveBeenCalledTimes(3);
  expect(request.mock.calls[2]![0]).toEqual(request.mock.calls[0]![0]);
  expect(request.mock.calls[1]![1]?.method).toBe('POST');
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
