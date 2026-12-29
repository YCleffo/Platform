import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createAppRouter } from '@/app/router';
import { commercialAccount } from '@/core/api';
import { educationRoutes } from '@/modules/education/routes';
import { ApiError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import { mediaController } from '@/shared/media/mediaController';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { notificationsApi, type NotificationDeliverySettings } from '@/shared/api/notificationsApi';
import { clearToasts } from '@/shared/composables/useToast';
import AppToast from '@/shared/ui/feedback/AppToast.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import AppTableToolbar from '@/shared/ui/data/AppTableToolbar.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import TrashView from './TrashView.vue';
import GlobalSearchView from './GlobalSearchView.vue';
import UndoToastHost from './UndoToastHost.vue';
import CommandPalette from './CommandPalette.vue';
import WorkspaceDashboardView from './WorkspaceDashboardView.vue';
import WorkspaceShellOverlays from './WorkspaceShellOverlays.vue';
import { workspaceDestinations } from './workspaceNavigation';
import NotificationsCenterView from '@/modules/notifications/NotificationsCenterView.vue';
import { useOperationsCenter } from './useOperationsCenter';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';

vi.mock('@/shared/api/workspaceApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/shared/api/workspaceApi')>();
  return {
    ...actual,
    workspaceApi: {
      getContext: vi.fn(),
      getCapabilities: vi.fn().mockResolvedValue({
        modules: { workspace: true },
        features: {},
        limits: {},
      }),
      getDashboard: vi.fn(),
      getPreferences: vi.fn(),
      updatePreferences: vi.fn(),
      search: vi.fn(),
      executeAction: vi.fn(),
      listOperations: vi.fn(),
      undoOperation: vi.fn(),
      cancelOperation: vi.fn(),
      retryOperation: vi.fn(),
      listTrash: vi.fn(),
      getTrashThumbnail: vi.fn(),
      restoreTrashItem: vi.fn(),
      purgeTrashItem: vi.fn(),
      emptyTrash: vi.fn(),
      emptyOrganizationTrash: vi.fn(),
    },
  };
});

vi.mock('@/shared/api/notificationsApi', () => ({
  notificationsApi: {
    list: vi.fn(),
    markRead: vi.fn(),
    markAllRead: vi.fn(),
    bulkRead: vi.fn(),
    bulkArchive: vi.fn(),
    getPreferences: vi.fn(),
    updatePreference: vi.fn(),
    deliverySettings: vi.fn(),
    saveDeliverySettings: vi.fn(),
    registerPushSubscription: vi.fn(),
  },
}));

vi.mock('@/shared/realtime/realtimeClient', () => ({
  realtimeClient: {
    connect: vi.fn().mockResolvedValue(undefined),
    disconnect: vi.fn(),
    subscribe: vi.fn(() => vi.fn()),
    onStatusChange: vi.fn(() => vi.fn()),
  },
}));

function startWorkspaceSession(): void {
  coreAdminSession.set({
    accessToken: 'workspace-fixture-access',
    refreshToken: 'workspace-fixture-refresh',
    accessExpiresAt: '2099-01-01T00:00:00Z',
    sessionExpiresAt: '2099-01-01T00:00:00Z',
    sessionId: 's-1',
  });
  vi.mocked(workspaceApi.getContext).mockResolvedValue({
    organizations: [{ id: 'org-1', name: 'Workspace fixture' }],
    availableModules: [],
  });
}

function createWorkspaceRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: workspaceDestinations.map(({ routeName }, index) => ({
      name: routeName,
      path: index === 0 ? '/' : `/${routeName}`,
      component: {},
    })),
  });
}

async function restoreFromMenu(wrapper: VueWrapper): Promise<void> {
  const row = wrapper.get('[data-testid="trash-item"]');
  expect(row.findAll('[data-context-trigger]')).toHaveLength(1);
  await row.get('[data-context-trigger]').trigger('click');
  await flushPromises();
  const restore = document.body.querySelector<HTMLElement>(
    '[role="menuitem"][data-menu-id="restore"]',
  );
  expect(restore).not.toBeNull();
  restore?.click();
  await flushPromises();
}

describe('Workspace views and components', () => {
  let pinia = createPinia();

  beforeEach(() => {
    pinia = createPinia();
    setActivePinia(pinia);
    vi.clearAllMocks();
    vi.spyOn(commercialAccount, 'me').mockRejectedValue(
      new ApiError(
        401,
        'authentication_required',
        'No Commercial session in the workspace fixture',
      ),
    );
  });

  afterEach(() => {
    if (coreAdminSession.accessToken()) coreAdminSession.clear();
    vi.mocked(commercialAccount.me).mockRestore();
  });

  it('preserves the player within one organization and stops it when the scope clears', async () => {
    const reset = vi.spyOn(mediaController, 'reset');
    const operations = useOperationsCenter();
    const router = createWorkspaceRouter();
    await router.push('/');
    const wrapper = mount(WorkspaceShellOverlays, {
      global: { plugins: [pinia, i18n, router] },
    });
    try {
      operations.setOrganizationId('school');
      await router.push('/drive');
      operations.setOrganizationId('school');
      expect(reset).not.toHaveBeenCalled();
      operations.setOrganizationId(null);
      expect(reset).toHaveBeenCalledTimes(1);
      operations.setOrganizationId('other');
      operations.setOrganizationId('school');
      expect(reset).toHaveBeenCalledTimes(2);
    } finally {
      wrapper.unmount();
      reset.mockRestore();
    }
  });

  it('reloads localized trash details and discards a late page from the previous language', async () => {
    startWorkspaceSession();
    const previous = i18n.global.locale.value;
    i18n.global.locale.value = 'en';
    const page = (subtitle: string) => ({
      total: 1,
      items: [
        {
          id: 'trash-1',
          entityType: 'activity.definition',
          entityId: 'item-1',
          category: 'activities',
          title: 'After-school practice',
          subtitle,
          deletedAt: '2026-11-25T10:00:00Z',
          expiresAt: '2099-12-25T10:00:00Z',
        },
      ],
    });
    let finish!: (value: ReturnType<typeof page>) => void;
    const pending = new Promise<ReturnType<typeof page>>((resolve) => {
      finish = resolve;
    });
    const load = vi.mocked(workspaceApi.listTrash);
    load.mockReturnValueOnce(pending).mockResolvedValueOnce(page('Печать · Опубликовано'));
    const router = createWorkspaceRouter();
    await router.push('/');
    const wrapper = mount(TrashView, { global: { plugins: [pinia, i18n, router] } });
    try {
      await flushPromises();
      expect(load).toHaveBeenCalledTimes(1);
      const [query, signal] = load.mock.calls[0]!;
      i18n.global.locale.value = 'ru';
      await flushPromises();
      expect(signal?.aborted).toBe(true);
      expect(load).toHaveBeenCalledTimes(2);
      expect(load.mock.calls[1]![0]).toEqual(query);
      finish(page('Typing · Published'));
      await flushPromises();
      const row = wrapper.get('[data-testid="trash-item"]').text();
      expect(row).toContain('After-school practice');
      expect(row).toContain('Печать · Опубликовано');
      expect(row).not.toContain('Typing · Published');
    } finally {
      wrapper.unmount();
      load.mockReset();
      i18n.global.locale.value = previous;
    }
  });

  it('TrashView handles 409 restore_conflict and retries with renameOnConflict', async () => {
    startWorkspaceSession();
    vi.mocked(workspaceApi.listTrash).mockResolvedValueOnce({
      total: 1,
      items: [
        {
          id: 'trash-1',
          entityType: 'file',
          entityId: 'file-1',
          category: 'files',
          title: 'syllabus.pdf',
          subtitle: 'syllabus.pdf',
          deletedAt: '2026-11-25T10:00:00Z',
          expiresAt: '2099-12-25T10:00:00Z',
        },
      ],
    });
    vi.mocked(workspaceApi.restoreTrashItem)
      .mockRejectedValueOnce(
        new ApiError(409, 'restore_conflict', 'File already exists', null, {
          error: 'restore_conflict',
          message: 'File already exists',
          conflictField: 'name',
          existingId: 'file-existing',
          suggestedName: 'syllabus (restored).pdf',
        }),
      )
      .mockResolvedValueOnce({
        restored: true,
        item: {
          id: 'trash-1',
          entityType: 'file',
          entityId: 'file-1',
          category: 'files',
          title: 'syllabus (restored).pdf',
          deletedAt: '2026-11-25T10:00:00Z',
        },
      });

    const router = createAppRouter(createMemoryHistory());
    const wrapper = mount(TrashView, {
      global: { plugins: [pinia, i18n, router] },
      attachTo: document.body,
    });
    await flushPromises();

    expect(
      wrapper
        .get('[data-testid="trash-item"]')
        .text()
        .match(/syllabus\.pdf/g),
    ).toHaveLength(1);
    const row = wrapper.get('[data-testid="trash-item"]');
    expect(row.get('time').attributes('datetime')).toBe('2099-12-25T10:00:00Z');
    expect(row.get('.app-badge').text()).toBe(i18n.global.t('workspace.cat_files'));
    await restoreFromMenu(wrapper);

    const dialog = document.body.querySelector('[role="dialog"]')!;
    const suggested = 'syllabus (restored).pdf';
    expect(dialog.textContent).toContain(
      i18n.global.t('workspace.trashConflictDesc', { suggested }),
    );
    expect(dialog.textContent?.split(suggested)).toHaveLength(2);
    const confirmBtn = Array.from(dialog.querySelectorAll('button')).find(
      (b) => b.textContent?.trim() === i18n.global.t('workspace.trashRestore'),
    );
    expect(confirmBtn).toBeTruthy();
    confirmBtn?.click();
    await flushPromises();

    expect(workspaceApi.restoreTrashItem).toHaveBeenLastCalledWith('trash-1', {
      renameOnConflict: true,
      organizationId: 'org-1',
    });
    wrapper.unmount();
  });

  it('localizes a restore conflict without exposing server details when no name is suggested', async () => {
    startWorkspaceSession();
    vi.mocked(workspaceApi.listTrash).mockResolvedValueOnce({
      total: 1,
      items: [
        {
          id: 'item',
          entityType: 'file',
          entityId: 'file',
          category: 'files',
          title: 'Customer name.txt',
          deletedAt: '2026-11-25T10:00:00Z',
        },
      ],
    });
    vi.mocked(workspaceApi.restoreTrashItem).mockRejectedValueOnce(
      new ApiError(409, 'restore_conflict', 'Unexpected upstream diagnostics', null, {
        error: 'restore_conflict',
        message: 'Storage path diagnostics',
      }),
    );
    const wrapper = mount(TrashView, {
      global: { plugins: [pinia, i18n, createWorkspaceRouter()] },
      attachTo: document.body,
    });
    try {
      await flushPromises();
      expect(wrapper.text()).toContain('Customer name.txt');
      await restoreFromMenu(wrapper);
      expect(document.body.textContent).toContain(
        i18n.global.t('workspace.trashConflictWithoutSuggestion'),
      );
      expect(document.body.textContent).not.toContain('diagnostics');
    } finally {
      wrapper.unmount();
    }
  });

  it('separates organization emptying from personal trash and refreshes the remaining items', async () => {
    startWorkspaceSession();
    vi.mocked(workspaceApi.getContext).mockResolvedValue({
      organizations: [{ id: 'org-1', name: 'First organization' }],
      availableModules: [],
    });
    vi.mocked(workspaceApi.listOperations).mockResolvedValue({
      items: [],
      activeCount: 0,
      total: 0,
    });
    const item = {
      id: 'mine',
      entityType: 'file',
      entityId: 'personal',
      category: 'files',
      title: 'Personal folder',
      deletedAt: '2026-11-25T10:00:00Z',
    };
    vi.mocked(workspaceApi.listTrash)
      .mockResolvedValueOnce({
        items: [item, { ...item, id: 'shared', title: 'Shared folder' }],
        total: 2,
        canEmptyOrganizationTrash: true,
      })
      .mockResolvedValue({ items: [item], total: 1, canEmptyOrganizationTrash: false });
    vi.mocked(workspaceApi.emptyOrganizationTrash).mockResolvedValue({ purgedCount: 1 });
    const wrapper = mount(TrashView, {
      global: { plugins: [pinia, i18n, createWorkspaceRouter()] },
    });
    try {
      await flushPromises();
      await wrapper.get('[data-testid="trash-empty-organization-btn"]').trigger('click');
      expect(workspaceApi.emptyOrganizationTrash).not.toHaveBeenCalled();
      expect(document.body.textContent).toContain(
        i18n.global.t('workspace.trashOrganizationConfirmDesc'),
      );
      const confirm = document.body.querySelector<HTMLButtonElement>(
        '.app-dialog:not([inert]) .confirm__actions > button:last-child',
      );
      expect(confirm).not.toBeNull();
      confirm?.click();
      confirm?.click();
      await flushPromises();
      expect(workspaceApi.emptyOrganizationTrash).toHaveBeenCalledExactlyOnceWith('org-1');
      expect(workspaceApi.emptyTrash).not.toHaveBeenCalled();
      expect(wrapper.text()).toContain('Personal folder');
      expect(wrapper.text()).not.toContain('Shared folder');
      expect(wrapper.find('[data-testid="trash-empty-organization-btn"]').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps the new organization’s trash when an earlier empty operation completes', async () => {
    startWorkspaceSession();
    vi.mocked(workspaceApi.getContext).mockResolvedValue({
      organizations: [
        { id: 'org-1', name: 'First organization' },
        { id: 'org-2', name: 'Second organization' },
      ],
      availableModules: [],
    });
    vi.mocked(workspaceApi.listOperations).mockResolvedValue({
      items: [],
      activeCount: 0,
      total: 0,
    });
    vi.mocked(workspaceApi.listTrash).mockImplementation(async ({ organizationId } = {}) => ({
      total: 1,
      items: [
        {
          id: `trash-${organizationId}`,
          entityType: 'file',
          entityId: `file-${organizationId}`,
          category: 'files',
          title: organizationId === 'org-2' ? 'Second folder' : 'First folder',
          deletedAt: '2026-11-25T10:00:00Z',
        },
      ],
    }));
    let finish!: (result: { purgedCount: number }) => void;
    vi.mocked(workspaceApi.emptyTrash).mockReturnValueOnce(
      new Promise((resolve) => {
        finish = resolve;
      }),
    );
    const router = createWorkspaceRouter();
    const wrapper = mount(TrashView, { global: { plugins: [pinia, i18n, router] } });
    try {
      await flushPromises();
      expect(wrapper.text()).toContain('First folder');
      await wrapper.get('[data-testid="trash-empty-btn"]').trigger('click');
      const confirm = document.body.querySelector<HTMLButtonElement>(
        '.app-dialog:not([inert]) .confirm__actions > button:last-child',
      );
      expect(confirm).not.toBeNull();
      confirm?.click();
      confirm?.click();
      expect(workspaceApi.emptyTrash).toHaveBeenCalledOnce();
      expect(workspaceApi.emptyTrash).toHaveBeenCalledWith('org-1');

      useOperationsCenter().setOrganizationId('org-2');
      await flushPromises();
      expect(wrapper.text()).toContain('Second folder');
      finish({ purgedCount: 1 });
      await flushPromises();
      expect(wrapper.text()).toContain('Second folder');
      expect(wrapper.findAll('[data-testid="trash-item"]')).toHaveLength(1);
      expect(wrapper.get('[data-testid="trash-empty-btn"]').attributes('disabled')).toBeUndefined();
    } finally {
      wrapper.unmount();
    }
  });

  it('uses the shared table to page Trash and honors the server cursor for filtered rows', async () => {
    startWorkspaceSession();
    vi.mocked(workspaceApi.listTrash).mockImplementation(async ({ category, offset } = {}) => ({
      total: 75,
      offset: offset ?? 0,
      hasMore: category === 'all' && offset === 0,
      items: [
        {
          id: 'trash-test',
          entityType: 'storage.file',
          entityId: 'file-1',
          category: 'files',
          title: `File at offset ${offset}`,
          deletedAt: '2026-11-25T10:00:00Z',
        },
      ],
    }));
    const router = createWorkspaceRouter();
    const wrapper = mount(TrashView, { global: { plugins: [pinia, i18n, router] } });

    try {
      await flushPromises();
      const table = wrapper.getComponent(AppDataTable);
      expect(table.text()).toContain('File at offset 0');
      table.vm.$emit('update:offset', 25);
      await flushPromises();
      expect(table.text()).toContain('File at offset 25');

      const filter = table
        .findAllComponents(AppDropdown)
        .find(
          (field) =>
            (field.props() as { label?: string }).label ===
            i18n.global.t('workspace.trashCategory'),
        );
      expect(filter).toBeDefined();
      filter?.vm.$emit('update:modelValue', 'files');
      await flushPromises();
      expect(workspaceApi.listTrash).toHaveBeenLastCalledWith(
        {
          category: 'files',
          limit: 25,
          offset: 0,
          organizationId: 'org-1',
        },
        expect.any(AbortSignal),
      );
      expect(table.props()).toMatchObject({
        pagination: { offset: 0, total: null, hasMore: false },
      });
    } finally {
      wrapper.unmount();
    }
  });

  async function openGroupedSearch(educationEnabled: boolean) {
    startWorkspaceSession();
    vi.mocked(workspaceApi.search).mockResolvedValue({
      query: 'algebra',
      category: 'all',
      total: 4,
      facets: { lessons: 3, groups: 1 },
      items: [
        {
          id: 'sr-1',
          entityType: 'lesson',
          entityId: 'les-1',
          category: 'lessons',
          title: 'Algebra Basics',
          snippet: 'Linear algebra introduction',
          route: '/lessons/les-1',
        },
        {
          id: 'sr-2',
          entityType: 'group',
          entityId: 'g-1',
          category: 'groups',
          title: 'Algebra Group',
          route: '/groups/g-1',
        },
        {
          id: 'sr-unavailable',
          entityType: 'lesson',
          entityId: 'les-unavailable',
          category: 'lessons',
          title: 'Algebra (unavailable)',
          route: '',
        },
        {
          id: 'sr-3',
          entityType: 'lesson',
          entityId: 'les-2',
          category: 'lessons',
          title: 'Algebra Practice',
          route: '/lessons/les-2',
        },
      ],
    });

    const auth = useAdminAuthStore();
    auth.status = 'authenticated';
    auth.identity = {
      account: { id: 'acc-1', personId: 'p-1' },
      roles: ['core.superadmin'],
      permissions: [],
      locale: 'en-US',
      timezone: 'UTC',
      sessionId: 's-1',
    };

    const router = createAppRouter(createMemoryHistory(), educationEnabled ? educationRoutes : []);
    await router.push('/search?q=algebra');
    const wrapper = mount(GlobalSearchView, {
      global: { plugins: [pinia, i18n, router] },
    });
    await flushPromises();

    const results = wrapper.findAll('[data-testid="search-result-item"]');
    return { router, wrapper, results };
  }

  it('keeps search results for an absent module out of keyboard and link navigation', async () => {
    const { router, wrapper, results } = await openGroupedSearch(false);
    try {
      expect(results).toHaveLength(4);
      for (const result of results) {
        expect(result.attributes('href')).toBeUndefined();
        expect(result.attributes('aria-disabled')).toBe('true');
      }
      const navigate = vi.spyOn(router, 'push');
      const input = wrapper.get('[data-testid="global-search-input"]');
      await input.trigger('keydown', { key: 'ArrowDown' });
      expect(input.attributes('aria-activedescendant')).toBeUndefined();
      await input.trigger('keydown', { key: 'Enter' });
      await flushPromises();
      expect(workspaceApi.search).toHaveBeenCalledTimes(2);
      expect(navigate).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });

  it('GlobalSearchView highlights and navigates available results in grouped display order', async () => {
    const { router, wrapper, results } = await openGroupedSearch(true);
    expect(results.map((result) => result.attributes('href'))).toEqual([
      '/lessons/les-1',
      undefined,
      '/lessons/les-2',
      '/groups/g-1',
    ]);
    expect(wrapper.find('mark').text().toLowerCase()).toBe('algebra');
    const input = wrapper.get<HTMLInputElement>('[data-testid="global-search-input"]');
    await input.setValue('  algebra ');
    expect(wrapper.findAll('[data-testid="search-result-item"]')).toHaveLength(4);
    expect(workspaceApi.search).toHaveBeenCalledTimes(1);
    expect(input.attributes('aria-activedescendant')).toBe(results[0]?.attributes('id'));
    expect(results[1]?.attributes('aria-disabled')).toBe('true');
    await results[1]?.trigger('mouseenter');
    expect(input.attributes('aria-activedescendant')).toBe(results[0]?.attributes('id'));
    const modified = new KeyboardEvent('keydown', {
      key: 'ArrowDown',
      shiftKey: true,
      bubbles: true,
      cancelable: true,
    });
    input.element.dispatchEvent(modified);
    expect(modified.defaultPrevented).toBe(false);
    expect(input.attributes('aria-activedescendant')).toBe(results[0]?.attributes('id'));
    await input.trigger('keydown', { key: 'ArrowDown' });
    expect(input.attributes('aria-activedescendant')).toBe(results[2]?.attributes('id'));
    const navigate = vi.spyOn(router, 'push').mockResolvedValue(undefined);
    await input.trigger('keydown', { key: 'Enter' });
    expect(navigate).toHaveBeenCalledExactlyOnceWith('/lessons/les-2');
    expect(workspaceApi.search).toHaveBeenCalledWith(
      expect.objectContaining({ q: 'algebra', organizationId: 'org-1' }),
      expect.any(AbortSignal),
    );
    wrapper.unmount();
  });

  it('UndoToastHost shows countdown and surfaces 409 undo_window_expired error', async () => {
    vi.mocked(workspaceApi.undoOperation).mockRejectedValueOnce(
      new ApiError(409, 'undo_window_expired', 'Undo window expired'),
    );
    vi.mocked(workspaceApi.listOperations).mockResolvedValueOnce({
      items: [],
      activeCount: 0,
      total: 0,
    });

    const ops = useOperationsCenter();
    ops.upsertOperation({
      id: 'op-1',
      actionCode: 'trash.move',
      title: 'Moved document to trash',
      status: 'undoable',
      canUndo: true,
      undoDeadline: new Date(Date.now() + 9000).toISOString(),
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString(),
    });

    const wrapper = mount(
      {
        components: { AppToast, UndoToastHost },
        template: '<AppToast><UndoToastHost /></AppToast>',
      },
      {
        global: { plugins: [pinia, i18n] },
      },
    );
    try {
      await flushPromises();

      const host = document.body.querySelector('.app-toast-host');
      const actionBtn = host?.querySelector<HTMLButtonElement>('[data-testid="undo-toast-action"]');
      expect(actionBtn).toBeTruthy();
      actionBtn?.click();
      await flushPromises();

      expect(host?.querySelector('[data-testid="undo-toast-error"]')?.textContent).toContain(
        'Undo window expired',
      );
      expect(host?.querySelector('.app-toast--error')?.textContent).toContain(
        'Undo window expired',
      );
    } finally {
      wrapper.unmount();
      clearToasts();
    }
  });

  it('CommandPalette opens via Ctrl+K and asks confirmation for dangerous commands', async () => {
    startWorkspaceSession();
    const operations = useOperationsCenter();
    operations.availableModules = ['workspace'];
    operations.setOrganizationId('org-1');

    const auth = useAdminAuthStore();
    auth.status = 'authenticated';
    auth.identity = {
      account: { id: 'acc-1', personId: 'p-1' },
      roles: ['core.superadmin'],
      permissions: [],
      locale: 'en-US',
      timezone: 'UTC',
      sessionId: 's-1',
    };

    const wrapper = mount(CommandPalette, {
      global: { plugins: [pinia, i18n, createWorkspaceRouter()] },
    });

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', ctrlKey: true }));
    await flushPromises();

    const dialog = document.body.querySelector('[data-testid="command-palette-dialog"]');
    expect(dialog).toBeTruthy();

    const input = dialog?.querySelector('[data-testid="command-palette-input"]');
    const options = dialog?.querySelectorAll('[role="option"]');
    const modified = new KeyboardEvent('keydown', {
      key: 'ArrowDown',
      ctrlKey: true,
      bubbles: true,
      cancelable: true,
    });
    expect(input?.getAttribute('aria-activedescendant')).toBe(options?.[0]?.id);
    input?.dispatchEvent(modified);
    expect(modified.defaultPrevented).toBe(false);
    expect(input?.getAttribute('aria-activedescendant')).toBe(options?.[0]?.id);
    input?.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
    await flushPromises();
    expect(input?.getAttribute('aria-activedescendant')).toBe(options?.[1]?.id);

    const emptyTrashOption = Array.from(
      document.body.querySelectorAll('[data-testid="command-palette-item"]'),
    ).find((el) => el.textContent?.includes('Empty my trash')) as HTMLButtonElement | undefined;
    expect(emptyTrashOption).toBeTruthy();
    expect(emptyTrashOption?.textContent).toContain('personal trash in this organization');
    emptyTrashOption?.click();
    await flushPromises();

    expect(workspaceApi.executeAction).not.toHaveBeenCalled();
    expect(document.body.textContent).toContain('Empty my trash?');
    operations.setOrganizationId('org-2');
    await flushPromises();
    expect(document.body.textContent).not.toContain('Empty my trash?');
    expect(workspaceApi.executeAction).not.toHaveBeenCalled();
    wrapper.unmount();
  });

  function recentDashboard() {
    vi.mocked(workspaceApi.getDashboard).mockImplementation(async (organizationId) => ({
      organizationId: organizationId ?? null,
      accountId: 'acc-1',
      roleContext: 'admin',
      availableModules: [],
      summary: [],
      widgets: [],
      quickActions: [],
      recentActivity: [],
    }));
    return Array.from({ length: 12 }, (_, index) => ({
      id: String(index),
      status: 'completed' as const,
      actionCode: 'media.upload',
      title: 'Upload',
      createdAt: '2026-01-01T00:00:00Z',
      updatedAt: '2026-01-01T00:00:00Z',
    }));
  }

  it('opens the operations panel, shows one live history and keeps navigation scoped', async () => {
    startWorkspaceSession();
    const operations = useOperationsCenter();
    const rows = recentDashboard();
    operations.setOrganizationId('org-1');
    operations.operations = rows.slice(0, 1);
    vi.mocked(workspaceApi.getDashboard).mockResolvedValueOnce({
      organizationId: 'org-1',
      accountId: 'acc-1',
      roleContext: 'member',
      availableModules: ['workspace'],
      widgets: [
        {
          id: 'workspace.operations',
          kind: 'list',
          title: 'Repeated',
          items: [{ id: 'aa', title: 'Duplicate' }],
        },
      ],
      quickActions: [],
      summary: { activeOperations: 1 },
      recentActivity: [
        { id: 'bb', type: 'operation', title: 'Duplicate', createdAt: '2026-01-01T00:00:00Z' },
      ],
    });
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        {
          name: 'workspace',
          path: '/workspace',
          component: WorkspaceDashboardView,
          meta: { requiresAdminAuth: true },
        },
      ],
    });
    await router.push('/workspace?workspaceOrg=org-1&panel=operations');
    const wrapper = mount(WorkspaceDashboardView, { global: { plugins: [pinia, i18n, router] } });
    try {
      await flushPromises();
      expect(operations.drawerOpen).toBe(true);
      expect(router.currentRoute.value.query).toEqual({ workspaceOrg: 'org-1' });
      expect(wrapper.text()).not.toContain('Duplicate');
      expect(wrapper.findAll('li.ws-widget__item')).toHaveLength(1);
      expect(wrapper.get('a.app-compact-link').attributes('href')).toBe(
        '/workspace?panel=operations&workspaceOrg=org-1',
      );
    } finally {
      wrapper.unmount();
    }
  });

  it('does not let an old dashboard response replace labels after a locale switch', async () => {
    startWorkspaceSession();
    const previous = i18n.global.locale.value;
    i18n.global.locale.value = 'en';
    useOperationsCenter().setOrganizationId('org-1');
    const page = (title: string, heading: string) => ({
      organizationId: 'org-1',
      accountId: 'acc-1',
      roleContext: 'member',
      availableModules: ['workspace', 'notifications'],
      summary: [],
      widgets: [
        {
          id: 'notifications.unread',
          kind: 'notifications',
          title,
          items: [{ id: 'notice-1', title: heading }],
        },
      ],
      quickActions: [],
      recentActivity: [],
    });
    let finish!: (value: ReturnType<typeof page>) => void;
    const pending = new Promise<ReturnType<typeof page>>((resolve) => {
      finish = resolve;
    });
    const load = vi.mocked(workspaceApi.getDashboard);
    load
      .mockReturnValueOnce(pending)
      .mockResolvedValueOnce(page('Новые уведомления', 'Опубликовано домашнее задание — Algebra'));
    vi.mocked(workspaceApi.getPreferences).mockResolvedValue({ preferences: {}, items: [] });
    const wrapper = mount(WorkspaceDashboardView, {
      global: { plugins: [pinia, i18n, createWorkspaceRouter()] },
    });
    try {
      await flushPromises();
      expect(load).toHaveBeenCalledTimes(1);
      const [organization, signal] = load.mock.calls[0]!;
      i18n.global.locale.value = 'ru';
      await flushPromises();
      expect(signal).toBeInstanceOf(AbortSignal);
      expect((signal as AbortSignal).aborted).toBe(true);
      expect(load).toHaveBeenCalledTimes(2);
      expect(load.mock.calls[1]![0]).toBe(organization);
      finish(page('Recent notifications', 'Homework published — Algebra'));
      await flushPromises();
      expect(wrapper.text()).toContain('Новые уведомления');
      expect(wrapper.text()).toContain('Опубликовано домашнее задание — Algebra');
      expect(wrapper.text()).not.toContain('Homework published');
    } finally {
      wrapper.unmount();
      i18n.global.locale.value = previous;
    }
  });

  it('shows populated dashboard blocks in the saved order and saves visibility changes', async () => {
    startWorkspaceSession();
    vi.mocked(workspaceApi.getDashboard).mockResolvedValue({
      organizationId: 'org-1',
      accountId: 'acc-1',
      roleContext: 'admin',
      availableModules: [],
      summary: [{ key: 'zero', label: 'Zero counter', value: 0 }],
      quickActions: [],
      recentActivity: [],
      widgets: [
        {
          id: 'first',
          kind: 'list',
          title: 'First fixture block',
          items: [{ id: 'a', title: 'First item' }],
        },
        { id: 'empty', kind: 'list', title: 'Empty fixture block', items: [] },
        {
          id: 'second',
          kind: 'list',
          title: 'Second fixture block',
          items: [{ id: 'b', title: 'Second item' }],
        },
      ],
    });
    const order = ['second', 'first'];
    vi.mocked(workspaceApi.getPreferences).mockResolvedValue({
      preferences: {},
      items: [
        {
          key: 'dashboard.layout',
          value: { order, hidden: [] },
          organizationId: null,
          updatedAt: '2026-12-14T00:00:00Z',
        },
      ],
    });
    vi.mocked(workspaceApi.updatePreferences).mockResolvedValue({ preferences: {}, items: [] });
    const wrapper = mount(WorkspaceDashboardView, {
      global: { plugins: [pinia, i18n, createWorkspaceRouter()] },
      attachTo: document.body,
    });
    try {
      await flushPromises();
      expect(wrapper.findAll('.ws-widget h2').map((heading) => heading.text())).toEqual([
        'Second fixture block',
        'First fixture block',
      ]);
      expect(wrapper.text()).not.toContain('Empty fixture block');
      expect(wrapper.text()).not.toContain('Zero counter');
      const customize = wrapper
        .findAll('button')
        .find((button) => button.text() === i18n.global.t('workspace.dashboardLayout'));
      expect(customize).toBeDefined();
      await customize?.trigger('click');
      const checkbox = document.body.querySelector<HTMLInputElement>(
        '[role="dialog"] input[type="checkbox"]',
      );
      expect(checkbox?.checked).toBe(true);
      checkbox?.click();
      await flushPromises();
      expect(wrapper.findAll('.ws-widget h2').map((heading) => heading.text())).toEqual([
        'First fixture block',
      ]);
      expect(workspaceApi.updatePreferences).toHaveBeenCalledWith(
        { key: 'dashboard.layout', value: { order, hidden: ['second'] }, scope: 'global' },
        null,
        expect.any(AbortSignal),
      );
    } finally {
      wrapper.unmount();
    }
  });

  it('uses the organization preference for recent operations and ignores a write after sign-out', async () => {
    startWorkspaceSession();
    const key = 'dashboard.recentOperations.limit';
    const rows = recentDashboard();
    vi.mocked(workspaceApi.getPreferences).mockResolvedValue({
      preferences: { [key]: 10 },
      items: [],
    });
    let finish!: () => void;
    vi.mocked(workspaceApi.updatePreferences)
      .mockResolvedValueOnce({ preferences: { [key]: 20 }, items: [] })
      .mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            finish = () => resolve({ preferences: { [key]: 5 }, items: [] });
          }),
      );
    const center = useOperationsCenter();
    const wrapper = mount(WorkspaceDashboardView, {
      global: { plugins: [pinia, i18n, createWorkspaceRouter()] },
    });
    try {
      await flushPromises();
      expect(workspaceApi.getPreferences).not.toHaveBeenCalled();
      center.operations = rows;
      await flushPromises();
      expect(workspaceApi.getPreferences).toHaveBeenCalledExactlyOnceWith(
        'org-1',
        expect.any(AbortSignal),
      );
      const signal = vi.mocked(workspaceApi.getPreferences).mock.calls[0]![1]!;
      expect(wrapper.findAll('li.ws-widget__item')).toHaveLength(10);
      const dropdown = wrapper.getComponent(AppDropdown);
      dropdown.vm.$emit('update:modelValue', '20');
      dropdown.vm.$emit('update:modelValue', '5');
      await flushPromises();
      expect(workspaceApi.updatePreferences).toHaveBeenCalledExactlyOnceWith(
        { key, value: 20, scope: 'organization' },
        'org-1',
      );
      expect(wrapper.findAll('li.ws-widget__item')).toHaveLength(12);
      expect(workspaceApi.getPreferences).toHaveBeenCalledTimes(1);
      expect(workspaceApi.listOperations).not.toHaveBeenCalled();

      dropdown.vm.$emit('update:modelValue', '5');
      coreAdminSession.clear();
      await flushPromises();
      expect(signal.aborted).toBe(true);
      expect(wrapper.findComponent(AppDropdown).exists()).toBe(false);
      startWorkspaceSession();
      await flushPromises();
      center.operations = rows;
      await flushPromises();
      finish();
      await flushPromises();
      expect(wrapper.findAll('li.ws-widget__item')).toHaveLength(10);
    } finally {
      wrapper.unmount();
    }
  });

  it('drops previous organization preferences and blocks edits after a denied read', async () => {
    startWorkspaceSession();
    const auth = useAdminAuthStore();
    auth.status = 'authenticated';
    auth.identity = {
      account: { id: 'acc-1', personId: 'p-1' },
      roles: [],
      permissions: ['workspace.use'],
      locale: 'en',
      timezone: 'UTC',
      sessionId: 's-1',
    };
    const rows = recentDashboard();
    vi.mocked(workspaceApi.getContext).mockResolvedValue({
      organizations: [
        { id: 'org-1', name: 'First' },
        { id: 'org-2', name: 'Second' },
      ],
      availableModules: ['workspace'],
    });
    vi.mocked(workspaceApi.listOperations).mockResolvedValue({
      items: rows,
      activeCount: 0,
      total: rows.length,
    });
    let finish!: () => void;
    vi.mocked(workspaceApi.getPreferences)
      .mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            finish = () =>
              resolve({ preferences: { 'dashboard.recentOperations.limit': 10 }, items: [] });
          }),
      )
      .mockRejectedValueOnce(new ApiError(403, 'auth.permission_denied', 'Permission denied'));
    const center = useOperationsCenter();
    const wrapper = mount(WorkspaceDashboardView, {
      global: { plugins: [pinia, i18n, createWorkspaceRouter()] },
    });
    try {
      await flushPromises();
      center.operations = rows;
      await flushPromises();
      const signal = vi.mocked(workspaceApi.getPreferences).mock.calls[0]![1]!;
      center.setOrganizationId('org-2');
      await flushPromises();
      expect(signal.aborted).toBe(true);
      expect(workspaceApi.getPreferences).toHaveBeenLastCalledWith(
        'org-2',
        expect.any(AbortSignal),
      );
      finish();
      await flushPromises();
      expect(wrapper.findAll('li.ws-widget__item')).toHaveLength(5);
      expect(wrapper.find('#workspace-recent-limit').exists()).toBe(false);
      const retry = wrapper.find(
        `.ws-widget__controls [aria-label="${i18n.global.t('common.retry')}"]`,
      );
      expect(retry.exists()).toBe(true);
      expect(workspaceApi.updatePreferences).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
      clearToasts();
    }
  });

  it('dashboard confirms a server-requested action in its original organization and surfaces a denial', async () => {
    startWorkspaceSession();
    vi.mocked(workspaceApi.getDashboard).mockResolvedValue({
      organizationId: 'org-1',
      accountId: 'acc-1',
      roleContext: 'admin',
      availableModules: [],
      summary: [],
      widgets: [],
      quickActions: [{ id: 'sync', title: 'Refresh registry', actionCode: 'registry.refresh' }],
      recentActivity: [],
    });
    vi.mocked(workspaceApi.executeAction)
      .mockRejectedValueOnce(new ApiError(422, 'confirmation_required', 'Confirmation required'))
      .mockRejectedValueOnce(new ApiError(403, 'auth.permission_denied', 'Permission denied'));
    const warn = vi.spyOn(console, 'warn');

    const wrapper = mount(
      {
        components: { WorkspaceDashboardView, AppToast },
        template: '<WorkspaceDashboardView /><AppToast />',
      },
      { global: { plugins: [pinia, i18n, createWorkspaceRouter()] } },
    );

    try {
      await flushPromises();
      const fetchCount = vi.mocked(workspaceApi.getDashboard).mock.calls.length;
      const action = wrapper
        .findAll('button')
        .find((button) => button.text() === 'Refresh registry');
      expect(action).toBeDefined();
      expect(warn.mock.calls.some(([message]) => String(message).includes('workspace.'))).toBe(
        false,
      );
      await action?.trigger('click');
      await flushPromises();
      expect(workspaceApi.executeAction).toHaveBeenCalledExactlyOnceWith({
        actionCode: 'registry.refresh',
        organizationId: 'org-1',
        confirmed: false,
      });

      const dialog = document.body.querySelector('[role="dialog"]');
      const confirm = [...(dialog?.querySelectorAll('button') ?? [])].find(
        (button) => button.textContent?.trim() === 'Confirm',
      );
      expect(confirm).toBeDefined();
      confirm?.click();
      confirm?.click();
      await flushPromises();
      expect(workspaceApi.executeAction).toHaveBeenCalledTimes(2);
      expect(workspaceApi.executeAction).toHaveBeenLastCalledWith({
        actionCode: 'registry.refresh',
        organizationId: 'org-1',
        confirmed: true,
      });
      expect(document.body.querySelector('.app-toast--error')?.textContent).toContain(
        'You do not have permission for this section.',
      );
      expect(vi.mocked(workspaceApi.getDashboard).mock.calls).toHaveLength(fetchCount);

      let rejectRequest!: (error: ApiError) => void;
      vi.mocked(workspaceApi.executeAction).mockImplementationOnce(
        () =>
          new Promise((_, reject) => {
            rejectRequest = reject;
          }),
      );
      await action?.trigger('click');
      useOperationsCenter().setOrganizationId('org-2');
      rejectRequest(new ApiError(422, 'confirmation_required', 'Confirmation required'));
      await flushPromises();
      expect(document.body.querySelector('[role="dialog"]:not([inert])')).toBeNull();
      expect(workspaceApi.executeAction).toHaveBeenCalledTimes(3);
    } finally {
      wrapper.unmount();
      clearToasts();
      warn.mockRestore();
    }
  });

  it.each([true, false])(
    'distinguishes media notices in the inbox and preview (preview=%s)',
    async (preview) => {
      const item = {
        id: 'n-1',
        category: 'media',
        kind: 'media_processing_completed',
        title: 'Media processing completed',
        body: '',
        roomId: null,
        messageId: null,
        resourceType: 'media.asset',
        resourceId: 'asset-1',
        resourcePath: '/drive',
        resourceAvailable: true,
        parentStudentId: null,
        priority: 'normal' as const,
        payload: {},
        createdAt: '2026-11-25T10:00:00Z',
        readAt: null,
        fileName: '<photo>.jpg',
      };
      vi.mocked(notificationsApi.list).mockResolvedValueOnce({
        unreadCount: 5,
        hasMore: false,
        offset: 0,
        items: [
          item,
          { ...item, id: 'n-2', kind: 'media_processing_failed', fileName: 'Запись.webm' },
          { ...item, id: 'n-3', resourceAvailable: false, fileName: 'deleted.png' },
          { ...item, id: 'n-4', parentStudentId: 'child', fileName: 'private.png' },
          {
            ...item,
            id: 'n-5',
            fileName: undefined,
            groupKey: 'other-media',
            archivedAt: '2026-11-25T10:02:00Z',
            readAt: '2026-11-25T10:01:00Z',
          },
        ],
      });
      const router = createAppRouter(createMemoryHistory());
      const wrapper = mount(NotificationsCenterView, {
        props: { organizationId: 'org-1', personId: 'person-1', preview },
        global: { plugins: [pinia, i18n, router] },
      });
      try {
        await flushPromises();
        const rows = wrapper.findAll('[data-testid="notif-item"]');
        expect(rows).toHaveLength(5);
        const first = wrapper.get('[data-testid="notif-item"]');
        expect(first.text()).toContain('File processed');
        expect(rows[4]!.text()).toContain(i18n.global.t('workspace.notificationsArchived'));
        expect(first.text()).not.toContain(i18n.global.t('workspace.notificationsArchived'));
        expect(first.find('photo').exists()).toBe(false);
        expect(wrapper.findAll('bdi').map((label) => label.text())).toEqual([
          '<photo>.jpg',
          'Запись.webm',
        ]);
        expect(wrapper.html()).not.toMatch(/private\.png|deleted\.png/);
        if (!preview) {
          const table = wrapper.get('table[aria-label="Notification history"]');
          expect(table.findAll('tbody [data-row-key]')).toHaveLength(5);
          expect(table.find('input[data-table-selection]').exists()).toBe(false);
          await wrapper.get('button[aria-label="Select"]').trigger('click');
          expect(first.get('label').text()).toContain('<photo>.jpg');
          expect(rows[4]!.get('label').text()).toContain(
            i18n.global.t('workspace.notificationsArchived'),
          );
          const calls = vi.mocked(notificationsApi.list).mock.calls.length;
          const actions = () =>
            wrapper
              .getComponent(AppTableToolbar)
              .props('selection')
              ?.options.map((option) => option.value);
          const archived = rows[4]!.get('input[data-table-selection]');
          await archived.setValue(true);
          expect(actions()).toEqual(['restore']);
          await first.get('input[data-table-selection]').setValue(true);
          expect(actions()).toEqual(['read', 'restore', 'archive']);
          await archived.setValue(false);
          expect(actions()).toEqual(['read', 'archive']);
          await wrapper.get('button[aria-label="More table controls"]').trigger('click');
          await wrapper.get('[data-testid="notif-grouped-toggle"]').setValue(true);
          await flushPromises();
          expect(notificationsApi.list).toHaveBeenCalledTimes(calls);
          expect(table.get('th[scope="rowgroup"]').text()).toContain('5');
          expect(
            wrapper.get<HTMLInputElement>('tbody input[data-table-selection]').element.checked,
          ).toBe(true);
          expect(wrapper.findAll('bdi')).toHaveLength(2);
        }
      } finally {
        wrapper.unmount();
      }
    },
  );

  it.each([
    ['en', 'Achievement unlocked'],
    ['ru', 'Получено достижение'],
  ] as const)('translates activity notices with Education disabled (%s)', async (locale, label) => {
    const previous = i18n.global.locale.value;
    i18n.global.locale.value = locale;
    vi.mocked(notificationsApi.list).mockResolvedValueOnce({
      unreadCount: 1,
      hasMore: false,
      offset: 0,
      items: [
        {
          id: 'achievement',
          category: 'activity',
          kind: 'achievement_unlocked',
          title: 'Raw title',
          body: '',
          roomId: null,
          messageId: null,
          resourceType: null,
          resourceId: null,
          resourcePath: null,
          resourceAvailable: false,
          parentStudentId: null,
          priority: 'normal',
          payload: {},
          createdAt: '2026-11-25T10:00:00Z',
          readAt: null,
        },
      ],
    });
    const router = createAppRouter(createMemoryHistory(), []);
    const wrapper = mount(NotificationsCenterView, {
      props: { organizationId: 'org-1', personId: 'person-1', preview: true },
      global: { plugins: [pinia, i18n, router] },
    });
    try {
      await flushPromises();
      expect(router.hasRoute('education-contexts')).toBe(false);
      expect(wrapper.get('[data-testid="notif-item"]').text()).toContain(label);
      expect(wrapper.text()).not.toContain('education.');
    } finally {
      wrapper.unmount();
      i18n.global.locale.value = previous;
    }
  });

  it('NotificationsCenterView shows unavailable badge, bulk actions, and honest push status', async () => {
    vi.mocked(notificationsApi.list).mockResolvedValueOnce({
      unreadCount: 1,
      hasMore: false,
      offset: 0,
      pushStatus: {
        configured: false,
        status: 'not_configured',
        reason: 'VAPID keys missing',
      },
      items: [
        {
          id: 'n-1',
          category: 'homework',
          kind: 'homework_deleted',
          title: 'Deleted assignment',
          body: 'This target was moved to trash',
          roomId: null,
          messageId: null,
          resourceType: 'homework',
          resourceId: 'hw-1',
          resourcePath: '/homework/hw-1',
          resourceAvailable: false,
          parentStudentId: null,
          priority: 'normal',
          payload: {},
          createdAt: '2026-11-25T10:00:00Z',
          readAt: null,
        },
      ],
    });
    vi.mocked(notificationsApi.bulkRead).mockResolvedValueOnce({
      updatedCount: 1,
      unreadCount: 0,
      ids: ['n-1'],
    });

    const router = createAppRouter(createMemoryHistory());
    const wrapper = mount(NotificationsCenterView, {
      props: { organizationId: 'org-1', personId: 'person-1' },
      global: { plugins: [pinia, i18n, router] },
      attachTo: document.body,
    });
    await flushPromises();

    expect(wrapper.find('[data-testid="push-status-panel"]').text()).toContain('Not configured');
    expect(wrapper.find('[data-testid="notif-unavailable-badge"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="notif-open-target"]').attributes('disabled')).toBeDefined();

    await wrapper.get('button[aria-label="Select"]').trigger('click');
    await wrapper.get('tbody input[data-table-selection]').setValue(true);
    await wrapper.get('button[data-dropdown-trigger]').trigger('click');
    const read = Array.from(document.querySelectorAll<HTMLElement>('[role^="menuitem"]')).find(
      (option) => option.textContent?.trim() === 'Mark selected read',
    );
    expect(read).toBeDefined();
    read?.click();
    await flushPromises();

    expect(notificationsApi.bulkRead).toHaveBeenCalledWith(
      'org-1',
      {
        ids: ['n-1'],
        category: undefined,
        read: true,
      },
      undefined,
    );
    wrapper.unmount();
  });

  it('keeps quiet hours when the panel closes and rejects incomplete or identical times before sending', async () => {
    const delivery: NotificationDeliverySettings = {
      quietStart: '21:00',
      quietEnd: '06:00',
      timezone: 'Asia/Yekaterinburg',
      displayToasts: true,
      vibrate: false,
    };
    vi.mocked(notificationsApi.list).mockResolvedValueOnce({
      offset: 0,
      hasMore: false,
      unreadCount: 0,
      items: [],
    });
    vi.mocked(notificationsApi.deliverySettings).mockResolvedValueOnce(delivery);
    vi.mocked(notificationsApi.getPreferences).mockResolvedValueOnce({ items: [] });
    const cleared = { ...delivery, quietStart: null, quietEnd: null };
    vi.mocked(notificationsApi.saveDeliverySettings)
      .mockRejectedValueOnce(new ApiError(422, 'validation_error', 'Invalid interval'))
      .mockResolvedValueOnce(cleared);
    const wrapper = mount(NotificationsCenterView, {
      props: { organizationId: 'org-quiet', personId: 'person-quiet' },
      global: { plugins: [pinia, i18n, createWorkspaceRouter()] },
    });
    try {
      await flushPromises();
      const toggle = async () => {
        await wrapper.get('button[aria-label="Delivery preferences"]').trigger('click');
        await flushPromises();
      };
      await toggle();
      const start = () => wrapper.get<HTMLInputElement>('#notif-quiet-start');
      const end = () => wrapper.get<HTMLInputElement>('#notif-quiet-end');
      const submit = () => wrapper.get<HTMLButtonElement>('form button[type="submit"]');
      await end().setValue('');
      expect(wrapper.text()).toContain(i18n.global.t('workspace.quietEndMissing'));
      expect(submit().element.disabled).toBe(true);
      await wrapper.get('form').trigger('submit');
      await toggle();
      await toggle();
      expect(end().element.value).toBe('');
      await end().setValue('21:00');
      expect(wrapper.text()).toContain(i18n.global.t('workspace.quietEqual'));
      expect(submit().element.disabled).toBe(true);
      await start().setValue('');
      expect(wrapper.text()).toContain(i18n.global.t('workspace.quietStartMissing'));
      expect(notificationsApi.saveDeliverySettings).not.toHaveBeenCalled();
      await start().setValue('20:00');
      await wrapper.get('form').trigger('submit');
      await flushPromises();
      expect(wrapper.text()).toContain(i18n.global.t('workspace.invalidDelivery'));
      expect(submit().element.disabled).toBe(true);
      expect(start().element.value).toBe('20:00');
      await start().setValue('');
      await end().setValue('');
      expect(submit().element.disabled).toBe(false);
      await wrapper.get('form').trigger('submit');
      await flushPromises();
      expect(notificationsApi.saveDeliverySettings).toHaveBeenLastCalledWith('org-quiet', cleared);
      expect(submit().element.disabled).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });

  it('preserves notification delivery edits after a rejected checkbox change and locks the form during save', async () => {
    const delivery: NotificationDeliverySettings = {
      quietStart: '22:00',
      quietEnd: '08:00',
      timezone: 'UTC',
      displayToasts: true,
      vibrate: false,
    };
    vi.mocked(notificationsApi.list).mockResolvedValueOnce({
      offset: 0,
      hasMore: false,
      unreadCount: 0,
      items: [],
    });
    vi.mocked(notificationsApi.deliverySettings).mockResolvedValueOnce(delivery);
    vi.mocked(notificationsApi.getPreferences).mockResolvedValueOnce({
      items: [
        {
          category: 'homework',
          inApp: true,
          realtime: true,
          webPush: false,
          email: false,
          sound: false,
        },
      ],
    });
    vi.mocked(notificationsApi.updatePreference).mockRejectedValueOnce(
      new ApiError(422, 'validation_error', 'Setting rejected'),
    );
    let finish!: (result: NotificationDeliverySettings) => void;
    vi.mocked(notificationsApi.saveDeliverySettings).mockReturnValueOnce(
      new Promise((resolve) => {
        finish = resolve;
      }),
    );
    const router = createWorkspaceRouter();
    const wrapper = mount(NotificationsCenterView, {
      props: { organizationId: 'org-1', personId: 'person-1' },
      global: { plugins: [pinia, i18n, router] },
    });
    try {
      await flushPromises();
      await wrapper.get('button[aria-label="Delivery preferences"]').trigger('click');
      await flushPromises();
      const quietStart = wrapper.get<HTMLInputElement>('#notif-quiet-start');
      await quietStart.setValue('23:00');
      const checkbox = wrapper.get<HTMLInputElement>('#notif-homework-inapp');
      await checkbox.setValue(false);
      await flushPromises();
      expect(checkbox.element.checked).toBe(true);
      expect(quietStart.element.value).toBe('23:00');

      const form = wrapper.get('form');
      await form.trigger('submit');
      expect(quietStart.element.disabled).toBe(true);
      expect(wrapper.get<HTMLInputElement>('#notif-vibrate').element.disabled).toBe(true);
      await form.trigger('submit');
      expect(notificationsApi.saveDeliverySettings).toHaveBeenCalledExactlyOnceWith('org-1', {
        ...delivery,
        quietStart: '23:00',
      });
      finish({ ...delivery, quietStart: '23:00' });
      await flushPromises();
      expect(quietStart.element.disabled).toBe(false);
      expect(quietStart.element.value).toBe('23:00');
    } finally {
      wrapper.unmount();
    }
  });
});
