import type { Ref } from 'vue';
import { commercialAccount } from '@/core/api';
import { useCommercialPage } from './useCommercialPage';

/** The cabinet and picker use the same server paging contract with independent offsets. */
export function useCommercialAccountList(enabled?: Ref<boolean>) {
  const { items: accounts, ...state } = useCommercialPage(
    (limit, offset, signal) => commercialAccount.listAccounts(limit, offset, signal),
    enabled && { enabled },
  );
  return { accounts, ...state };
}
