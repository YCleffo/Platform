import { computed, getCurrentScope, onScopeDispose, ref, shallowRef, watch } from 'vue';
import { sessionEpoch } from './session';
import { RequestAbortedError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';

/** Read private Commercial data for the current session and caller context. */
export function useCommercialSessionRead<Result, Args extends unknown[]>(
  request: (signal: AbortSignal, ...args: Args) => Promise<Result>,
) {
  const data = shallowRef<Result | null>(null);
  const loading = ref(false);
  const error = shallowRef<unknown>(null);
  const errorMessage = computed(() =>
    error.value === null ? null : resolveErrorMessage(error.value),
  );
  let active: AbortController | undefined;
  let disposed = false;

  function clear(): void {
    const previous = active;
    active = undefined;
    previous?.abort();
    data.value = null;
    error.value = null;
    loading.value = false;
  }

  watch(sessionEpoch, clear, { flush: 'sync' });
  if (getCurrentScope()) {
    onScopeDispose(() => {
      disposed = true;
      clear();
    });
  }

  async function load(...args: Args): Promise<void> {
    if (disposed) return;
    const previous = active;
    const controller = new AbortController();
    active = controller;
    previous?.abort();
    loading.value = true;
    error.value = null;
    try {
      const result = await request(controller.signal, ...args);
      if (active === controller) data.value = result;
    } catch (failure) {
      if (active === controller && !(failure instanceof RequestAbortedError)) {
        error.value = failure;
      }
    } finally {
      if (active === controller) {
        active = undefined;
        loading.value = false;
      }
    }
  }

  return { data, loading, error, errorMessage, load, clear };
}
