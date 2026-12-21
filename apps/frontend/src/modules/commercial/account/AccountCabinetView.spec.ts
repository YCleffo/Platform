import { createPinia, disposePinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { useAccountStore } from '@/core/account/accountStore';
import { beginSession, endSession } from '@/core/auth/session';
import { isCommercialAccountDetail } from '@/shared/api/guards';
import { i18n } from '@/shared/i18n';
import type { CommercialAccountSummary } from '@/shared/types';
import AccountCabinetView from './AccountCabinetView.vue';

const request = vi.fn<(url: string, init: RequestInit) => Promise<Response>>();
let pinia: ReturnType<typeof createPinia>;
const first: CommercialAccountSummary = {
  id: '018f0000-0000-7000-8000-000000000001',
  code: 'account-a',
  display_name: 'First account',
  legal_name: null,
  role: 'billing',
  status: 'active',
  onboarding_state: 'completed',
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
};
const second: CommercialAccountSummary = {
  ...first,
  id: '018f0000-0000-7000-8000-000000000002',
  code: 'account-b',
  display_name: 'Second account',
  role: 'owner',
};
function page(items: CommercialAccountSummary[]) {
  return new Response(JSON.stringify({ items, total: items.length, limit: 20, offset: 0 }));
}
function query(index = 0) {
  return new URL(request.mock.calls[index]![0], 'https://platform.test').searchParams;
}

async function cabinet(path = '/cabinet?planPrice=second') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { name: 'cabinet', path: '/cabinet', component: AccountCabinetView },
      {
        name: 'account-billing',
        path: '/accounts/:accountId/billing',
        component: { template: '<div/>' },
      },
      { name: 'account-overview', path: '/accounts/:accountId', component: { template: '<div/>' } },
    ],
  });
  await router.push(path);
  const wrapper = mount(RouterView, { global: { plugins: [pinia, i18n, router] } });
  onTestFinished(() => wrapper.unmount());
  await flushPromises();
  return { wrapper, router };
}
beforeEach(() => {
  request.mockReset();
  vi.stubGlobal('fetch', request);
  pinia = createPinia();
  setActivePinia(pinia);
  beginSession('person');
});
afterEach(() => {
  endSession();
  disposePinia(pinia);
  vi.unstubAllGlobals();
});

describe('commercial cabinet plan selection', () => {
  it('keeps the normal cabinet unfiltered and links to the overview', async () => {
    request.mockResolvedValueOnce(page([first]));
    const { wrapper, router } = await cabinet('/cabinet');
    expect(query().has('permission')).toBe(false);
    expect(router.currentRoute.value.name).toBe('cabinet');
    expect(wrapper.get('a').attributes('href')).toBe('/accounts/' + first.id);
  });

  it('uses the single eligible account, even if a different account was first in the unfiltered cabinet', async () => {
    request
      .mockResolvedValueOnce(page([{ ...first, role: 'technical' }, second]))
      .mockResolvedValueOnce(page([second]));
    const store = useAccountStore();
    await store.loadPage(0);
    const { router } = await cabinet();
    expect(query(1).get('permission')).toBe('billing.manage');
    expect(router.currentRoute.value.fullPath).toBe(
      '/accounts/' + second.id + '/billing?planPrice=second',
    );
    expect(store.accounts.map((account) => account.id)).toEqual([first.id, second.id]);
    expect(request).toHaveBeenCalledTimes(2);
  });

  it('lets the user select the billing account without applying the plan to the first result', async () => {
    request.mockResolvedValueOnce(page([first, second]));
    const { wrapper, router } = await cabinet();
    expect(query().get('permission')).toBe('billing.manage');
    expect(router.currentRoute.value.name).toBe('cabinet');
    await wrapper.get('a[href*="' + second.id + '"]').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.fullPath).toBe(
      '/accounts/' + second.id + '/billing?planPrice=second',
    );
    expect(request).toHaveBeenCalledOnce();
  });

  it('offers account creation when there is no billing membership', async () => {
    request.mockResolvedValueOnce(page([]));
    const { wrapper, router } = await cabinet();
    expect(wrapper.text()).toContain(i18n.global.t('cabinet.noBillingAccounts'));
    expect(
      wrapper.get('[data-testid="cabinet-create-account"]').attributes('disabled'),
    ).toBeUndefined();
    expect(router.currentRoute.value.name).toBe('cabinet');
  });

  it('ignores a late match when the requested price changes', async () => {
    let finish!: (value: Response) => void;
    request
      .mockReturnValueOnce(
        new Promise((resolve) => {
          finish = resolve;
        }),
      )
      .mockResolvedValueOnce(page([]));
    const { wrapper, router } = await cabinet();
    await router.replace('/cabinet?planPrice=new');
    await flushPromises();
    finish(page([first]));
    await flushPromises();
    expect(router.currentRoute.value.fullPath).toBe('/cabinet?planPrice=new');
    expect(wrapper.text()).toContain(i18n.global.t('cabinet.noBillingAccounts'));
    expect(request).toHaveBeenCalledTimes(2);
  });

  it('requests account management on every load and refresh and accepts the original contract', async () => {
    const permissions = {
      read_account: true,
      view_members: true,
      manage_members: true,
      manage_ownership: true,
      manage_billing: true,
      manage_technical: true,
    };
    const original = { ...second, permissions };
    expect(isCommercialAccountDetail(original)).toBe(true);
    expect(
      isCommercialAccountDetail({
        ...second,
        permissions: { ...permissions, manage_account: 'yes' },
      }),
    ).toBe(false);
    const expanded = { ...second, permissions: { ...permissions, manage_account: true } };
    request
      .mockResolvedValueOnce(new Response(JSON.stringify(expanded)))
      .mockResolvedValueOnce(new Response(JSON.stringify(expanded)));
    const store = useAccountStore();
    await store.loadAccount(second.id);
    expect(query().get('include')).toBe('manage_account');
    expect(store.accountDetail?.permissions.manage_account).toBe(true);
    await store.refreshAccount(second.id);
    expect(query(1).get('include')).toBe('manage_account');
    expect(store.accountDetail?.permissions.manage_account).toBe(true);
  });
});
