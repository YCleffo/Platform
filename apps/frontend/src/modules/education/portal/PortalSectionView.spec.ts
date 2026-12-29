import { flushPromises, mount } from '@vue/test-utils';
import { createActivityWorkspacePinia } from '@/test/activityWorkspace';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { i18n } from '@/shared/i18n';
import AppCalendar from '@/shared/ui/calendar/AppCalendar.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { ApiResponseError } from '@/shared/api/errors';
import { formatNumber } from '@/shared/formatting/number';
import { educationApi } from '../api';
import { homeworkApi } from '../homework/api';
import { activityApi } from '../activityApi';
import type { ActivityProgress } from '../activityTypes';
import { studentPortalApi } from '../student/api';
import { studentSession } from '../student/session';
import PortalSectionView from './PortalSectionView.vue';
import ActivityResultList from './ActivityResultList.vue';
import LearningCalendar from './LearningCalendar.vue';

afterEach(() => {
  studentSession.organizationId = '';
  coreAdminSession.clear();
  vi.restoreAllMocks();
});

it('loads student activity progress and lessons for the visible calendar period and aborts stale requests', async () => {
  studentSession.organizationId = 'school-a';
  coreAdminSession.set({
    accessToken: 'student',
    refreshToken: 'refresh',
    sessionId: 'student',
    accessExpiresAt: '',
    sessionExpiresAt: '',
  });
  const emptyProgress: ActivityProgress = {
    typing: { attempts: 0, bestWpm: null, averageAccuracy: null, history: [] },
    logic: { attempts: 0, bestScore: null, history: [] },
    achievements: [],
    completedAssignments: 0,
  };
  let settlePrevious = () => {};
  const priorProgress = new Promise<ActivityProgress>((resolve) => {
    settlePrevious = () => resolve(emptyProgress);
  });
  const progress = vi
    .spyOn(activityApi, 'progress')
    .mockResolvedValue(emptyProgress)
    .mockReturnValueOnce(priorProgress);
  const schedule = vi
    .spyOn(studentPortalApi, 'schedule')
    .mockImplementation(async (_org, from, to) => ({ from, to, items: [] }));
  vi.spyOn(homeworkApi, 'studentList').mockResolvedValue({
    items: [],
    offset: 0,
    limit: 50,
    nextOffset: null,
    now: '2026-03-08T12:00:00Z',
  });
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/student/homework', component: PortalSectionView }],
  });
  await router.push('/student/homework');
  const wrapper = mount(LearningCalendar, {
    props: {
      family: false,
      timezone: 'Asia/Yekaterinburg',
      initialDate: '2026-03-08',
      homeworkLink: '/student/homework',
    },
    global: { plugins: [i18n, router], stubs: { AppCalendar: true } },
  });
  try {
    await flushPromises();
    const first = progress.mock.calls[0]!;
    expect(first).toEqual([
      'school-a',
      expect.any(AbortSignal),
      { from: '2026-03-01', to: '2026-03-31' },
    ]);
    wrapper
      .getComponent(AppCalendar)
      .vm.$emit('update:modelValue', { date: '2026-02-28', mode: 'day' });
    await flushPromises();
    expect(first[1]?.aborted).toBe(true);
    expect(progress).toHaveBeenLastCalledWith('school-a', expect.any(AbortSignal), {
      from: '2026-02-28',
      to: '2026-02-28',
    });
    expect(schedule).toHaveBeenLastCalledWith(
      'school-a',
      '2026-02-28',
      '2026-02-28',
      expect.any(AbortSignal),
    );
    expect(homeworkApi.studentList).toHaveBeenCalledTimes(1);
  } finally {
    settlePrevious();
    wrapper.unmount();
  }
});

it.each([0.25, '0.25'])(
  'loads revoked and pending work alongside completed attempts with score %j and rejects unknown states',
  async (rawScore) => {
    const attempt = {
      id: '00000000-0000-4000-8000-000000000003',
      activityId: '00000000-0000-4000-8000-000000000005',
      activityName: 'Practice',
      activityCode: 'platform-logic',
      source: 'browser',
      startedAt: '2026-12-01T10:00:00Z',
      finishedAt: null,
    };
    const response = {
      limit: 50,
      offset: 0,
      nextOffset: null,
      items: [
        { ...attempt, status: 'revoked' },
        {
          ...attempt,
          id: '00000000-0000-4000-8000-000000000004',
          status: 'pending_review',
          activityCode: 'platform-assessment',
        },
        {
          ...attempt,
          id: '00000000-0000-4000-8000-000000000006',
          status: 'finished',
          activityCode: 'platform-assessment',
          rawScore,
          maxScore: typeof rawScore === 'number' ? 1 : '1',
          score: 0,
        },
      ],
    };
    vi.spyOn(coreAdminHttp, 'request')
      .mockResolvedValueOnce(response)
      .mockResolvedValueOnce({ ...response, items: [{ ...attempt, status: 'unknown' }] });
    const page = await studentPortalApi.attempts('school-a');
    const wrapper = mount(ActivityResultList, {
      global: { plugins: [i18n] },
      props: { items: page.items, timezone: 'UTC', empty: 'Empty', canResume: true },
    });
    try {
      expect(wrapper.text()).toContain(i18n.global.t('education.attempt_revoked'));
      expect(wrapper.text()).toContain(i18n.global.t('education.assessmentAttempt_PENDING_REVIEW'));
      expect(wrapper.text()).toContain(i18n.global.t('education.attempt_finished'));
      const marks = wrapper.findAll('.app-item-list__row').at(-1)!.text();
      expect(marks).toMatch(/0[.,]25 \/ 1/);
      expect(marks).not.toMatch(/0 (?:баллов|points)/);
      expect(wrapper.find('a').exists()).toBe(false);
      await expect(studentPortalApi.attempts('school-a')).rejects.toThrow(ApiResponseError);
    } finally {
      wrapper.unmount();
    }
  },
);

async function openProgress() {
  studentSession.organizationId = 'school-a';
  vi.spyOn(realtimeClient, 'subscribe').mockReturnValue(() => {});
  vi.spyOn(studentPortalApi, 'activities').mockResolvedValue({
    items: [
      {
        id: '00000000-0000-4000-8000-000000000005',
        code: 'platform-typing',
        enabled: true,
        name: 'Typing',
        kind: 'typing',
        contractVersion: 1,
        config: {},
        metrics: [],
        requiredPermission: 'education.activities.use',
      },
    ],
  });
  coreAdminSession.set({
    accessToken: 'student',
    refreshToken: 'refresh',
    sessionId: 'student',
    accessExpiresAt: '',
    sessionExpiresAt: '',
  });
  vi.spyOn(activityApi, 'progress').mockRejectedValue(new Error('Summary unavailable'));
  vi.spyOn(educationApi, 'myCurriculumProgress').mockResolvedValue({
    programs: [
      {
        assignmentId: 'a',
        programId: 'p',
        name: 'My program',
        totalLessons: 3,
        completedLessons: 1,
        percent: 33,
        modules: [],
      },
    ],
  });
  vi.spyOn(homeworkApi, 'progress').mockResolvedValue({
    assigned: 17,
    completed: 2,
    pendingReview: 1,
    returned: 0,
    overdue: 0,
  });
  vi.spyOn(homeworkApi, 'studentList');
  vi.spyOn(studentPortalApi, 'attempts').mockResolvedValue({
    items: [
      {
        id: '1',
        activityId: 'a',
        activityName: 'Practice',
        activityCode: 'platform-logic',
        status: 'finished',
        source: 'training',
        startedAt: '2026-12-01T10:00:00Z',
        finishedAt: '2026-12-01T10:05:00Z',
      },
    ],
    limit: 50,
    offset: 0,
    nextOffset: null,
  });
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      {
        path: '/student/progress',
        component: PortalSectionView,
        meta: { studentSection: 'progress' },
      },
    ],
  });
  await router.push('/student/progress');
  return mount(PortalSectionView, {
    global: {
      plugins: [createActivityWorkspacePinia(), router, i18n],
      stubs: { RouterLink: true },
    },
  });
}

it('keeps independent student results visible when the progress summary fails and avoids loading unused homework pages', async () => {
  const wrapper = await openProgress();
  try {
    await flushPromises();
    expect(wrapper.findAll('h1')).toHaveLength(1);
    expect(wrapper.get('[role="alert"]').text()).toBeTruthy();
    expect(wrapper.text()).toContain('My program');
    expect(wrapper.text()).toContain('Practice');
    expect(wrapper.text()).toContain(i18n.global.t('education.attempt_finished'));
    expect(wrapper.get('.edu-homework-counts').text()).toContain('17');
    expect(homeworkApi.studentList).not.toHaveBeenCalled();
    expect(studentPortalApi.attempts).toHaveBeenCalledExactlyOnceWith(
      'school-a',
      0,
      expect.any(AbortSignal),
    );
  } finally {
    wrapper.unmount();
  }
});

const result = {
  attemptId: '00000000-0000-4000-8000-000000000001',
  durationSeconds: 25,
  language: 'en',
  keystrokes: 52,
  correctChars: 49,
  errors: 3,
  wpm: 23.5,
  accuracy: 94.23,
  createdAt: '2026-12-01T10:05:00Z',
} as const;
const typingPage = {
  items: [result],
  best: { ...result, attemptId: '00000000-0000-4000-8000-000000000002', wpm: 62.7 },
  limit: 50,
  offset: 0,
  nextOffset: null,
};

it('identifies an unmeasured speed in history without presenting it as a record', async () => {
  const wrapper = await openProgress();
  vi.spyOn(coreAdminHttp, 'request').mockResolvedValueOnce({
    ...typingPage,
    best: null,
    items: [{ ...result, speedMeasured: false, wpm: 0 }],
  });
  try {
    await wrapper.get('#history-typing-only').setValue(true);
    await flushPromises();
    expect(wrapper.text()).toContain(i18n.global.t('activity.typingSpeedUnconfirmed'));
  } finally {
    wrapper.unmount();
  }
});

it('filters training history on the server, shows the all-time record and drops stale results on school change', async () => {
  const wrapper = await openProgress();
  const request = vi.spyOn(coreAdminHttp, 'request');
  let reply!: (value: unknown) => void;
  const pending = new Promise((resolve) => {
    reply = resolve;
  });
  request.mockResolvedValueOnce({ ...typingPage, nextOffset: 50 }).mockReturnValueOnce(pending);
  try {
    await flushPromises();
    expect(request).not.toHaveBeenCalled();
    await wrapper.get('#history-typing-only').setValue(true);
    await flushPromises();
    expect(request).toHaveBeenCalledExactlyOnceWith('/education/student/typing?offset=0', {
      method: 'GET',
      headers: { 'X-Platform-Organization': 'school-a' },
      signal: expect.any(AbortSignal),
    });
    const loc = i18n.global.locale.value;
    expect(wrapper.text()).toContain(i18n.global.t('education.allTimeTypingBest'));
    expect(wrapper.text()).toContain(formatNumber(typingPage.best.wpm, loc));
    expect(wrapper.text()).toContain(formatNumber(result.wpm, loc));
    expect(wrapper.text()).not.toContain('Practice');
    const pager = wrapper
      .findAllComponents(AppPagination)
      .find((item) => item.props('label') === i18n.global.t('education.trainingHistory'));
    expect(pager?.props('nextOffset')).toBe(50);
    pager!.vm.$emit('update:offset', 50);
    await flushPromises();
    expect(request).toHaveBeenLastCalledWith(
      '/education/student/typing?offset=50',
      expect.anything(),
    );
    const signal = request.mock.calls[1]![1]!.signal;
    studentSession.organizationId = 'school-b';
    expect(signal?.aborted).toBe(true);
    reply({ ...typingPage, offset: 50 });
    await flushPromises();
    expect(request).toHaveBeenCalledTimes(2);
    expect(studentPortalApi.attempts).toHaveBeenLastCalledWith(
      'school-b',
      0,
      expect.any(AbortSignal),
    );
    expect(wrapper.text()).toContain('Practice');
    expect(wrapper.text()).not.toContain(i18n.global.t('education.allTimeTypingBest'));
  } finally {
    wrapper.unmount();
  }
});

it('keeps the history filter available when no typing results match and returns to all attempts', async () => {
  const wrapper = await openProgress();
  const typing = vi.spyOn(studentPortalApi, 'typingHistory').mockResolvedValue({
    ...typingPage,
    items: [],
    best: null,
  });
  try {
    await flushPromises();
    await wrapper.get('#history-typing-only').setValue(true);
    await flushPromises();
    expect(wrapper.text()).toContain(i18n.global.t('education.noTypingResults'));
    expect(wrapper.text()).not.toContain(i18n.global.t('education.allTimeTypingBest'));
    await wrapper.get('#history-typing-only').setValue(false);
    await flushPromises();
    expect(wrapper.text()).toContain('Practice');
    expect(typing).toHaveBeenCalledTimes(1);
    expect(studentPortalApi.attempts).toHaveBeenCalledTimes(2);
  } finally {
    wrapper.unmount();
  }
});

it('rejects mismatched offsets, a malformed record or an invalid accuracy before displaying results', async () => {
  const request = vi.spyOn(coreAdminHttp, 'request');
  for (const invalid of [
    { offset: 50 },
    { nextOffset: 0 },
    { best: {} },
    { best: { ...result, speedMeasured: false } },
    { items: [{ ...result, wpm: null }] },
    { items: [{ ...result, wpm: null, speedMeasured: false }] },
    { items: [{ ...result, accuracy: 101 }] },
  ]) {
    request.mockResolvedValueOnce({ ...typingPage, ...invalid });
    await expect(studentPortalApi.typingHistory('school-a')).rejects.toBeInstanceOf(
      ApiResponseError,
    );
  }
});
