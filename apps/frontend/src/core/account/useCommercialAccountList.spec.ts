import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, ref, type Ref } from 'vue';
import { commercialAccount } from '@/core/api';
import { useCommercialAccountList } from './useCommercialAccountList';
import { endSession } from '@/core/auth/session';
import type { CommercialAccountList, CommercialAccountSummary } from '@/shared/types';

vi.mock('@/core/api', () => ({
  commercialAuth: {},
  commercialAccount: {
    me: vi.fn(),
    listAccounts: vi.fn(),
    getAccount: vi.fn(),
    listMemberships: vi.fn(),
    createAccount: vi.fn(),
    changeMembershipRole: vi.fn(),
    removeMembership: vi.fn(),
  },
  commercialCatalog: { listPlans: vi.fn() },
}));

const account = (id: string): CommercialAccountSummary => ({
  id,
  code: `code-${id}`,
  display_name: `Account ${id}`,
  legal_name: null,
  status: 'active',
  onboarding_state: 'profile_required',
  role: 'owner',
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
});

const page = (
  items: CommercialAccountSummary[],
  total: number,
  limit = 20,
  offset = 0,
): CommercialAccountList => ({ items, total, limit, offset });

describe('useCommercialAccountList', () => {
  let scope: ReturnType<typeof effectScope>;
  beforeEach(() => {
    vi.resetAllMocks();
    scope = effectScope();
  });
  afterEach(() => scope.stop());

  function list(enabled?: Ref<boolean>) {
    return scope.run(() => useCommercialAccountList(enabled))!;
  }

  it('paginates accounts through the server', async () => {
    vi.mocked(commercialAccount.listAccounts).mockImplementation(async (limit = 20, offset = 0) =>
      page([account(String(offset + 1))], 45, limit, offset),
    );

    const state = list();
    await state.loadPage(0);
    expect(state.total.value).toBe(45);
    expect(state.offset.value).toBe(0);
    expect(state.limit.value).toBe(20);

    await state.loadPage(20);
    expect(commercialAccount.listAccounts).toHaveBeenLastCalledWith(
      20,
      20,
      expect.any(AbortSignal),
    );
    expect(state.offset.value).toBe(20);

    await state.loadPage(0);
    expect(commercialAccount.listAccounts).toHaveBeenLastCalledWith(20, 0, expect.any(AbortSignal));
    expect(state.offset.value).toBe(0);
  });

  it('ignores a stale page response', async () => {
    let resolveFirst: (value: CommercialAccountList) => void = () => {};
    const first = new Promise<CommercialAccountList>((resolve) => {
      resolveFirst = resolve;
    });
    vi.mocked(commercialAccount.listAccounts)
      .mockReturnValueOnce(first)
      .mockResolvedValueOnce(page([account('second')], 40, 20, 20));

    const state = list();
    const stale = state.loadPage(0);
    const staleSignal = vi.mocked(commercialAccount.listAccounts).mock.calls[0]?.[2];
    const fresh = state.loadPage(20);
    expect(staleSignal?.aborted).toBe(true);
    await fresh;
    resolveFirst(page([account('first')], 40, 20, 0));
    await stale;

    expect(state.accounts.value[0]?.id).toBe('second');
    expect(state.offset.value).toBe(20);
  });

  it('handles an empty list', async () => {
    vi.mocked(commercialAccount.listAccounts).mockResolvedValue(page([], 0));

    const state = list();
    await state.loadPage(0);

    expect(state.accounts.value).toHaveLength(0);
    expect(state.total.value).toBe(0);
  });

  it('aborts pending reads and clears previous accounts on logout, close and disposal', async () => {
    vi.mocked(commercialAccount.listAccounts)
      .mockResolvedValueOnce(page([account('old')], 1))
      .mockReturnValue(new Promise(() => {}));
    const open = ref(true);
    const state = list(open);
    await vi.waitFor(() => expect(state.accounts.value[0]?.id).toBe('old'));

    void state.loadPage();
    const logoutSignal = vi.mocked(commercialAccount.listAccounts).mock.lastCall?.[2];
    endSession();
    expect(logoutSignal?.aborted).toBe(true);
    expect(state.accounts.value).toEqual([]);
    expect(state.loading.value).toBe(false);

    void state.loadPage();
    const closedSignal = vi.mocked(commercialAccount.listAccounts).mock.lastCall?.[2];
    open.value = false;
    expect(closedSignal?.aborted).toBe(true);
    await state.loadPage();
    expect(commercialAccount.listAccounts).toHaveBeenCalledTimes(3);

    open.value = true;
    await nextTick();
    const disposedSignal = vi.mocked(commercialAccount.listAccounts).mock.lastCall?.[2];
    scope.stop();
    expect(disposedSignal?.aborted).toBe(true);
  });
});
