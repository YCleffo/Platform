import { computed, onBeforeUnmount, ref, watch, type ComputedRef } from 'vue';
import { sessionEpoch } from '@/core/auth/session';
import { SupersededOperationError } from '@/shared/api/errors';
import { sensitiveFailure, useSensitiveAction } from '@/shared/composables/useSensitiveAction';
import { resolveErrorMessage } from '@/shared/errors/humanize';

export interface BillingCommandOptions {
  accountId: ComputedRef<string>;
  load: () => Promise<void>;
  showToast: (message: string) => void;
}

/**
 * Single-flight command host for billing mutations. Sensitive actions re-authenticate first and
 * then retry in order; every step is guarded by the account/session generation.
 */
export function useBillingCommand(options: BillingCommandOptions) {
  const { accountId, load, showToast } = options;
  const sensitive = useSensitiveAction();
  const actionBusy = sensitive.busy;
  const actionFailure = computed(() =>
    sensitive.error.value ? sensitiveFailure(sensitive.error.value) : null,
  );
  const actionError = computed(() =>
    sensitive.error.value ? resolveErrorMessage(sensitive.error.value) : null,
  );
  const confirmOpen = ref(false);
  const confirmTitle = ref('');
  const confirmDescription = ref('');
  const confirmLabel = ref('');
  const confirmAction = ref<null | (() => Promise<void>)>(null);
  const confirmSuccess = ref<string | undefined>();
  let live = true;
  let actionGeneration = 0;

  watch([accountId, sessionEpoch], reset, { flush: 'sync' });
  onBeforeUnmount(() => {
    live = false;
    reset();
  });

  async function perform(action: () => Promise<void>, successMessage?: string): Promise<void> {
    if (!live || actionBusy.value || confirmOpen.value || actionFailure.value === 'network') return;
    const id = accountId.value;
    const epoch = sessionEpoch.value;
    const generation = ++actionGeneration;
    const current = () =>
      live &&
      id === accountId.value &&
      epoch === sessionEpoch.value &&
      generation === actionGeneration;
    await sensitive.run(async () => {
      if (!current()) throw new SupersededOperationError();
      await action();
      if (!current()) throw new SupersededOperationError();
      await load();
      if (current() && successMessage !== undefined) showToast(successMessage);
    });
  }

  function askConfirm(
    title: string,
    description: string,
    label: string,
    action: () => Promise<void>,
    successMessage?: string,
  ): void {
    if (!live || actionBusy.value || confirmOpen.value || actionFailure.value === 'network') return;
    confirmTitle.value = title;
    confirmDescription.value = description;
    confirmLabel.value = label;
    confirmAction.value = action;
    confirmSuccess.value = successMessage;
    confirmOpen.value = true;
  }

  async function confirm(): Promise<void> {
    const action = confirmAction.value;
    if (action === null || actionBusy.value || !confirmOpen.value) return;
    const successMessage = confirmSuccess.value;
    confirmAction.value = null;
    confirmSuccess.value = undefined;
    confirmOpen.value = false;
    await perform(action, successMessage);
  }

  function reset(): void {
    actionGeneration += 1;
    confirmOpen.value = false;
    confirmAction.value = null;
    confirmSuccess.value = undefined;
    sensitive.reset();
  }

  return {
    actionError,
    actionFailure,
    actionBusy,
    confirmOpen,
    confirmTitle,
    confirmDescription,
    confirmLabel,
    reauthOpen: sensitive.reauthOpen,
    perform,
    onReauthenticated: sensitive.resume,
    cancelReauth: sensitive.cancel,
    askConfirm,
    confirm,
    clearFailure: () => {
      if (!actionBusy.value) sensitive.reset();
    },
    reset,
  };
}
