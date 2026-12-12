import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { i18n } from '@/shared/i18n';
import AppCalendar from '@/shared/ui/calendar/AppCalendar.vue';
import { educationApi } from '../api';
import { homeworkApi } from '../homework/api';
import { activityApi } from '../activityApi';
import type { ActivityProgress } from '../activityTypes';
import { studentPortalApi } from '../student/api';
import { studentSession } from '../student/session';
import PortalSectionView from './PortalSectionView.vue';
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

it('keeps independent student results visible when the progress summary fails and avoids loading unused homework pages', async () => {
  studentSession.organizationId = 'school-a';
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
  const wrapper = mount(PortalSectionView, {
    global: { plugins: [createPinia(), router, i18n], stubs: { RouterLink: true } },
  });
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
