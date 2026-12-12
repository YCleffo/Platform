import type { Ref, WatchSource } from 'vue';
import { commercialAccount } from '@/core/api';
import type { AccountRole } from '@/shared/types';
import { useAccountAction } from './useAccountAction';

export function useMembershipActions(
  accountId: Ref<string>,
  onChanged: (assertCurrent: () => void) => Promise<void>,
  invalidateOn: WatchSource[] = [],
) {
  const { perform, ...sensitive } = useAccountAction(accountId, onChanged, invalidateOn);

  function addMember(userId: string, role: AccountRole): Promise<boolean> {
    return perform((account) => commercialAccount.addMembership(account, userId, role));
  }

  function changeRole(membershipId: string, role: AccountRole): Promise<boolean> {
    return perform((account) =>
      commercialAccount.changeMembershipRole(account, membershipId, role),
    );
  }

  function remove(membershipId: string): Promise<boolean> {
    return perform((account) => commercialAccount.removeMembership(account, membershipId));
  }

  return { changeRole, remove, addMember, ...sensitive };
}
