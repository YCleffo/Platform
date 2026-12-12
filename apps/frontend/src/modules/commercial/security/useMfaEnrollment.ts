import { getCurrentScope, onScopeDispose, ref, watch } from 'vue';
import { commercialAuth } from '@/core/api';
import { sessionEpoch } from '@/core/auth/session';
import { RequestAbortedError } from '@/shared/api/errors';
import type { TotpSetup } from '@/shared/types';

/**
 * One-time TOTP enrollment state. The secret and recovery codes live only in memory
 * and are cleared by reset()/on dialog close.
 */
export function useMfaEnrollment() {
  const setup = ref<TotpSetup | null>(null);
  const recoveryCodes = ref<string[]>([]);
  const loading = ref(false);
  const error = ref<unknown>(null);

  let requestId = 0;

  async function run<Result>(
    request: () => Promise<Result>,
    apply: (result: Result) => void,
  ): Promise<boolean> {
    if (loading.value) return false;
    const id = ++requestId;
    loading.value = true;
    error.value = null;
    try {
      const result = await request();
      if (id !== requestId) return false;
      apply(result);
      return true;
    } catch (failure) {
      if (id !== requestId || failure instanceof RequestAbortedError) {
        return false;
      }
      error.value = failure;
      throw failure;
    } finally {
      if (id === requestId) {
        loading.value = false;
      }
    }
  }

  function begin(): Promise<boolean> {
    return run(() => commercialAuth.beginTotpSetup(), (result) => {
      setup.value = result;
    });
  }

  function confirm(code: string): Promise<boolean> {
    const current = setup.value;
    if (current === null) return Promise.resolve(false);
    return run(
      () => commercialAuth.confirmTotpSetup(current.factor_id, code),
      (result) => {
        recoveryCodes.value = result.recovery_codes;
        // The secret and otpauth URI must not outlive the confirmation step.
        setup.value = null;
      },
    );
  }

  function reset(): void {
    requestId += 1;
    setup.value = null;
    recoveryCodes.value = [];
    error.value = null;
    loading.value = false;
  }

  watch(sessionEpoch, reset, { flush: 'sync' });
  if (getCurrentScope()) onScopeDispose(reset);

  return { setup, recoveryCodes, loading, error, begin, confirm, reset };
}
