import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppLinkSection from '@/shared/ui/surfaces/AppLinkSection.vue';
import TodayView from './TodayView.vue';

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

async function open() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/calendar', name: 'education-calendar', component: TodayView },
      { path: '/:pathMatch(.*)*', component: TodayView },
    ],
  });
  await router.push('/today');
  await router.isReady();
  const wrapper = mount(TodayView, { global: { plugins: [i18n, router] } });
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
  const wrapper = await open();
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
