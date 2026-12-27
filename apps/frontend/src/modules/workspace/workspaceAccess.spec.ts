import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, disposePinia, setActivePinia } from 'pinia';
import { h, ref } from 'vue';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { flushPromises, mount } from '@vue/test-utils';
import { provideWorkspaceSection } from '@/app/layouts/AppWorkspaceSection.vue';
import AppWorkspaceShell from '@/app/layouts/AppWorkspaceShell.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppSearchEmptyAction from '@/shared/ui/feedback/AppSearchEmptyAction.vue';
import WorkspaceShellControls from './WorkspaceShellControls.vue';
import { createAppRouter } from '@/app/router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { NetworkError } from '@/shared/api/errors';
import { notificationsApi } from '@/shared/api/notificationsApi';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { i18n } from '@/shared/i18n';
import { activityApi } from '@/modules/activity/activityApi';
import { chatApi } from '@/modules/chat/chatApi';
import { activeNavigationRoute } from '@/shared/navigation/activeRoute';
import { useOperationsCenter } from './useOperationsCenter';
import { useWorkspaceMenuLinks } from './workspaceNavigation';

let pinia: ReturnType<typeof createPinia>;
const context = {
  organizations: [{ id: 'one', name: 'School' }],
  availableModules: ['activity', 'chat'],
};
beforeEach(() => {
  pinia = createPinia();
  setActivePinia(pinia);
  coreAdminSession.set({
    accessToken: 'token',
    refreshToken: 'refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: 'session',
  });
  const admin = useAdminAuthStore();
  admin.status = 'authenticated';
  admin.identity = {
    account: { id: 'account', personId: 'person' },
    roles: [],
    permissions: ['activity.use'],
    locale: 'en-US',
    timezone: 'UTC',
    sessionId: 'session',
  };
  vi.spyOn(workspaceApi, 'getContext').mockResolvedValue(context);
  vi.spyOn(workspaceApi, 'getCapabilities').mockResolvedValue({
    modules: { chat: true, activity: true, notifications: true },
    features: {},
    limits: {},
  });
  vi.spyOn(activityApi, 'listPlugins').mockResolvedValue({ items: [] });
  vi.spyOn(activityApi, 'getActivity').mockRejectedValue(new Error('unavailable'));
  vi.spyOn(activityApi, 'getAttempt').mockRejectedValue(new Error('unavailable'));
  vi.spyOn(chatApi, 'listOrganizations').mockResolvedValue({ items: [], personId: 'person' });
});
afterEach(() => {
  disposePinia(pinia);
  coreAdminSession.clear();
  vi.restoreAllMocks();
});

async function openTool(path: string) {
  const definition = createAppRouter(createMemoryHistory(), []);
  const adminSection = definition.options.routes
    .flatMap((record) => record.children ?? [])
    .find((record) => record.path === '/admin')!;
  const router = createRouter({ history: createMemoryHistory(), routes: [adminSection] });
  await router.push(path);
  const wrapper = mount(
    {
      setup() {
        provideWorkspaceSection();
        const links = useWorkspaceMenuLinks();
        return () =>
          h('main', [
            h(
              'nav',
              links.value.map((link) => h('a', link.routeName)),
            ),
            h(RouterView),
          ]);
      },
    },
    { global: { plugins: [pinia, i18n, router] } },
  );
  await flushPromises();
  return { wrapper, router };
}

describe('workspace access on direct URLs', () => {
  it('blocks the Drive route and menu if the installation does not grant Media', async () => {
    vi.mocked(workspaceApi.getContext).mockResolvedValueOnce({
      ...context,
      availableModules: ['media'],
    });
    vi.mocked(workspaceApi.getCapabilities).mockResolvedValueOnce({
      modules: { media: false },
      features: {},
      limits: {},
    });
    await useOperationsCenter().ensureOrganization();
    const { wrapper } = await openTool('/drive');
    try {
      expect(wrapper.get('nav').text()).not.toContain('drive');
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      expect(wrapper.find('.cloud-drive').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('displays only declared installation limits, includes zero, and clears them on session reset', async () => {
    vi.mocked(workspaceApi.getCapabilities).mockResolvedValueOnce({
      modules: { activity: true },
      features: {},
      limits: { users: 0, organizations: 15, storage_bytes: 2 ** 30 },
    });
    const operations = useOperationsCenter();
    await operations.ensureOrganization();
    const { wrapper } = await openTool('/modules');
    try {
      const limits = wrapper.get('[data-testid="workspace-limits"]');
      expect(limits.text()).toContain(i18n.global.t('workspace.installationLimits'));
      expect(limits.text()).toContain(i18n.global.t('workspace.limitUsers'));
      expect(limits.text()).not.toContain(i18n.global.t('workspace.limitDevices'));
      expect(limits.findAll('strong').map((item) => item.text())).toEqual(['0', '15', '1 GB']);
      operations.reset();
      await flushPromises();
      expect(wrapper.find('[data-testid="workspace-limits"]').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps local search and commands available but exposes global search only with workspace.use', async () => {
    const definition = createAppRouter(createMemoryHistory(), []);
    const router = createRouter({
      history: createMemoryHistory(),
      routes: definition.options.routes,
    });
    await router.push('/');
    const operations = useOperationsCenter();
    operations.availableModules = ['workspace'];
    const auth = useAdminAuthStore();
    const local = ref(false);
    const wrapper = mount(AppWorkspaceShell, {
      attachTo: document.body,
      props: { items: [], activeRoute: 'catalog' },
      slots: {
        'header-actions': () => h(WorkspaceShellControls, { showOperations: false }),
        default: () =>
          local.value
            ? [
                h(AppSearchField, {
                  id: 'local-search',
                  modelValue: 'query',
                  label: 'Filter',
                  headerSearch: 'local',
                }),
                h(AppSearchEmptyAction),
              ]
            : [],
      },
      global: { plugins: [pinia, i18n, router] },
    });
    try {
      await wrapper.get('[data-testid="command-palette-trigger"]').trigger('click');
      expect(operations.commandPaletteOpen).toBe(true);
      expect(router.currentRoute.value.path).toBe('/');
      operations.commandPaletteOpen = false;
      local.value = true;
      await flushPromises();
      await wrapper.get('[data-testid="header-search-trigger"]').trigger('click');
      await flushPromises();
      expect(document.activeElement?.id).toBe('local-search');
      expect(wrapper.find('[data-testid="search-empty-global"]').exists()).toBe(false);
      auth.identity!.permissions.push('workspace.use');
      await flushPromises();
      expect(wrapper.get('[data-testid="search-empty-global"]').attributes('href')).toBe(
        '/search?q=query',
      );
      local.value = false;
      await flushPromises();
      await wrapper.get('[data-testid="header-search-trigger"]').trigger('click');
      await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/search'));
      operations.availableModules = [];
      await flushPromises();
      expect(wrapper.find('[data-testid="command-palette-trigger"]').exists()).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });

  it('distinguishes a retryable notification outage from revoked notification access', async () => {
    useAdminAuthStore().identity!.permissions.push('notifications.use');
    const inbox = vi.spyOn(notificationsApi, 'list').mockResolvedValue({
      items: [],
      hasMore: false,
      offset: 0,
      unreadCount: 0,
    });
    vi.mocked(workspaceApi.getContext).mockResolvedValueOnce({
      ...context,
      availableModules: ['notifications'],
      notificationsAvailable: false,
    });
    await useOperationsCenter().ensureOrganization();
    const { wrapper } = await openTool('/notifications-center');
    try {
      expect(wrapper.get('nav').text()).not.toContain('universal-notifications');
      expect(wrapper.text()).toContain(i18n.global.t('workspace.notificationServiceUnavailable'));
      expect(wrapper.text()).not.toContain(i18n.global.t('common.accessDeniedTitle'));
      await wrapper.get('[role="alert"] button').trigger('click');
      await flushPromises();
      expect(workspaceApi.getContext).toHaveBeenCalledTimes(2);
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      expect(inbox).not.toHaveBeenCalled();
      useOperationsCenter().availableModules = ['notifications'];
      await flushPromises();
      expect(wrapper.get('nav').text()).toContain('universal-notifications');
      expect(inbox).toHaveBeenCalledOnce();
      expect(inbox.mock.lastCall?.[0]).toBe('one');
    } finally {
      wrapper.unmount();
    }
  });

  it('uses the menu policy for a hidden module and an unauthorized chat room', async () => {
    vi.mocked(workspaceApi.getContext).mockResolvedValueOnce({
      ...context,
      availableModules: ['chat'],
    });
    await useOperationsCenter().ensureOrganization();
    const { wrapper, router } = await openTool('/activities/attempts/example');
    try {
      expect(activeNavigationRoute(router.currentRoute.value)).toBe('universal-activities');
      expect(wrapper.get('nav').text()).not.toContain('universal-activities');
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      expect(activityApi.getAttempt).not.toHaveBeenCalled();
      await router.push('/chat/thread');
      await flushPromises();
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      expect(chatApi.listOrganizations).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps the catalog in the menu without exposing authoring and reacts to a role change', async () => {
    await useOperationsCenter().ensureOrganization();
    const { wrapper, router } = await openTool('/activities/studio');
    try {
      expect(wrapper.get('nav').text()).toContain('universal-activities');
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      expect(activityApi.listPlugins).not.toHaveBeenCalled();
      await router.push('/activities/studio/item');
      await flushPromises();
      expect(activityApi.getActivity).not.toHaveBeenCalled();
      useAdminAuthStore().identity!.permissions.push('activity.create');
      await flushPromises();
      expect(activityApi.getActivity).toHaveBeenCalledExactlyOnceWith(
        'one',
        'item',
        expect.any(AbortSignal),
      );
      useAdminAuthStore().identity!.permissions = [];
      await flushPromises();
      expect(wrapper.get('nav').text()).not.toContain('universal-activities');
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps the route retryable when workspace discovery fails and checks access before mounting', async () => {
    vi.mocked(workspaceApi.getContext).mockRejectedValueOnce(new NetworkError());
    await expect(useOperationsCenter().ensureOrganization()).rejects.toThrow();
    const { wrapper } = await openTool('/activities/studio');
    try {
      expect(wrapper.text()).not.toContain(i18n.global.t('common.accessDeniedTitle'));
      await wrapper.get('[role="alert"] button').trigger('click');
      await flushPromises();
      expect(workspaceApi.getContext).toHaveBeenCalledTimes(2);
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      expect(activityApi.listPlugins).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });
});
