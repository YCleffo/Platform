import type { Ref } from 'vue';
import { commercialAccount } from '@/core/api';
import { useCommercialPage } from '@/core/account/useCommercialPage';

export function useAccountMemberships(accountId: Ref<string>, enabled: Ref<boolean>) {
  const { items: memberships, ...state } = useCommercialPage(
    (limit, offset, signal) =>
      commercialAccount.listMemberships(accountId.value, limit, offset, signal),
    { accountId, enabled },
  );
  return { memberships, ...state };
}
