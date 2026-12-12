import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, ref, type EffectScope } from 'vue';
import { commercialAccount, commercialInvitation } from '@/core/api';
import { endSession } from '@/core/auth/session';
import { useInvitationActions } from '../invitations/useInvitationActions';
import { useMembershipActions } from './useMembershipActions';
import { ApiError } from '@/shared/api/errors';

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
  commercialInvitation: { create: vi.fn() },
}));

let scope: EffectScope;
beforeEach(() => {
  scope = effectScope();
});
afterEach(() => scope.stop());

function mountActions(...args: Parameters<typeof useMembershipActions>) {
  return scope.run(() => useMembershipActions(...args))!;
}

describe('useMembershipActions', () => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  it('changes a role and refreshes the account context', async () => {
    vi.mocked(commercialAccount.changeMembershipRole).mockResolvedValue(undefined);
    const onChanged = vi.fn(async () => {});
    const state = mountActions(ref('account-1'), onChanged);

    await expect(state.changeRole('membership-1', 'admin')).resolves.toBe(true);
    expect(commercialAccount.changeMembershipRole).toHaveBeenCalledWith(
      'account-1',
      'membership-1',
      'admin',
    );
    expect(onChanged).toHaveBeenCalledTimes(1);
  });

  it('retries after a successful step-up', async () => {
    vi.mocked(commercialAccount.changeMembershipRole)
      .mockRejectedValueOnce(new ApiError(403, 'recent_mfa_required', 'step up'))
      .mockResolvedValueOnce(undefined);
    const onChanged = vi.fn(async () => {});
    const state = mountActions(ref('account-1'), onChanged);

    const run = state.changeRole('membership-1', 'billing');
    await vi.waitFor(() => expect(state.reauthOpen.value).toBe(true));
    await state.resume();

    await expect(run).resolves.toBe(true);
    expect(commercialAccount.changeMembershipRole).toHaveBeenCalledTimes(2);
    expect(onChanged).toHaveBeenCalledTimes(1);
  });

  it('flags MFA enrollment when the account has no MFA', async () => {
    vi.mocked(commercialAccount.removeMembership).mockRejectedValue(
      new ApiError(403, 'mfa_enrollment_required', 'enroll'),
    );
    const onChanged = vi.fn(async () => {});
    const state = mountActions(ref('account-1'), onChanged);

    await expect(state.remove('membership-1')).resolves.toBe(false);
    expect(state.needsMfaEnrollment.value).toBe(true);
    expect(onChanged).not.toHaveBeenCalled();
  });

  it('removes a member and refreshes the account context', async () => {
    vi.mocked(commercialAccount.removeMembership).mockResolvedValue(undefined);
    const onChanged = vi.fn(async () => {});
    const state = mountActions(ref('account-1'), onChanged);

    await expect(state.remove('membership-1')).resolves.toBe(true);
    expect(commercialAccount.removeMembership).toHaveBeenCalledWith('account-1', 'membership-1');
    expect(onChanged).toHaveBeenCalledTimes(1);
  });

  it('reports a last-owner rejection without retrying', async () => {
    vi.mocked(commercialAccount.removeMembership).mockRejectedValue(
      new ApiError(409, 'operation_rejected', 'last owner'),
    );
    const onChanged = vi.fn(async () => {});
    const state = mountActions(ref('account-1'), onChanged);

    await expect(state.remove('membership-1')).resolves.toBe(false);
    expect(state.error.value).toBeInstanceOf(ApiError);
    expect(state.reauthOpen.value).toBe(false);
    expect(onChanged).not.toHaveBeenCalled();
  });

  it('discards an earlier membership response after changing accounts and back', async () => {
    let accept!: () => void;
    vi.mocked(commercialAccount.removeMembership).mockReturnValueOnce(
      new Promise<void>((resolve) => {
        accept = resolve;
      }),
    );
    const account = ref('account-1');
    const onChanged = vi.fn(async () => {});
    const state = mountActions(account, onChanged);
    const result = state.remove('membership-1');

    account.value = 'account-2';
    account.value = 'account-1';
    accept();

    await expect(result).resolves.toBe(false);
    expect(state.busy.value).toBe(false);
    expect(state.error.value).toBeNull();
    expect(onChanged).not.toHaveBeenCalled();
  });
});

describe('account invitation step-up scope', () => {
  it.each(['account', 'session', 'permission'] as const)(
    'cancels the invitation when its %s changes during step-up',
    async (changed) => {
      vi.mocked(commercialInvitation.create)
        .mockReset()
        .mockRejectedValueOnce(new ApiError(403, 'recent_mfa_required', 'step up'));
      const account = ref('account-1');
      const canManage = ref(true);
      const onChanged = vi.fn(async () => {});
      const state = scope.run(() => useInvitationActions(account, onChanged, [canManage]))!;
      const body = { email: 'fixture@example.test', role: 'technical' as const };
      const operation = state.create(body, 'invitation-1');
      await vi.waitFor(() => expect(state.reauthOpen.value).toBe(true));
      if (changed === 'account') account.value = 'account-2';
      if (changed === 'session') endSession();
      if (changed === 'permission') canManage.value = false;
      expect(state.reauthOpen.value).toBe(false);
      expect(state.busy.value).toBe(false);

      await state.resume();
      await expect(operation).resolves.toBe(false);
      expect(commercialInvitation.create).toHaveBeenCalledExactlyOnceWith(
        'account-1',
        body,
        'invitation-1',
      );
      expect(onChanged).not.toHaveBeenCalled();
    },
  );
});
