import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { i18n } from '@/shared/i18n';
import {
  platformAdminApi,
  type PlatformSuspiciousSession,
  type ServiceHealthItem,
} from '@/shared/api/core/platformAdmin';
import PlatformSuperadminView from './PlatformSuperadminView.vue';

vi.mock('@/shared/api/core/platformAdmin', () => ({
  platformAdminApi: {
    listSuspiciousSessions: vi.fn(),
    revokeSession: vi.fn(),
    getServicesHealth: vi.fn(),
  },
}));

vi.mock('@/shared/composables/useToast', () => ({
  useToast: () => ({
    success: vi.fn(),
    error: vi.fn(),
  }),
}));

const session: PlatformSuspiciousSession = {
  id: 'sess-susp-1',
  accountId: 'acc-mod-1',
  accountEmail: 'flagged@acme.test',
  ipAddress: '198.51.100.99',
  userAgent: 'SuspiciousScript/1.0',
  location: 'Zurich, CH',
  riskScore: 'high',
  suspiciousReason: 'Rapid failed logins',
  lastActiveAt: '2026-11-23T00:00:00Z',
  createdAt: '2026-11-23T00:00:00Z',
};

const healthItems: ServiceHealthItem[] = [
  {
    check: 'live',
    status: 'healthy',
    latencyMs: 5,
    lastCheckedAt: '2026-11-23T00:00:00Z',
  },
  {
    check: 'storage',
    status: 'unhealthy',
    latencyMs: 12,
    lastCheckedAt: '2026-11-23T00:00:00Z',
  },
];

async function mountView() {
  const page = { template: '<div />' };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin/superadmin', name: 'admin-superadmin', component: page },
      { path: '/admin/organizations', name: 'admin-organizations', component: page },
      { path: '/admin/accounts', name: 'admin-accounts', component: page },
    ],
  });
  await router.push({ name: 'admin-superadmin' });
  return {
    router,
    wrapper: mount(PlatformSuperadminView, { global: { plugins: [i18n, router] } }),
  };
}

describe('PlatformSuperadminView', () => {
  beforeEach(() => {
    vi.resetAllMocks();
    vi.mocked(platformAdminApi.listSuspiciousSessions).mockResolvedValue([session]);
    vi.mocked(platformAdminApi.getServicesHealth).mockResolvedValue(healthItems);
  });

  it('shows health by default without requesting sessions and lets an admin refresh it', async () => {
    const { wrapper } = await mountView();
    await flushPromises();

    const healthTab = wrapper.get('[role="tab"][data-tab-value="health"]');
    expect(healthTab.attributes('aria-selected')).toBe('true');
    expect(wrapper.get(`[id="${healthTab.attributes('aria-controls')}"]`).text()).toContain(
      i18n.global.t('platformAdmin.unhealthy'),
    );
    expect(platformAdminApi.getServicesHealth).toHaveBeenCalledTimes(1);
    expect(platformAdminApi.listSuspiciousSessions).not.toHaveBeenCalled();

    const refresh = wrapper
      .findAll('button')
      .find((button) => button.text() === i18n.global.t('platformAdmin.refreshHealth'));
    expect(refresh).toBeDefined();
    await refresh!.trigger('click');
    expect(platformAdminApi.getServicesHealth).toHaveBeenCalledTimes(2);
    wrapper.unmount();
  });

  it.each([
    ['organizations', 'admin-organizations'],
    ['accounts', 'admin-accounts'],
  ] as const)('links to the canonical %s page', async (resource, routeName) => {
    const { router, wrapper } = await mountView();
    const link = wrapper.get(`a[href="/admin/${resource}"]`);
    expect(link.text()).toBe(i18n.global.t(`admin.${resource}`));
    expect(wrapper.findAll('[role="tab"]')).toHaveLength(2);

    await link.trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.name).toBe(routeName);
    wrapper.unmount();
  });

  it('retries a failed sessions request', async () => {
    const read = vi.mocked(platformAdminApi.listSuspiciousSessions);
    read.mockRejectedValueOnce(new Error('Temporary read failure'));
    const { wrapper } = await mountView();
    await wrapper.get('[role="tab"][data-tab-value="sessions"]').trigger('click');
    await flushPromises();

    const error = wrapper.get('.app-error');
    expect(error.attributes('role')).toBe('alert');
    expect(read).toHaveBeenCalledTimes(1);
    await error.get('button').trigger('click');
    await flushPromises();

    expect(read).toHaveBeenCalledTimes(2);
    expect(wrapper.find('.app-error').exists()).toBe(false);
    expect(wrapper.get('table').text()).toContain(session.ipAddress);
    wrapper.unmount();
  });

  it('keeps the sessions panel mounted from loading to a localized empty state', async () => {
    let finish!: (rows: PlatformSuspiciousSession[]) => void;
    vi.mocked(platformAdminApi.listSuspiciousSessions).mockReturnValueOnce(
      new Promise((resolve) => {
        finish = resolve;
      }),
    );
    const { wrapper } = await mountView();
    await wrapper.get('[role="tab"][data-tab-value="sessions"]').trigger('click');

    const tableFrame = wrapper.get('.app-data-table');
    expect(tableFrame.get('[role="status"]').attributes('aria-label')).toBe(
      i18n.global.t('common.loading'),
    );
    expect(tableFrame.find('table').exists()).toBe(false);
    finish([]);
    await flushPromises();

    expect(wrapper.get('.app-data-table').element).toBe(tableFrame.element);
    expect(tableFrame.text()).toContain(i18n.global.t('platformAdmin.noSuspiciousSessions'));
    expect(tableFrame.find(`[aria-label="${i18n.global.t('common.loading')}"]`).exists()).toBe(
      false,
    );
    wrapper.unmount();
  });

  it('shows loaded sessions and lets an admin revoke one', async () => {
    vi.mocked(platformAdminApi.revokeSession).mockResolvedValueOnce();
    const { wrapper } = await mountView();
    await wrapper.get('[role="tab"][data-tab-value="sessions"]').trigger('click');
    await flushPromises();

    const table = wrapper.get('table');
    expect(table.text()).toContain(session.ipAddress);
    expect(table.text()).toContain(session.suspiciousReason);
    const revoke = table
      .findAll('button')
      .find((button) => button.text() === i18n.global.t('platformAdmin.revokeSession'));
    expect(revoke).toBeDefined();
    await revoke!.trigger('click');
    await flushPromises();

    expect(platformAdminApi.revokeSession).toHaveBeenCalledWith(session.id);
    expect(wrapper.text()).toContain(i18n.global.t('platformAdmin.noSuspiciousSessions'));
    wrapper.unmount();
  });
});
