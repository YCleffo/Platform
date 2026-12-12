import { getCurrentScope, onScopeDispose, ref, watch, type WatchSource } from 'vue';
import {
  ApiError,
  ApiResponseError,
  NetworkError,
  RequestAbortedError,
  SupersededOperationError,
} from '@/shared/api/errors';

const STEP_UP_CODES = new Set(['recent_authentication_required', 'recent_mfa_required']);

export function sensitiveFailure(failure: unknown) {
  if (failure instanceof RequestAbortedError || failure instanceof SupersededOperationError)
    return 'cancelled';
  if (failure instanceof NetworkError || failure instanceof ApiResponseError) return 'network';
  if (failure instanceof ApiError && failure.code === 'mfa_enrollment_required')
    return 'enrollment';
  if (failure instanceof ApiError && STEP_UP_CODES.has(failure.code)) return 'step-up';
  if (failure instanceof ApiError && [502, 504].includes(failure.status)) return 'network';
  return 'domain';
}

interface PendingAction {
  action: () => Promise<void>;
  resolve: (completed: boolean) => void;
}

/**
 * Runs a sensitive action and transparently requests a recent-auth step-up once.
 * The caller renders <ReauthenticateDialog v-model="reauthOpen" @authenticated="resume" @cancelled="cancel" />.
 * Scope changes discard a pending step-up. Use the action's assertion after async work
 * before applying results to the current UI.
 */
export function useSensitiveAction(invalidateOn: WatchSource[] = []) {
  const reauthOpen = ref(false);
  const busy = ref(false);
  const error = ref<unknown>(null);
  const needsMfaEnrollment = ref(false);
  let pending: PendingAction | null = null;
  let generation = 0;
  let disposed = false;

  if (invalidateOn.length) watch(invalidateOn, reset, { flush: 'sync' });
  if (getCurrentScope()) {
    onScopeDispose(() => {
      disposed = true;
      reset();
    });
  }

  function recordFailure(failure: unknown): void {
    const kind = sensitiveFailure(failure);
    needsMfaEnrollment.value = kind === 'enrollment';
    error.value = kind === 'cancelled' ? null : failure;
  }

  async function run(action: (assertCurrent: () => void) => Promise<void>): Promise<boolean> {
    if (busy.value || disposed) {
      return false;
    }
    busy.value = true;
    const current = ++generation;
    function assertCurrent(): void {
      if (current !== generation) throw new SupersededOperationError();
    }
    const execute = () => {
      assertCurrent();
      return action(assertCurrent);
    };
    error.value = null;
    needsMfaEnrollment.value = false;
    try {
      try {
        await execute();
        return current === generation;
      } catch (failure) {
        if (current !== generation) return false;
        if (sensitiveFailure(failure) === 'step-up') {
          return await new Promise<boolean>((resolve) => {
            pending = { action: execute, resolve };
            reauthOpen.value = true;
          });
        }
        recordFailure(failure);
        return false;
      }
    } finally {
      if (current === generation) busy.value = false;
    }
  }

  async function resume(): Promise<void> {
    const current = pending;
    pending = null;
    reauthOpen.value = false;
    if (current === null) {
      return;
    }
    const started = generation;
    busy.value = true;
    error.value = null;
    needsMfaEnrollment.value = false;
    try {
      await current.action();
      current.resolve(started === generation);
    } catch (failure) {
      if (started === generation) recordFailure(failure);
      current.resolve(false);
    } finally {
      if (started === generation) busy.value = false;
    }
  }

  function cancel(): void {
    reauthOpen.value = false;
    const current = pending;
    pending = null;
    current?.resolve(false);
  }

  function reset(): void {
    generation += 1;
    cancel();
    busy.value = false;
    error.value = null;
    needsMfaEnrollment.value = false;
  }

  return { run, resume, cancel, reset, reauthOpen, busy, error, needsMfaEnrollment };
}
