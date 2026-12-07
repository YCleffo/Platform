import { onBeforeUnmount, ref, type ComputedRef } from 'vue';
import { sessionEpoch } from '@/core/auth/session';
import { SupersededOperationError } from '@/shared/api/errors';
import { useSensitiveAction } from '@/modules/commercial/security/useSensitiveAction';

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
  const actionError = ref<string | null>(null);
  const actionBusy = ref(false);
  const confirmOpen = ref(false);
  const confirmTitle = ref('');
  const confirmDescription = ref('');
  const confirmLabel = ref('');
  const confirmAction = ref<null | (() => Promise<void>)>(null);
  const confirmSuccess = ref<string | undefined>();
  let live = true;
  let actionGeneration = 0;

  const {
    reauthOpen,
    runSensitive,
    onReauthenticated: retryPending,
    cancelPending,
  } = useSensitiveAction((message) => {
    actionError.value = message;
  });

  onBeforeUnmount(() => {
    live = false;
    actionGeneration += 1;
  });

  async function perform(action: () => Promise<void>, successMessage?: string): Promise<void> {
    if (actionBusy.value || reauthOpen.value) return;
    const id = accountId.value;
    const epoch = sessionEpoch.value;
    const generation = ++actionGeneration;
    const current = () =>
      live &&
      id === accountId.value &&
      epoch === sessionEpoch.value &&
      generation === actionGeneration;
    actionBusy.value = true;
    actionError.value = null;
    try {
      await runSensitive(async () => {
        if (!current()) throw new SupersededOperationError();
        await action();
        if (!current()) throw new SupersededOperationError();
        await load();
        if (current() && successMessage !== undefined) showToast(successMessage);
      });
    } finally {
      if (current()) actionBusy.value = false;
    }
  }

  async function onReauthenticated(): Promise<void> {
    const generation = actionGeneration;
    actionBusy.value = true;
    try {
      await retryPending();
    } finally {
      if (live && generation === actionGeneration) actionBusy.value = false;
    }
  }

  function cancelReauth(): void {
    cancelPending();
    actionBusy.value = false;
  }

  function askConfirm(
    title: string,
    description: string,
    label: string,
    action: () => Promise<void>,
    successMessage?: string,
  ): void {
    confirmTitle.value = title;
    confirmDescription.value = description;
    confirmLabel.value = label;
    confirmAction.value = action;
    confirmSuccess.value = successMessage;
    confirmOpen.value = true;
  }

  async function confirm(): Promise<void> {
    const action = confirmAction.value;
    if (action === null) {
      return;
    }
    confirmOpen.value = false;
    await perform(action, confirmSuccess.value);
  }

  function reset(): void {
    actionGeneration += 1;
    actionBusy.value = false;
    actionError.value = null;
    confirmOpen.value = false;
    confirmAction.value = null;
    confirmSuccess.value = undefined;
    cancelPending();
  }

  return {
    actionError,
    actionBusy,
    confirmOpen,
    confirmTitle,
    confirmDescription,
    confirmLabel,
    reauthOpen,
    perform,
    onReauthenticated,
    cancelReauth,
    askConfirm,
    confirm,
    reset,
  };
}
