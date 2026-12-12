import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { expect, it, vi } from 'vitest';
import { commercialAccount } from '@/core/api';
import { useAccountStore } from '@/core/account/accountStore';
import { i18n } from '@/shared/i18n';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import type { CommercialAccountDetail, CommercialMembership } from '@/shared/types';
import AccountMembersView from './AccountMembersView.vue';

vi.mock('@/core/api', () => ({
  commercialAccount: {
    changeMembershipRole: vi.fn(),
    getAccount: vi.fn(),
    listMemberships: vi.fn(),
  },
  commercialAuth: {},
}));

const time = '2026-01-01T00:00:00Z';
const detail: CommercialAccountDetail = {
  id: 'account-1',
  code: 'fixture',
  display_name: 'Fixture account',
  legal_name: null,
  status: 'active',
  onboarding_state: 'completed',
  role: 'admin',
  created_at: time,
  updated_at: time,
  permissions: {
    read_account: true,
    view_members: true,
    manage_members: true,
    manage_ownership: false,
    manage_billing: false,
    manage_technical: false,
  },
};
const member: CommercialMembership = {
  id: 'member-1',
  user_id: 'user-1',
  email: 'fixture@example.test',
  role: 'technical',
  created_at: time,
};

it('uses the common table for member rows and pagination, then shows its empty state', async () => {
  i18n.global.locale.value = 'en';
  vi.mocked(commercialAccount.listMemberships).mockResolvedValue({
    items: [member],
    total: 24,
    limit: 20,
    offset: 0,
  });
  vi.mocked(commercialAccount.getAccount).mockResolvedValue(detail);
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:accountId/members', component: AccountMembersView }],
  });
  await router.push('/account-1/members');
  const pinia = createPinia();
  await useAccountStore(pinia).loadAccount(detail.id);
  const wrapper = mount(AccountMembersView, {
    global: { plugins: [i18n, pinia, router], stubs: { Teleport: true } },
  });
  try {
    await flushPromises();
    const table = wrapper.getComponent(AppDataTable);
    expect(table.text()).toContain('fixture@example.test');
    expect(table.text()).toContain('Technical');
    expect(table.props()).toMatchObject({ pagination: { offset: 0, limit: 20, total: 24 } });

    vi.mocked(commercialAccount.listMemberships).mockResolvedValue({
      items: [],
      total: 0,
      limit: 20,
      offset: 20,
    });
    table.vm.$emit('update:offset', 20);
    await flushPromises();
    expect(commercialAccount.listMemberships).toHaveBeenLastCalledWith(
      'account-1',
      20,
      20,
      expect.any(AbortSignal),
    );
    expect(table.find('.member').exists()).toBe(false);
    expect(table.text()).toContain(i18n.global.t('account.noMembers'));
  } finally {
    wrapper.unmount();
  }
});

it('keeps the member form mounted while refreshed permissions are pending', async () => {
  i18n.global.locale.value = 'en';
  vi.mocked(commercialAccount.listMemberships).mockResolvedValue({
    items: [member],
    total: 1,
    limit: 20,
    offset: 0,
  });
  vi.mocked(commercialAccount.getAccount).mockResolvedValueOnce(detail);
  let accept!: (value: CommercialAccountDetail) => void;
  vi.mocked(commercialAccount.getAccount).mockReturnValueOnce(
    new Promise((resolve) => {
      accept = resolve;
    }),
  );
  vi.mocked(commercialAccount.changeMembershipRole).mockResolvedValue(undefined);

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:accountId/members', component: AccountMembersView }],
  });
  await router.push('/account-1/members');
  const pinia = createPinia();
  const store = useAccountStore(pinia);
  await store.loadAccount(detail.id);
  const wrapper = mount(AccountMembersView, {
    global: { plugins: [i18n, pinia, router], stubs: { Teleport: true } },
  });
  try {
    await flushPromises();
    await wrapper.get('button[aria-label="Change role"]').trigger('click');
    await wrapper.get('[role=dialog] form').trigger('submit');
    await flushPromises();
    expect(commercialAccount.changeMembershipRole).toHaveBeenCalledExactlyOnceWith(
      'account-1',
      'member-1',
      'admin',
    );
    expect(store.accountDetail).toEqual(detail);
    expect(wrapper.get('[role=dialog] [type=submit]').attributes('disabled')).toBeDefined();

    accept(detail);
    await flushPromises();
    expect(wrapper.find('[role=dialog] form').exists()).toBe(false);
    expect(wrapper.find('button[aria-label="Change role"]').exists()).toBe(true);
  } finally {
    wrapper.unmount();
  }
});
