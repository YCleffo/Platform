import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { activityApi } from '@/modules/activity/activityApi';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { educationRoutes } from './routes';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppLinkSection from '@/shared/ui/surfaces/AppLinkSection.vue';
import TodayView from './TodayView.vue';
import { actT } from '@/modules/activity/activityI18n';

const dashboard = vi.hoisted(() => vi.fn());
vi.mock('@/shared/api/workspaceApi', () => ({ workspaceApi: { getDashboard: dashboard } }));
vi.mock('./workspace', () => ({
  useEducationWorkspace: () => ({
    organizationId: 'school',
    revision: 1,
    header: {
      date: '2026-12-11',
      now: '2026-12-11T10:00:00Z',
      timezone: 'UTC',
      greeting: 'morning',
    },
  }),
}));
vi.mock('./api', () => ({
  educationApi: {
    timeline: async () => ({ items: [] }),
    attention: async () => ({ items: [] }),
    next: async () => null,
  },
}));

beforeEach(() => {
  coreAdminSession.set({
    accessToken: 'access',
    refreshToken: 'refresh',
    sessionId: 'session',
    accessExpiresAt: '',
    sessionExpiresAt: '',
  });
  vi.spyOn(realtimeClient, 'subscribe').mockReturnValue(() => {});
  vi.spyOn(activityApi, 'listModules').mockResolvedValue({
    items: [{ code: 'platform-assessment', enabled: true, available: true }],
    canManage: false,
  });
});
afterEach(() => coreAdminSession.clear());

async function open(permissions: string[] = []) {
  const router = createRouter({ history: createMemoryHistory(), routes: educationRoutes });
  const pinia = createPinia();
  const auth = useAdminAuthStore(pinia);
  auth.status = 'authenticated';
  auth.identity = {
    account: { id: 'account', personId: 'teacher' },
    sessionId: 'session',
    roles: [],
    permissions,
    locale: 'en-US',
    timezone: 'UTC',
  };
  const operations = useOperationsCenter(pinia);
  operations.availableModules = ['education', 'chat', 'activity', 'notifications'];
  operations.notificationsAvailable = true;
  operations.contextLoaded = true;
  await router.push('/today');
  await router.isReady();
  const wrapper = mount(TodayView, { global: { plugins: [pinia, i18n, router] } });
  await flushPromises();
  return wrapper;
}

it('presents dashboard destinations in shared link sections and keeps unread status visible', async () => {
  dashboard.mockResolvedValueOnce({
    widgets: [
      {
        id: 'education.overview',
        data: {
          upcomingLessons: [
            {
              id: 'l',
              title: 'Phonetics',
              groupName: 'Level 1',
              startsAt: '2026-12-11T11:00:00Z',
              endsAt: '2026-12-11T12:00:00Z',
            },
          ],
          currentGroups: [{ id: 'g', name: 'Level 1', studentCount: 2 }],
          pendingReviews: [{ submissionId: 's', assignmentTitle: 'Reading', state: 'SUBMITTED' }],
          pendingManualGrading: [
            { activityId: 'a', attemptId: 't', activityTitle: 'Speaking', studentName: 'Ada' },
          ],
        },
      },
      {
        id: 'notifications.unread',
        data: { items: [{ id: 'n', title: 'Update', body: 'Room 4', resourcePath: '/lessons/l' }] },
      },
    ],
  });
  const wrapper = await open([
    'activity.use',
    'activity.review',
    'education.people.manage',
    'education.homework.manage',
    'notifications.use',
    'chat.use',
  ]);
  try {
    const sections = wrapper.findAllComponents(AppLinkSection);
    expect(sections.map((section) => section.get('li a').attributes('href'))).toEqual([
      '/lessons/l',
      '/groups/g',
      '/homework/submissions/s',
      '/assessments/a/results/t',
      '/lessons/l',
    ]);
    expect(sections[2]!.text()).toContain(i18n.global.t('education.homeworkSUBMITTED'));
    expect(sections[3]!.text()).toContain('Ada');
    expect(sections[4]!.text()).toContain('Room 4');
    expect(sections[4]!.text()).toContain(i18n.global.t('education.unread'));
    expect(wrapper.get('[data-action="writeMessage"]').attributes('href')).toBe('/messages/new');
    expect(wrapper.find('[data-action="createLesson"]').exists()).toBe(false);
    expect(wrapper.find('[data-action="uploadMaterials"]').exists()).toBe(false);
    expect(wrapper.get('[data-action="createGroup"]').attributes('href')).toBe('/groups/new');
    useAdminAuthStore().identity!.permissions = [];
    await flushPromises();
    expect(wrapper.find('[data-action="writeMessage"]').exists()).toBe(false);
    expect(wrapper.find('[data-action="createGroup"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Room 4');
    expect(wrapper.text()).not.toContain('Ada');
  } finally {
    wrapper.unmount();
  }
});

it('omits dashboard sections without data', async () => {
  dashboard.mockResolvedValueOnce({ widgets: [] });
  const wrapper = await open();
  try {
    expect(wrapper.find('.app-item-list').exists()).toBe(false);
    expect(wrapper.find('.edu-today-secondary').exists()).toBe(false);
  } finally {
    wrapper.unmount();
  }
});

it('removes a review link immediately on an organization module change, even with a stale dashboard', async () => {
  const view = {
    widgets: [
      {
        id: 'education.overview',
        data: {
          pendingManualGrading: [
            { activityId: 'a', attemptId: 't', activityTitle: 'Speaking', studentName: 'Ada' },
          ],
        },
      },
    ],
  };
  dashboard.mockResolvedValue(view);
  const wrapper = await open(['activity.use', 'activity.review']);
  try {
    expect(wrapper.find('a[href="/assessments/a/results/t"]').exists()).toBe(true);
    vi.mocked(activityApi.listModules).mockResolvedValueOnce({
      items: [{ code: 'platform-assessment', enabled: false, available: true }],
      canManage: false,
    });
    const subscription = vi
      .mocked(realtimeClient.subscribe)
      .mock.calls.find(([channel]) => channel === 'org:school');
    expect(subscription).toBeDefined();
    subscription![1]({
      seq: 1,
      eventId: 'change',
      organizationId: 'school',
      channel: 'org:school',
      eventType: 'activity.modules.changed',
      aggregateType: 'activity_module',
      aggregateId: 'platform-assessment',
      actorAccountId: null,
      actorPersonId: null,
      payload: { code: 'platform-assessment', enabled: false },
      targetPersonIds: null,
      createdAt: '2026-12-11T10:00:00Z',
    });
    await flushPromises();
    expect(wrapper.find('a[href="/assessments/a/results/t"]').exists()).toBe(false);
    expect(wrapper.find('a[href="/assessments"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Ada');
    expect(wrapper.text()).not.toContain(actT('activityUnavailable'));
    expect(activityApi.listModules).toHaveBeenCalledTimes(2);
  } finally {
    wrapper.unmount();
  }
});
