import { flushPromises, mount } from '@vue/test-utils';
import { reactive, ref } from 'vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { createPinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';
import { coreAdminSession } from '@/core/admin/session';
import { i18n, setLocale } from '@/shared/i18n';
import { educationApi } from '../api';
import { educationRoutes } from '../routes';
import AppWorkspaceSidebar from '@/app/layouts/AppWorkspaceSidebar.vue';
import { clearStudentSession, studentSession } from './session';
import StudentLayout from './StudentLayout.vue';
vi.mock('../i18n', () => ({
  useEducationI18n: () => ({ t: (key: string) => key, locale: ref('en') }),
}));
const operations = reactive({
  contextLoaded: true,
  availableModules: ['chat', 'notifications'],
  notificationsAvailable: true,
  setOrganizationId: vi.fn(),
  ensureOrganization: vi.fn(async (_force: boolean) => 'org'),
});
vi.mock('@/modules/workspace/useOperationsCenter', () => ({
  useOperationsCenter: () => operations,
}));

async function open() {
  const router = createRouter({ history: createMemoryHistory(), routes: educationRoutes });
  await router.push('/student/home');
  const wrapper = mount(StudentLayout, {
    global: {
      plugins: [createPinia(), i18n, router],
      stubs: {
        RouterView: true,
        AppWorkspaceSection: {
          props: ['sidebar'],
          components: { AppWorkspaceSidebar },
          template:
            '<main><AppWorkspaceSidebar :sidebar="sidebar" :active-route="sidebar.activeRoute" :collapsed="false" /><slot name="page-context" /><slot /></main>',
        },
      },
    },
  });
  return { wrapper, router };
}
beforeEach(() => {
  vi.clearAllMocks();
  operations.notificationsAvailable = true;
  operations.contextLoaded = true;
  vi.spyOn(educationApi, 'context');
});
afterEach(() => {
  vi.restoreAllMocks();
  coreAdminSession.clear();
  clearStudentSession();
});
describe('student layout context', () => {
  it('retains a linked school and refuses to substitute another one for an unavailable link', async () => {
    coreAdminSession.set({
      accessToken: 'access',
      refreshToken: 'refresh',
      accessExpiresAt: '2099-01-01T00:00:00Z',
      sessionExpiresAt: '2099-01-01T00:00:00Z',
      sessionId: 'session',
    });
    vi.mocked(educationApi.context).mockResolvedValue({
      organizations: [
        { id: 'one', name: 'First', student: true },
        { id: 'two', name: 'Second', student: true },
      ],
      personId: 'person',
      displayName: 'Student',
      locale: 'en',
      timezone: 'UTC',
    });
    const { wrapper, router } = await open();
    try {
      await flushPromises();
      await router.push('/student/documents?workspaceOrg=two');
      await flushPromises();
      expect(studentSession.organizationId).toBe('two');
      expect(operations.setOrganizationId).toHaveBeenLastCalledWith('two');
      await router.push('/student/documents?workspaceOrg=other');
      await flushPromises();
      expect(studentSession.organizationId).toBe('');
      expect(operations.setOrganizationId).toHaveBeenLastCalledWith(null);
      expect(wrapper.find('router-view-stub').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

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

  it('gates chat and notifications on direct visits and distinguishes a temporary outage', async () => {
    coreAdminSession.set({
      accessToken: 'access',
      refreshToken: 'refresh',
      accessExpiresAt: '2099-01-01T00:00:00Z',
      sessionExpiresAt: '2099-01-01T00:00:00Z',
      sessionId: 'session',
    });
    vi.mocked(educationApi.context).mockResolvedValue({
      organizations: [{ id: 'org', name: 'School', student: true }],
      personId: 'private-person',
      displayName: '',
      locale: 'en',
      timezone: 'UTC',
    });
    const { wrapper, router } = await open();
    try {
      const auth = useAdminAuthStore();
      auth.status = 'authenticated';
      auth.identity = {
        account: { id: 'account', personId: 'private-person' },
        sessionId: 'session',
        roles: [],
        permissions: [],
        locale: 'en-US',
        timezone: 'UTC',
      };
      await flushPromises();
      expect(wrapper.text()).toContain(i18n.global.t('common.nameMissing'));
      expect(wrapper.text()).not.toContain('private-person');
      expect(studentSession.displayName).toBe('');
      expect(wrapper.find('a[href="/student/messages"]').exists()).toBe(false);
      expect(wrapper.find('a[href="/student/notifications"]').exists()).toBe(false);
      await router.push('/student/messages/private-thread');
      await flushPromises();
      expect(wrapper.find('router-view-stub').exists()).toBe(false);
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      auth.identity.permissions = ['chat.use', 'notifications.use'];
      await flushPromises();
      expect(wrapper.find('router-view-stub').exists()).toBe(true);
      expect(wrapper.find('a[href="/student/messages"]').exists()).toBe(true);
      expect(wrapper.find('a[href="/student/notifications"]').exists()).toBe(true);
      operations.notificationsAvailable = false;
      await router.push('/student/notifications');
      await flushPromises();
      expect(wrapper.find('router-view-stub').exists()).toBe(false);
      expect(wrapper.text()).toContain(i18n.global.t('workspace.notificationServiceUnavailable'));
      await wrapper.get('.app-error button').trigger('click');
      expect(operations.ensureOrganization).toHaveBeenCalledExactlyOnceWith(true);
      operations.notificationsAvailable = true;
      await flushPromises();
      expect(wrapper.find('router-view-stub').exists()).toBe(true);
      auth.identity.permissions = ['chat.use'];
      await flushPromises();
      expect(wrapper.find('router-view-stub').exists()).toBe(false);
      expect(wrapper.find('.app-error button').exists()).toBe(false);
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
    } finally {
      wrapper.unmount();
    }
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
