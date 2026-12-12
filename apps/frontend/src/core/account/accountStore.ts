import { computed, ref, watch } from 'vue';
import { defineStore } from 'pinia';
import { commercialAccount } from '@/core/api';
import { getSessionEpoch, sessionEpoch } from '@/core/auth/session';
import { RequestAbortedError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useCommercialAccountList } from './useCommercialAccountList';
import type {
  CommercialAccountDetail,
  CreateAccountPayload,
  CreateAccountResult,
} from '@/shared/types';

export const useAccountStore = defineStore('account', () => {
  const { clear: clearAccounts, ...accountList } = useCommercialAccountList();

  const selectedAccountId = ref<string | null>(null);
  const accountDetail = ref<CommercialAccountDetail | null>(null);
  const detailLoading = ref(false);
  const detailError = ref<unknown>(null);
  const detailErrorMessage = computed(() =>
    detailError.value === null ? null : resolveErrorMessage(detailError.value),
  );

  let detailToken = 0;

  function clearAccountContext(): void {
    detailToken += 1;
    selectedAccountId.value = null;
    accountDetail.value = null;
    detailError.value = null;
    detailLoading.value = false;
  }

  function clear(): void {
    clearAccounts();
    clearAccountContext();
  }

  watch(sessionEpoch, clearAccountContext, { flush: 'sync' });

  async function loadAccount(id: string): Promise<void> {
    const epoch = getSessionEpoch();
    const token = ++detailToken;
    selectedAccountId.value = id;
    // Never display the previous account while the next one loads.
    accountDetail.value = null;
    detailError.value = null;
    detailLoading.value = true;
    try {
      const detail = await commercialAccount.getAccount(id);
      if (token !== detailToken || epoch !== getSessionEpoch()) {
        return;
      }
      accountDetail.value = detail;
    } catch (err) {
      if (token !== detailToken || epoch !== getSessionEpoch()) {
        return;
      }
      if (err instanceof RequestAbortedError) {
        return;
      }
      detailError.value = err;
    } finally {
      if (token === detailToken) {
        detailLoading.value = false;
      }
    }
  }

  /** Refresh the current account after a mutation without unmounting its in-flight form. */
  async function refreshAccount(id: string): Promise<void> {
    if (selectedAccountId.value !== id || accountDetail.value?.id !== id) return loadAccount(id);
    const epoch = getSessionEpoch();
    const token = ++detailToken;
    try {
      const detail = await commercialAccount.getAccount(id);
      if (token === detailToken && epoch === getSessionEpoch() && selectedAccountId.value === id) {
        accountDetail.value = detail;
        detailError.value = null;
      }
    } catch (err) {
      if (token === detailToken && epoch === getSessionEpoch() && selectedAccountId.value === id) {
        accountDetail.value = null;
        detailError.value = err;
      }
      throw err;
    }
  }

  function invalidateAccount(id?: string): void {
    if (id !== undefined && selectedAccountId.value !== id) {
      return;
    }
    detailToken += 1;
    accountDetail.value = null;
    detailError.value = null;
    detailLoading.value = false;
  }

  async function create(
    payload: CreateAccountPayload,
    idempotencyKey: string,
  ): Promise<CreateAccountResult> {
    return commercialAccount.createAccount(payload, idempotencyKey);
  }

  return {
    ...accountList,
    selectedAccountId,
    accountDetail,
    detailLoading,
    detailError,
    detailErrorMessage,
    loadAccount,
    refreshAccount,
    invalidateAccount,
    clearAccountContext,
    clear,
    create,
  };
});
