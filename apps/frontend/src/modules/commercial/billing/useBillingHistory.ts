import { onBeforeUnmount, ref, type ComputedRef, type Ref } from 'vue';
import type { CommercialBillingApi } from '@/shared/api/commercial/billing';
import type { BillingHistoryItem, BillingState } from '@/shared/api/commercial/billingState';
import { resolveErrorMessage } from '@/shared/errors/humanize';

export interface BillingHistoryOptions {
  accountId: ComputedRef<string>;
  billingApi: CommercialBillingApi;
  billingState: Ref<BillingState | null>;
  documents: {
    viewInvoice: (id: string) => void;
    viewPayment: (id: string) => void;
    viewPlanChange: (id: string) => void;
  };
  translate: (key: string) => string;
}

export function useBillingHistory(options: BillingHistoryOptions) {
  const { accountId, billingApi, billingState, documents, translate } = options;
  const historyQuery = ref('');
  const appliedQuery = ref('');
  const historyBusy = ref(false);
  const historyError = ref<string | null>(null);
  let live = true;
  let historyGeneration = 0;

  onBeforeUnmount(() => {
    live = false;
    historyGeneration += 1;
  });

  async function loadHistory(offset: number, query = appliedQuery.value): Promise<void> {
    const version = ++historyGeneration;
    historyBusy.value = true;
    historyError.value = null;
    try {
      const state = await billingApi.state(accountId.value, 25, offset, query);
      if (live && version === historyGeneration && billingState.value) {
        appliedQuery.value = query;
        billingState.value.history = state.history;
      }
    } catch (error) {
      if (live && version === historyGeneration) historyError.value = resolveErrorMessage(error);
    } finally {
      if (live && version === historyGeneration) historyBusy.value = false;
    }
  }

  async function searchHistory(): Promise<void> {
    const query = historyQuery.value.trim();
    if (!/^[0-9a-f-]{0,36}$/i.test(query)) {
      historyError.value = translate('billing.historyQueryInvalid');
      return;
    }
    await loadHistory(0, query);
  }

  function openHistory(item: BillingHistoryItem): void {
    if (item.kind === 'invoice') documents.viewInvoice(item.id);
    else if (item.kind === 'payment') documents.viewPayment(item.id);
    else documents.viewPlanChange(item.id);
  }

  function reset(): void {
    historyGeneration += 1;
    historyQuery.value = '';
    appliedQuery.value = '';
    historyBusy.value = false;
    historyError.value = null;
  }

  return {
    historyQuery,
    appliedQuery,
    historyBusy,
    historyError,
    loadHistory,
    searchHistory,
    openHistory,
    reset,
  };
}
