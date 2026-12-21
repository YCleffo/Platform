import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, disposePinia, setActivePinia } from 'pinia';
import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { useAccountStore } from '@/core/account/accountStore';
import { commercialAccount, commercialAudit, commercialBilling } from '@/core/api';
import { beginSession, endSession } from '@/core/auth/session';
import { createAppRouter } from '@/app/router';
import { i18n } from '@/shared/i18n';
import type { CommercialAccountDetail } from '@/shared/types';

let pinia: ReturnType<typeof createPinia>;
const id = '018f0000-0000-7000-8000-000000000001';
const account: CommercialAccountDetail = {
  id,
  code: 'org',
  display_name: 'First account',
  legal_name: null,
  status: 'active',
  onboarding_state: 'completed',
  role: 'technical',
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
  permissions: {
    read_account: true,
    view_members: false,
    manage_members: false,
    manage_ownership: false,
    manage_billing: false,
    manage_technical: true,
  },
};

beforeEach(() => {
  pinia = createPinia();
  setActivePinia(pinia);
  beginSession('person');
  vi.spyOn(commercialAccount, 'getAccount').mockResolvedValue(account);
  vi.spyOn(commercialAccount, 'listAccounts').mockResolvedValue({
    items: [account],
    total: 1,
    limit: 20,
    offset: 0,
  });
  vi.spyOn(commercialAudit, 'events').mockResolvedValue({ items: [], next_cursor: null });
});
afterEach(() => {
  endSession();
  disposePinia(pinia);
  vi.restoreAllMocks();
});

async function openTab(tab: string) {
  const definition = createAppRouter(createMemoryHistory(), []);
  const routes = definition.options.routes
    .flatMap((record) => record.children ?? [])
    .filter((record) => record.path === 'accounts/:accountId')
    .map((record) => ({ ...record, path: '/' + record.path }));
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [...routes, { path: '/cabinet', name: 'cabinet', component: { template: '<div/>' } }],
  });
  await router.push('/accounts/' + id + tab);
  const wrapper = mount(RouterView, { global: { plugins: [pinia, i18n, router] } });
  await flushPromises();
  return { wrapper, router };
}

describe('commercial account routes', () => {
  it('keeps hidden tabs inaccessible by direct URL and immediately follows an updated membership', async () => {
    const { wrapper } = await openTab('/audit');
    try {
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
      expect(commercialAudit.events).not.toHaveBeenCalled();
      const store = useAccountStore();
      vi.mocked(commercialAccount.getAccount).mockResolvedValueOnce({
        ...account,
        role: 'admin',
        permissions: {
          ...account.permissions,
          manage_account: true,
          view_members: true,
          manage_members: true,
        },
      });
      await store.refreshAccount(id);
      await flushPromises();
      expect(commercialAudit.events).toHaveBeenCalledOnce();
      await store.refreshAccount(id);
      await flushPromises();
      expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
    } finally {
      wrapper.unmount();
    }
  });

  it('lets an administrator confirm the catalog in the overview without opening billing', async () => {
    const admin: CommercialAccountDetail = {
      ...account,
      role: 'admin',
      onboarding_state: 'catalog_selection_pending',
      permissions: {
        ...account.permissions,
        manage_account: true,
        view_members: true,
        manage_members: true,
      },
    };
    vi.mocked(commercialAccount.getAccount)
      .mockResolvedValueOnce(admin)
      .mockResolvedValueOnce({ ...admin, onboarding_state: 'ready_for_subscription' });
    const state = vi.spyOn(commercialBilling, 'state');
    const review = vi
      .spyOn(commercialAccount, 'reviewCatalog')
      .mockResolvedValue({ onboarding_state: 'ready_for_subscription' });
    const { wrapper } = await openTab('');
    try {
      const confirm = () =>
        wrapper
          .findAll('button')
          .find((button) => button.text().includes(i18n.global.t('billing.confirmCatalog')));
      expect(confirm()).toBeDefined();
      await confirm()!.trigger('click');
      await flushPromises();
      expect(review).toHaveBeenCalledExactlyOnceWith(id);
      expect(useAccountStore().accountDetail?.permissions.manage_account).toBe(true);
      expect(useAccountStore().accountDetail?.onboarding_state).toBe('ready_for_subscription');
      expect(confirm()).toBeUndefined();
      expect(state).not.toHaveBeenCalled();

      vi.mocked(commercialAccount.getAccount).mockResolvedValueOnce({
        ...admin,
        role: 'billing',
        permissions: { ...account.permissions, manage_account: false, manage_billing: true },
      });
      await useAccountStore().refreshAccount(id);
      await flushPromises();
      expect(confirm()).toBeUndefined();
      expect(review).toHaveBeenCalledOnce();
    } finally {
      wrapper.unmount();
    }
  });

  it('removes the previous account at logout and reloads a reused URL once under a new session', async () => {
    const { wrapper } = await openTab('');
    try {
      expect(wrapper.text()).toContain('First account');
      endSession();
      await flushPromises();
      expect(wrapper.text()).not.toContain('First account');
      expect(commercialAccount.getAccount).toHaveBeenCalledOnce();
      vi.mocked(commercialAccount.getAccount).mockResolvedValueOnce({
        ...account,
        display_name: 'Updated display name',
      });
      beginSession('other');
      await flushPromises();
      expect(wrapper.text()).toContain('Updated display name');
      expect(commercialAccount.getAccount).toHaveBeenCalledTimes(2);
    } finally {
      wrapper.unmount();
    }
  });
});
