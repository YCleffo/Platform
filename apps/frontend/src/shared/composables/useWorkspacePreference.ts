import { computed, onScopeDispose, reactive, shallowRef, watch, type Ref } from 'vue';
import { defineStore } from 'pinia';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';

interface PreferenceScope {
  values: Map<string, unknown>;
  pending: Map<string, { value: unknown }>;
  loaded: boolean;
  readFailed: boolean;
  writeErrors: Set<string>;
}

export function createPreferenceStore(
  id: string,
  epoch: Readonly<Ref<number>>,
  api: {
    read: (organization: string | null, signal: AbortSignal) => Promise<[string, unknown][]>;
    save: (
      organization: string | null,
      key: string,
      value: unknown,
      signal: AbortSignal,
    ) => Promise<unknown>;
  },
) {
  return defineStore(id, () => {
    const scopes = reactive(new Map<string | null, PreferenceScope>());
    const reads = new Set<PreferenceScope>();
    const writes = new Map<PreferenceScope, Set<string>>();
    const toast = useToast();
    let session = new AbortController();

    watch(
      epoch,
      () => {
        session.abort();
        session = new AbortController();
        scopes.clear();
        reads.clear();
        writes.clear();
      },
      { flush: 'sync' },
    );

    function scopeFor(organization: string | null): PreferenceScope {
      if (!scopes.has(organization)) {
        scopes.set(organization, {
          values: new Map(),
          pending: new Map(),
          loaded: false,
          readFailed: false,
          writeErrors: new Set(),
        });
      }
      return scopes.get(organization)!;
    }

    function applySnapshot(organization: string | null, values: [string, unknown][]): void {
      const scope = scopeFor(organization);
      for (const [key, value] of values) {
        if (!scope.values.has(key)) scope.values.set(key, value);
      }
      scope.readFailed = false;
      scope.loaded = true;
    }

    async function load(organization: string | null): Promise<void> {
      const scope = scopeFor(organization);
      if (scope.loaded || reads.has(scope)) return;
      const { signal } = session;
      reads.add(scope);
      try {
        const values = await api.read(organization, signal);
        if (signal.aborted) return;
        applySnapshot(organization, values);
      } catch {
        if (!signal.aborted && !scope.loaded) scope.readFailed = true;
      } finally {
        reads.delete(scope);
      }
    }

    async function flush(organization: string | null, scope: PreferenceScope, key: string) {
      const active = writes.get(scope) ?? new Set<string>();
      if (active.has(key)) return;
      active.add(key);
      writes.set(scope, active);
      const { signal } = session;
      try {
        for (
          let change = scope.pending.get(key);
          change && !signal.aborted;
          change = scope.pending.get(key)
        ) {
          try {
            await api.save(organization, key, change.value, signal);
            if (signal.aborted) return;
            scope.values.set(key, change.value);
            scope.writeErrors.delete(key);
          } catch (error) {
            if (signal.aborted) return;
            if (scope.pending.get(key) !== change) continue;
            if (!scope.writeErrors.has(key)) toast.error(resolveErrorMessage(error));
            scope.writeErrors.add(key);
            if (
              error instanceof ApiError &&
              error.status < 500 &&
              ![408, 429].includes(error.status)
            ) {
              scope.pending.delete(key);
            }
            return;
          }
          if (scope.pending.get(key) === change) scope.pending.delete(key);
        }
      } finally {
        active.delete(key);
        if (!active.size && writes.get(scope) === active) writes.delete(scope);
      }
    }

    function set(organization: string | null, key: string, value: unknown): void {
      const scope = scopes.get(organization);
      if (!scope) return;
      scope.pending.set(key, { value });
      void flush(organization, scope, key);
    }

    function retry() {
      for (const [organization, scope] of scopes) {
        if (scope.readFailed) void load(organization);
        for (const key of scope.pending.keys()) void flush(organization, scope, key);
      }
    }
    window.addEventListener('online', retry);
    onScopeDispose(() => {
      session.abort();
      window.removeEventListener('online', retry);
    });

    return { scopes, load, set, applySnapshot };
  });
}

export const useWorkspacePreferences = createPreferenceStore(
  'workspacePreferences',
  coreAdminSessionEpoch,
  {
    async read(organization, signal) {
      const { items } = await workspaceApi.getPreferences(organization, signal);
      return items
        .filter((item) => item.organizationId === organization)
        .map(({ key, value }) => [key, value]);
    },
    save(organization, key, value, signal) {
      return workspaceApi.updatePreferences(
        { key, value, scope: organization === null ? 'global' : 'organization' },
        organization,
        signal,
      );
    },
  },
);

export function useWorkspacePreference<T>(
  key: () => string | undefined,
  decode: (value: unknown) => T,
  organization: () => string | null | undefined = () => null,
  autoLoad?: () => boolean,
) {
  return useAccountPreference(
    useWorkspacePreferences(),
    coreAdminSessionEpoch,
    key,
    decode,
    () => (coreAdminSession.accessToken() ? organization() : undefined),
    autoLoad,
  );
}

export function useAccountPreference<T>(
  store: ReturnType<typeof useWorkspacePreferences>,
  epoch: Readonly<Ref<number>>,
  key: () => string | undefined,
  decode: (value: unknown) => T,
  organization: () => string | null | undefined,
  autoLoad: () => boolean = () => true,
) {
  const scopeId = computed(() => {
    void epoch.value;
    return organization();
  });
  const local = shallowRef<T>();
  watch(
    [scopeId, key, epoch, autoLoad],
    ([id, name, , enabled]) => {
      local.value = undefined;
      if (id !== undefined && name && enabled) void store.load(id);
    },
    { immediate: true, flush: 'sync' },
  );
  const scope = computed(() =>
    scopeId.value === undefined ? undefined : store.scopes.get(scopeId.value),
  );
  const value = computed({
    get: () => {
      const name = key();
      const current = scope.value;
      if (!current || !name) return local.value === undefined ? decode(undefined) : local.value;
      const pending = name && current?.pending.get(name);
      return decode(pending ? pending.value : name ? current?.values.get(name) : undefined);
    },
    set: (next: T) => {
      const id = scopeId.value;
      const name = key();
      if (id === undefined || !name) {
        local.value = next;
        return;
      }
      void store.load(id);
      store.set(id, name, next);
    },
  });
  return {
    value,
    ready: computed(
      () =>
        scopeId.value === undefined || !key() || !!(scope.value?.loaded || scope.value?.readFailed),
    ),
  };
}
