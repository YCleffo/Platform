import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { i18n } from '@/shared/i18n';
import { educationApi } from '../api';
import { homeworkApi } from '../homework/api';
import { activityApi } from '../activityApi';
import { studentPortalApi } from '../student/api';
import { studentSession } from '../student/session';
import PortalSectionView from './PortalSectionView.vue';

afterEach(() => {
  studentSession.organizationId = '';
  coreAdminSession.clear();
  vi.restoreAllMocks();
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
