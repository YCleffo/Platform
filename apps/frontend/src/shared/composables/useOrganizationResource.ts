import {
  hasInjectionContext,
  inject,
  onScopeDispose,
  ref,
  shallowRef,
  watch,
  type WatchSource,
} from 'vue';
import { matchedRouteKey } from 'vue-router';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import {
  isMutationOutcomeUnknown,
  ApiError,
  RequestAbortedError,
  SupersededOperationError,
} from '@/shared/api/errors';

// RouterView reuses one component across distinct records, e.g. the lesson tabs.
// Stop reads only when this outlet switches views, before old watchers see unrelated ids.
export function useResourceRouteActive() {
  const matched = hasInjectionContext() ? inject(matchedRouteKey, undefined) : undefined;
  const view = matched?.value?.components?.default;
  return () => !view || matched?.value?.components?.default === view;
}

export function useOrganizationResource<T>(
  organization: () => string,
  load: (org: string, signal: AbortSignal) => Promise<T>,
  dependencies: WatchSource[] = [],
) {
  const data = shallowRef<T | null>(null),
    loading = ref(false),
    error = shallowRef<unknown>(null);
  const active = useResourceRouteActive();
  let generation = 0,
    controller: AbortController | null = null;
  async function read(keepCurrent: boolean): Promise<void> {
    controller?.abort();
    controller = new AbortController();
    const signal = controller.signal;
    const org = organization(),
      epoch = coreAdminSession.epoch(),
      version = ++generation;
    if (!keepCurrent) data.value = null;
    error.value = null;
    loading.value = !!org && !!coreAdminSession.accessToken() && active();
    if (!loading.value) {
      data.value = null;
      return;
    }
    const current = () =>
      !signal.aborted &&
      generation === version &&
      organization() === org &&
      coreAdminSession.epoch() === epoch &&
      !!coreAdminSession.accessToken();
    try {
      const value = await load(org, signal);
      if (current()) data.value = value;
    } catch (failure) {
      if (
        current() &&
        !(failure instanceof RequestAbortedError) &&
        !(failure instanceof SupersededOperationError)
      ) {
        if (failure instanceof ApiError && [401, 403, 404, 410].includes(failure.status))
          data.value = null;
        error.value = failure;
      }
    } finally {
      if (current()) loading.value = false;
    }
  }
  const refresh = () => read(false);
  // Only an explicit refresh in the current scope may retain a live editor.
  // Reactive changes to the identity, route or dependencies always clear it.
  const revalidate = () => read(true);
  watch(
    [organization, coreAdminSessionEpoch, active, ...dependencies],
    () => {
      void refresh();
    },
    { immediate: true, flush: 'sync' },
  );
  onScopeDispose(() => {
    generation++;
    controller?.abort();
  });
  return { data, loading, error, refresh, revalidate };
}
export function useOrganizationMutation(
  organization: () => string,
  identity: WatchSource = () => '',
  hooks: {
    onForbidden?: (error: ApiError) => void;
    onSettled?: (started: number) => void;
  } = {},
) {
  const busy = ref(false),
    error = shallowRef<unknown>(null),
    uncertain = ref(false);
  let generation = 0,
    active = true;
  watch(
    [organization, identity, coreAdminSessionEpoch],
    () => {
      generation++;
      busy.value = false;
      error.value = null;
      uncertain.value = false;
    },
    { flush: 'sync' },
  );
  onScopeDispose(() => {
    active = false;
    generation++;
  });
  async function run<T>(
    action: () => Promise<T>,
    accept: (result: T) => unknown | Promise<unknown>,
  ): Promise<void> {
    if (!active || busy.value || uncertain.value) return;
    const started = performance.now();
    const version = generation;
    busy.value = true;
    error.value = null;
    const current = () => active && generation === version;
    try {
      const result = await action();
      if (current()) await accept(result);
    } catch (failure) {
      if (current() && !(failure instanceof SupersededOperationError)) {
        error.value = failure;
        uncertain.value = isMutationOutcomeUnknown(failure);
        if (failure instanceof ApiError && failure.status === 403) hooks.onForbidden?.(failure);
      }
    } finally {
      hooks.onSettled?.(started);
      if (current()) busy.value = false;
    }
  }
  return { busy, error, uncertain, run };
}
