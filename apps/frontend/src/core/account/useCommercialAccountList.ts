import type { Ref } from 'vue';
import { commercialAccount } from '@/core/api';
import { useCommercialPage } from './useCommercialPage';

/** The cabinet and picker use the same server paging contract with independent offsets. */
export function useCommercialAccountList(enabled?: Ref<boolean>, permission?: 'billing.manage') {
  const { items: accounts, ...state } = useCommercialPage(
    (limit, offset, signal) =>
      commercialAccount.listAccounts(limit, offset, signal, ...(permission ? [permission] : [])),
    enabled && { enabled },
  );
  return { accounts, ...state };
}
