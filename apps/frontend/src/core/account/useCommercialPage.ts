import { computed, ref, watch, type Ref } from 'vue';
import { useCommercialSessionRead } from '@/core/auth/useCommercialSessionRead';

interface CommercialPage<Item> {
  items: Item[];
  total: number;
  limit: number;
  offset: number;
}

export function useCommercialPage<Item>(
  request: (limit: number, offset: number, signal: AbortSignal) => Promise<CommercialPage<Item>>,
  scope?: { enabled: Ref<boolean>; accountId?: Ref<string> },
) {
  const defaultLimit = 20;
  const { data, load, clear, ...state } = useCommercialSessionRead(
    (signal, limit: number, offset: number) => request(limit, offset, signal),
  );
  const items = computed(() => data.value?.items ?? []);
  const total = computed(() => data.value?.total ?? 0);
  const limit = computed(() => data.value?.limit ?? defaultLimit);
  const offset = computed(() => data.value?.offset ?? 0);

  async function loadPage(nextOffset: number = offset.value): Promise<void> {
    if (scope?.enabled.value === false) return;
    await load(limit.value, nextOffset);
  }

  if (scope) {
    const sources = scope.accountId ? [scope.accountId, scope.enabled] : [scope.enabled];
    const revision = ref(0);
    watch(
      sources,
      () => {
        clear();
        revision.value += 1;
      },
      { flush: 'sync' },
    );
    watch(revision, () => void loadPage(0), { immediate: true });
  }

  return { ...state, items, total, limit, offset, loadPage, clear };
}
