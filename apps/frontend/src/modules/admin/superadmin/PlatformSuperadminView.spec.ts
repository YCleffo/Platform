import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { i18n } from '@/shared/i18n';
import { platformAdminApi, type ServiceHealthItem } from '@/shared/api/core/platformAdmin';
import PlatformSuperadminView from './PlatformSuperadminView.vue';

vi.mock('@/shared/api/core/platformAdmin', () => ({
  platformAdminApi: {
    getServicesHealth: vi.fn(),
  },
}));

vi.mock('@/shared/composables/useToast', () => ({
  useToast: () => ({
    success: vi.fn(),
    error: vi.fn(),
  }),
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
    vi.mocked(platformAdminApi.getServicesHealth).mockResolvedValue(healthItems);
  });

  it('shows diagnostics and lets an admin refresh them', async () => {
    const { wrapper } = await mountView();
    await flushPromises();

    const section = wrapper.get('section[aria-busy]');
    expect(section.get('h2').text()).toBe(i18n.global.t('platformAdmin.healthStatus'));
    expect(section.text()).toContain(i18n.global.t('platformAdmin.unhealthy'));
    expect(platformAdminApi.getServicesHealth).toHaveBeenCalledTimes(1);
    expect(wrapper.findAll('[role="tab"]')).toHaveLength(0);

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
    finish(healthItems);
    await flushPromises();
    expect(wrapper.get('section[aria-busy="false"]').element).toBe(section.element);
    expect(section.text()).toContain(i18n.global.t('platformAdmin.healthStorage'));
    wrapper.unmount();
  });
});
