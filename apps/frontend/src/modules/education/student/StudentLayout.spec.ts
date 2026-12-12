import { flushPromises, mount } from '@vue/test-utils';
import { ref } from 'vue';
import { createPinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';
import { coreAdminSession } from '@/core/admin/session';
import { i18n, setLocale } from '@/shared/i18n';
import { educationApi } from '../api';
import { studentSession } from './session';
import StudentLayout from './StudentLayout.vue';
vi.mock('../i18n', () => ({
  useEducationI18n: () => ({ t: (key: string) => key, locale: ref('en') }),
}));
vi.mock('../api', () => ({ educationApi: { context: vi.fn() } }));
vi.mock('@/modules/workspace/useOperationsCenter', () => ({
  useOperationsCenter: () => ({ setOrganizationId: vi.fn() }),
}));

async function open() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: ['home', 'schedule', 'activities', 'achievements', 'documents'].map((section) => ({
      name: `education-student-${section}`,
      path: `/student/${section}`,
      component: { template: '<div />' },
    })),
  });
  await router.push('/student/home');
  const wrapper = mount(StudentLayout, {
    global: {
      plugins: [createPinia(), i18n, router],
      stubs: {
        RouterView: true,
        EducationState: true,
        AppWorkspaceShell: { template: '<main><slot /></main>' },
      },
    },
  });
  return { wrapper, router };
}
beforeEach(() => vi.clearAllMocks());
afterEach(() => {
  coreAdminSession.clear();
  studentSession.organizationId = '';
  studentSession.displayName = null;
});
describe('student layout context', () => {
  it('loads student membership without a selected teacher organization and clears identity on logout', async () => {
    coreAdminSession.set({
      accessToken: 'access',
      refreshToken: 'refresh',
      accessExpiresAt: '2099-01-01T00:00:00Z',
      sessionExpiresAt: '2099-01-01T00:00:00Z',
      sessionId: 'session',
    });
    vi.mocked(educationApi.context).mockResolvedValue({
      organizations: [{ id: 'org', name: 'School', student: true }],
      personId: 'person',
      displayName: 'Student A',
      locale: 'en',
      timezone: 'UTC',
    });
    const { wrapper, router } = await open();
    await flushPromises();
    expect(educationApi.context).toHaveBeenCalledTimes(1);
    expect(studentSession.organizationId).toBe('org');
    expect(wrapper.text()).toContain('Student A');
    const schedule = wrapper.get('a[href="/student/schedule"]');
    await schedule.trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.name).toBe('education-student-schedule');
    expect(schedule.attributes('aria-current')).toBe('page');
    coreAdminSession.clear();
    await flushPromises();
    expect(studentSession.organizationId).toBe('');
    expect(studentSession.displayName).toBeNull();
    expect(wrapper.text()).not.toContain('Student A');
    expect(educationApi.context).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  });

  it('keeps a manual language selection while a different server locale is in flight', async () => {
    coreAdminSession.set({
      accessToken: 'access',
      refreshToken: 'refresh',
      accessExpiresAt: '',
      sessionExpiresAt: '',
      sessionId: 'session',
    });
    type Context = Awaited<ReturnType<typeof educationApi.context>>;
    let resolveContext!: (value: Context) => void;
    vi.mocked(educationApi.context).mockReturnValue(
      new Promise((resolve) => {
        resolveContext = resolve;
      }),
    );
    const { wrapper } = await open();
    try {
      setLocale('en');
      resolveContext({
        organizations: [{ id: 'org', name: 'School', student: true }],
        personId: 'person',
        displayName: 'Student A',
        locale: 'ru-RU',
        timezone: 'Asia/Yekaterinburg',
      });
      await flushPromises();
      expect(i18n.global.locale.value).toBe('en');
      expect(document.documentElement.lang).toBe('en');
      expect(educationApi.context).toHaveBeenCalledTimes(1);
      expect(studentSession.timezone).toBe('Asia/Yekaterinburg');
    } finally {
      wrapper.unmount();
    }
  });
});
