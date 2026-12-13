import { ref, type Ref } from 'vue';
import { chatT } from './chatI18n';
interface ChatPage<T> {
  items: T[];
  hasMore: boolean;
  offset: number;
}

export function useChatPages<T extends { id: string }>(
  scopeKey: () => string | null,
  fetchPage: (offset: number, signal: AbortSignal) => Promise<ChatPage<T>>,
  options: {
    errorLabel: Parameters<typeof chatT>[0];
    onFailure?: (message: string, appending: boolean) => void;
    itemKey?: (item: T) => string;
  },
) {
  const itemKey = options.itemKey ?? ((item: T) => item.id);
  const items: Ref<T[]> = ref([]);
  const loading = ref(false);
  const loadingMore = ref(false);
  const error = ref('');
  const hasMore = ref(false);
  let pending: AbortController | undefined;
  let loadedScope: string | null = null;
  let nextOffset = 0;

  async function load(appending = false): Promise<void> {
    const scope = scopeKey();
    if (!scope) return;
    if (appending && (pending || !hasMore.value || scope !== loadedScope)) return;

    pending?.abort();
    const request = new AbortController();
    pending = request;
    loading.value = !appending;
    loadingMore.value = appending;
    error.value = '';
    if (scope !== loadedScope) hasMore.value = false;
    const offset = appending ? nextOffset : 0;

    try {
      const page = await fetchPage(offset, request.signal);
      if (request.signal.aborted || scope !== scopeKey()) return;
      const merged = new Map((appending ? items.value : []).map((item) => [itemKey(item), item]));
      for (const item of page.items) {
        const key = itemKey(item);
        if (!merged.has(key)) merged.set(key, item);
      }
      items.value = [...merged.values()];
      loadedScope = scope;
      nextOffset = page.offset + page.items.length;
      hasMore.value = page.hasMore && nextOffset > offset;
    } catch {
      if (request.signal.aborted || scope !== scopeKey()) return;
      const message = chatT(options.errorLabel);
      if (!appending || !options.onFailure) error.value = message;
      options.onFailure?.(message, appending);
    } finally {
      if (pending === request) {
        pending = undefined;
        loading.value = false;
        loadingMore.value = false;
      }
    }
  }

  function reset(): void {
    pending?.abort();
    pending = undefined;
    loadedScope = null;
    nextOffset = 0;
    items.value = [];
    error.value = '';
    hasMore.value = false;
    loading.value = false;
    loadingMore.value = false;
  }

  return { items, loading, loadingMore, error, hasMore, load, reset };
}
