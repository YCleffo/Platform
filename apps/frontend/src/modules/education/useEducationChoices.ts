import { computed, ref, shallowRef, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import type { Page } from './educationTypes';
import { useEducationResource } from './resources';
import { useEducationWorkspace } from './workspace';

export function useEducationChoices<T extends { id: string }>(
  load: (org: string, offset: number, signal: AbortSignal, search: string) => Promise<Page<T>>,
  options: {
    context?: () => string | null | undefined;
    enabled: () => boolean;
    searchLimit: number;
  },
) {
  const { enabled, searchLimit } = options;
  const workspace = useEducationWorkspace();
  const scope = computed(() =>
    [
      coreAdminSessionEpoch.value,
      workspace.organizationId,
      workspace.revision,
      options.context?.(),
    ].join(':'),
  );
  const search = ref('');
  const term = computed(() => [...search.value.trim()].slice(0, searchLimit).join(''));
  const query = ref('');
  const offset = ref(0);
  const items = shallowRef<T[]>([]);
  const next = ref<number | null>(null);
  function reset() {
    offset.value = 0;
    items.value = [];
    next.value = null;
  }
  watch(
    [scope, enabled],
    () => {
      search.value = '';
      query.value = '';
      reset();
    },
    { flush: 'sync' },
  );
  watch(
    term,
    (value, _, cleanup) => {
      reset();
      if (!value) {
        query.value = '';
        return;
      }
      const timer = setTimeout(() => {
        query.value = value;
      }, 250);
      cleanup(() => clearTimeout(timer));
    },
    { flush: 'sync' },
  );

  const page = useEducationResource(
    (org, signal) => load(org, offset.value, signal, query.value),
    [scope, offset, query],
    () => enabled() && term.value === query.value,
  );
  watch(
    page.data,
    (value) => {
      if (!value) return;
      const rows = value.offset ? [...items.value, ...value.items] : value.items;
      items.value = [...new Map(rows.map((item) => [item.id, item])).values()];
      next.value = value.nextOffset;
    },
    { flush: 'sync' },
  );
  const loading = computed(() => page.loading.value || term.value !== query.value);
  const hasMore = computed(() => next.value !== null);
  function loadMore() {
    if (!loading.value && next.value !== null && !page.error.value) offset.value = next.value;
  }
  return {
    scope,
    search,
    items,
    loading,
    error: page.error,
    refresh: page.refresh,
    hasMore,
    loadMore,
  };
}
