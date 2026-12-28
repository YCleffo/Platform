/// <reference types="node" />
import { existsSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, inject, it, vi } from 'vitest';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { coreAdminSession } from '@/core/admin/session';
import { notificationsApi } from '@/shared/api/notificationsApi';
import { educationApi } from '../api';
import { homeworkApi } from './api';

vi.mock('@/shared/api/core/adminHttp', () => ({
  coreAdminHttp: { request: vi.fn(), binary: vi.fn() },
}));

declare module 'vitest' {
  interface ProvidedContext {
    homeworkEvidence?: Record<string, unknown>;
  }
}

// The isolated student E2E passes its own responses in memory. Local HTTP smoke writes this file.
const path = resolve(
  process.cwd(),
  '../../runtime/education-local/smoke/homework-api-evidence.json',
);
const evidence =
  inject('homeworkEvidence') ??
  (existsSync(path)
    ? (JSON.parse(readFileSync(path, 'utf8')) as Record<string, unknown>)
    : undefined);
const live = evidence !== undefined;
describe.skipIf(!live)('Homework Vue guards against real isolated HTTP responses', () => {
  const payload = evidence ?? {};
  const org = '01900000-0000-7000-8000-000000000001';
  afterEach(() => coreAdminSession.clear());
  it('accepts publication, immutable answers and Typing evidence from the integrated backend', async () => {
    coreAdminSession.set({
      accessToken: 'contract',
      refreshToken: 'contract',
      accessExpiresAt: '',
      sessionExpiresAt: '',
      sessionId: 'contract',
    });
    for (const key of ['created', 'published']) {
      vi.mocked(coreAdminHttp.request).mockResolvedValue(payload[key]);
      await expect(homeworkApi.detail(org, org)).resolves.toEqual(payload[key]);
    }
    for (const key of ['notStarted', 'submitted', 'reviewed', 'typing']) {
      vi.mocked(coreAdminHttp.request).mockResolvedValue(payload[key]);
      await expect(homeworkApi.studentDetail(org, org)).resolves.toEqual(payload[key]);
    }
  });
  it('accepts lists, progress, notifications and the Core-backed parent card', async () => {
    coreAdminSession.set({
      accessToken: 'contract',
      refreshToken: 'contract',
      accessExpiresAt: '',
      sessionExpiresAt: '',
      sessionId: 'contract',
    });
    for (const [key, call] of [
      ['teacherList', () => homeworkApi.list(org, {})],
      ['studentList', () => homeworkApi.studentList(org, {})],
      ['studentProgress', () => homeworkApi.progress(org, {}, true)],
      ['teacherProgress', () => homeworkApi.progress(org)],
      ['history', () => homeworkApi.history(org, org)],
      ['recipients', () => homeworkApi.submissions(org, org)],
      ['teacherNotifications', () => notificationsApi.list(org)],
      ['studentNotifications', () => notificationsApi.list(org)],
      ['studentCard', () => educationApi.student(org, org)],
    ] as const) {
      vi.mocked(coreAdminHttp.request).mockResolvedValue(payload[key]);
      await expect(call()).resolves.toEqual(payload[key]);
    }
  });
});
