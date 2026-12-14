import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { i18n } from '@/shared/i18n';
import { platformAdminApi, type ServiceHealthItem } from '@/shared/api/core/platformAdmin';
import PlatformSuperadminView from './PlatformSuperadminView.vue';
import AdminDashboardView from '../AdminDashboardView.vue';
import { cachedAdminGet } from '../adminCache';

vi.mock('@/shared/api/core/platformAdmin', () => ({
  platformAdminApi: {
    getServicesHealth: vi.fn(),
    getCoreDiskCapacity: vi.fn(),
  },
}));

vi.mock('@/shared/composables/useToast', () => ({
  useToast: () => ({
    success: vi.fn(),
    error: vi.fn(),
    show: vi.fn(),
  }),
}));

vi.mock('../adminCache', () => ({
  cachedAdminGet: vi.fn(),
  peekAdminCache: vi.fn(),
}));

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
    lastCheckedAt: '2026-11-23T00:00:01Z',
  },
];
const diskCapacity = { freeBytes: 6442450944, totalBytes: 10737418240 };

async function mountView({ overview = false, superadmin = true } = {}) {
  const page = { template: '<div />' };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin', name: 'admin-dashboard', component: page },
      ...[
        'superadmin',
        'organizations',
        'accounts',
        'persons',
        'rbac',
        'modules',
        'settings',
        'privacy',
        'audit',
      ].map((name) => ({ path: `/admin/${name}`, name: `admin-${name}`, component: page })),
    ],
  });
  await router.push({ name: overview ? 'admin-dashboard' : 'admin-superadmin' });
  const pinia = createPinia();
  const auth = useAdminAuthStore(pinia);
  auth.status = 'authenticated';
  auth.identity = {
    account: { id: 'admin-account', personId: 'admin-person' },
    roles: superadmin ? ['core.superadmin'] : [],
    permissions: ['core.accounts.read'],
    locale: 'en',
    timezone: 'Asia/Yekaterinburg',
    sessionId: 'test-session',
  };
  return {
    router,
    auth,
    wrapper: mount(overview ? AdminDashboardView : PlatformSuperadminView, {
      global: { plugins: [i18n, pinia, router] },
    }),
  };
}

describe('PlatformSuperadminView', () => {
  beforeEach(() => {
    vi.resetAllMocks();
    vi.mocked(platformAdminApi.getServicesHealth).mockResolvedValue(healthItems);
    vi.mocked(platformAdminApi.getCoreDiskCapacity).mockResolvedValue(diskCapacity);
    vi.mocked(cachedAdminGet).mockResolvedValue({
      items: [],
      pagination: { total: 0 },
      statusCounts: [],
    });
  });

  it('shows diagnostics and lets an admin refresh them', async () => {
    const { wrapper } = await mountView();
    await flushPromises();

    const section = wrapper.get('section[aria-busy]');
    expect(section.get('h2').text()).toBe(i18n.global.t('platformAdmin.healthStatus'));
    const healthyStatus = section.get('[role="img"]');
    expect(healthyStatus.attributes('aria-label')).toBe(i18n.global.t('platformAdmin.healthy'));
    expect(healthyStatus.text()).toBe('');
    expect(healthyStatus.element.parentElement?.textContent).toContain('5 ms');
    expect(section.text()).toContain(i18n.global.t('platformAdmin.unhealthy'));
    const disk = section.get('[data-testid="platform-disk"]');
    expect(disk.get('h3').text()).toBe(i18n.global.t('platformAdmin.healthDisk'));
    expect(disk.text()).toContain(
      i18n.global.t('platformAdmin.diskFreeOfTotal', {
        free: '6 GB',
        total: '10 GB',
      }),
    );
    const gauge = disk.get('[role="meter"]');
    expect(gauge.attributes('aria-label')).toBe(i18n.global.t('platformAdmin.diskUsed'));
    expect(gauge.attributes('aria-valuenow')).toBe('40');
    expect(platformAdminApi.getServicesHealth).toHaveBeenCalledTimes(1);
    expect(wrapper.findAll('[role="tab"]')).toHaveLength(0);

    const refresh = wrapper
      .findAll('button')
      .find(
        (button) =>
          button.attributes('aria-label') === i18n.global.t('platformAdmin.refreshHealth'),
      );
    expect(refresh).toBeDefined();
    expect(refresh?.text()).toBe('');
    let finishRefresh!: (capacity: typeof diskCapacity) => void;
    vi.mocked(platformAdminApi.getCoreDiskCapacity).mockReturnValueOnce(
      new Promise((resolve) => {
        finishRefresh = resolve;
      }),
    );
    await refresh!.trigger('click');
    expect(refresh?.attributes('aria-disabled')).toBe('true');
    expect(gauge.attributes('aria-valuenow')).toBe('40');
    await refresh!.trigger('click');
    expect(platformAdminApi.getServicesHealth).toHaveBeenCalledTimes(2);
    expect(platformAdminApi.getCoreDiskCapacity).toHaveBeenCalledTimes(2);
    finishRefresh({ ...diskCapacity, freeBytes: 0 });
    await flushPromises();
    expect(refresh?.attributes('aria-disabled')).toBeUndefined();
    expect(gauge.attributes('aria-valuenow')).toBe('100');
    wrapper.unmount();
  });

  it.each([
    ['organizations', 'admin-organizations'],
    ['accounts', 'admin-accounts'],
  ] as const)('links to the canonical %s page', async (resource, routeName) => {
    const { router, wrapper } = await mountView();
    const link = wrapper.get(`a[href="/admin/${resource}"]`);
    expect(link.attributes('aria-label')).toBe(i18n.global.t(`admin.${resource}`));
    expect(link.text()).toBe('');

    await link.trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.name).toBe(routeName);
    wrapper.unmount();
  });

  it('keeps the diagnostics section mounted while awaiting the probes', async () => {
    let finish!: (rows: ServiceHealthItem[]) => void;
    vi.mocked(platformAdminApi.getServicesHealth).mockReturnValueOnce(
      new Promise((resolve) => {
        finish = resolve;
      }),
    );
    const { wrapper } = await mountView();
    const section = wrapper.get('section[aria-busy="true"]');
    expect(section.get('[role="status"]').attributes('aria-label')).toBe(
      i18n.global.t('common.loading'),
    );
    finish(healthItems);
    await flushPromises();
    expect(wrapper.get('section[aria-busy="false"]').element).toBe(section.element);
    expect(section.text()).toContain(i18n.global.t('platformAdmin.healthStorage'));
    wrapper.unmount();
  });

  it('shows the same diagnostics and shared linked metric cards on the overview', async () => {
    const { wrapper } = await mountView({ overview: true });
    try {
      await flushPromises();
      const section = wrapper.get('[data-testid="platform-health"]');
      expect(section.text()).toContain(i18n.global.t('platformAdmin.healthStorage'));
      expect(section.text()).toContain('12 ms');
      expect(section.findAll('time').map((time) => time.attributes('datetime'))).toEqual([
        healthItems[1]?.lastCheckedAt,
      ]);
      expect(section.get('[data-testid="platform-disk"]').text()).toContain('10 GB');
      expect(platformAdminApi.getServicesHealth).toHaveBeenCalledOnce();
      expect(wrapper.get('a.admin-dashboard__card[href="/admin/accounts"]').classes()).toContain(
        'app-card',
      );
    } finally {
      wrapper.unmount();
    }
  });

  it.each([false, true])(
    'does not request diagnostics for a regular admin (overview: %s)',
    async (overview) => {
      const { wrapper } = await mountView({ overview, superadmin: false });
      try {
        await flushPromises();
        expect(wrapper.find('[data-testid="platform-health"]').exists()).toBe(false);
        expect(platformAdminApi.getServicesHealth).not.toHaveBeenCalled();
        expect(platformAdminApi.getCoreDiskCapacity).not.toHaveBeenCalled();
        if (overview) {
          expect(wrapper.get('.admin-dashboard').text()).toContain(i18n.global.t('admin.accounts'));
        } else {
          expect(wrapper.get('[role="alert"]').text()).toContain(
            i18n.global.t('common.accessDeniedTitle'),
          );
        }
      } finally {
        wrapper.unmount();
      }
    },
  );

  it('keeps the public probes visible when the private disk measurement fails', async () => {
    vi.mocked(platformAdminApi.getCoreDiskCapacity).mockRejectedValueOnce(new Error('Unavailable'));
    const { wrapper } = await mountView();
    try {
      await flushPromises();
      const section = wrapper.get('[data-testid="platform-health"]');
      expect(section.text()).toContain(i18n.global.t('platformAdmin.healthLive'));
      const disk = section.get('[data-testid="platform-disk"]');
      expect(disk.text()).toContain(i18n.global.t('platformAdmin.diskUnavailable'));
      expect(disk.find('[role="meter"]').exists()).toBe(false);
      await section
        .get(`button[aria-label="${i18n.global.t('platformAdmin.refreshHealth')}"]`)
        .trigger('click');
      await flushPromises();
      expect(disk.text()).toContain('6 GB');
      expect(disk.get('[role="meter"]').attributes('aria-valuenow')).toBe('40');
    } finally {
      wrapper.unmount();
    }
  });

  it('uses the server status breakdown for the entire account registry', async () => {
    vi.mocked(cachedAdminGet).mockResolvedValueOnce({
      pagination: { total: 954 },
      items: [{ status: 'active' }],
      statusCounts: [
        { status: 'active', count: 477 },
        { status: 'disabled', count: 477 },
      ],
    });
    const { wrapper } = await mountView({ overview: true, superadmin: false });
    try {
      await flushPromises();
      await wrapper.get('[data-tab-value="accounts"]').trigger('click');
      expect(cachedAdminGet).toHaveBeenCalledExactlyOnceWith(
        '/core/accounts?limit=1&offset=0&includeStatusCounts=1',
        false,
      );
      const panel = wrapper.get('[role="tabpanel"]:not([hidden])');
      expect(
        panel.get('.admin-count-chart__segment[data-status="active"]').attributes('style'),
      ).toContain('--admin-chart-size: 50%');
      expect(panel.get('.admin-count-chart__legend').text()).toContain('477');
      expect(
        panel.get('.admin-count-chart__segment[data-status="disabled"]').attributes('style'),
      ).toContain('--admin-chart-size: 50%');
      expect(wrapper.get('a.admin-dashboard__card[href="/admin/accounts"] strong').text()).toBe(
        '954',
      );
    } finally {
      wrapper.unmount();
    }
  });

  it('shows an error when the status counts do not cover the registry total', async () => {
    vi.mocked(cachedAdminGet).mockResolvedValueOnce({
      pagination: { total: 954 },
      items: [{ status: 'active' }],
      statusCounts: [{ status: 'active', count: 100 }],
    });
    const { wrapper } = await mountView({ overview: true, superadmin: false });
    try {
      await flushPromises();
      await wrapper.get('[data-tab-value="accounts"]').trigger('click');
      const panel = wrapper.get('[role="tabpanel"]:not([hidden])');
      expect(panel.find('[role="alert"]').exists()).toBe(true);
      expect(panel.find('.admin-count-chart__segment').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('hides the account breakdown when account read permission is removed', async () => {
    vi.mocked(cachedAdminGet).mockResolvedValueOnce({
      pagination: { total: 1 },
      items: [{ status: 'active' }],
      statusCounts: [{ status: 'active', count: 1 }],
    });
    const { wrapper, auth } = await mountView({ overview: true, superadmin: false });
    try {
      await flushPromises();
      await wrapper.get('[data-tab-value="accounts"]').trigger('click');
      expect(wrapper.find('.admin-count-chart__distribution').exists()).toBe(true);
      auth.identity = { ...auth.identity!, permissions: ['core.organizations.read'] };
      await flushPromises();
      const statistics = wrapper.get(
        `section[aria-label="${i18n.global.t('admin.dashboardStatistics')}"]`,
      );
      expect(statistics.find('[role="tab"]').exists()).toBe(false);
      expect(statistics.text()).toContain(i18n.global.t('admin.organizations'));
      expect(statistics.text()).not.toContain(i18n.global.t('admin.dashboardAccountStatus.active'));
    } finally {
      wrapper.unmount();
    }
  });

  it('leaves an unavailable overview count blank instead of reporting zero', async () => {
    vi.mocked(cachedAdminGet).mockResolvedValueOnce({ unexpected: true });
    const { wrapper } = await mountView({ overview: true, superadmin: false });
    try {
      await flushPromises();
      expect(wrapper.get('a.admin-dashboard__card[href="/admin/accounts"] strong').text()).toBe(
        '—',
      );
      expect(wrapper.text()).toContain(i18n.global.t('errors.invalidResponse'));
    } finally {
      wrapper.unmount();
    }
  });

  it('shows a retryable error while preserving the section and its refresh action', async () => {
    vi.mocked(platformAdminApi.getServicesHealth).mockRejectedValueOnce(
      new Error('Internal error'),
    );
    const { wrapper } = await mountView();
    try {
      await flushPromises();
      const section = wrapper.get('[data-testid="platform-health"]');
      expect(section.get('[role="alert"]').text()).toBe(i18n.global.t('common.unexpectedError'));
      const refresh = section.get(
        `button[aria-label="${i18n.global.t('platformAdmin.refreshHealth')}"]`,
      );
      await refresh.trigger('click');
      await flushPromises();
      expect(section.find('[role="alert"]').exists()).toBe(false);
      expect(section.text()).toContain(i18n.global.t('platformAdmin.healthStorage'));
    } finally {
      wrapper.unmount();
    }
  });

  it('clears diagnostics before a late response can restore them after permission is lost', async () => {
    let finish!: (rows: ServiceHealthItem[]) => void;
    vi.mocked(platformAdminApi.getServicesHealth).mockReturnValueOnce(
      new Promise((resolve) => {
        finish = resolve;
      }),
    );
    const { wrapper, auth } = await mountView();
    try {
      expect(wrapper.get('[data-testid="platform-health"]').attributes('aria-busy')).toBe('true');
      auth.identity = { ...auth.identity!, roles: [] };
      finish(healthItems);
      await flushPromises();
      expect(wrapper.find('[data-testid="platform-health"]').exists()).toBe(false);
      expect(wrapper.text()).not.toContain(i18n.global.t('platformAdmin.healthStorage'));
      expect(platformAdminApi.getServicesHealth).toHaveBeenCalledOnce();
    } finally {
      wrapper.unmount();
    }
  });
});
