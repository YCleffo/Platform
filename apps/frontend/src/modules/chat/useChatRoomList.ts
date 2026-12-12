import { computed, ref, watch, type ComputedRef, type Ref } from 'vue';
import { chatApi, type ChatMessageSearchHit, type ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';
import type { ChatContext } from './chatTypes';

export type RoomTab = 'all' | 'unread' | 'group' | 'archived';

const PAGE_SIZE = 50;

interface ChatPage<T> {
  items: T[];
  hasMore: boolean;
  offset: number;
}

function useChatPages<T extends { id: string }>(
  scopeKey: () => string | null,
  fetchPage: (offset: number, signal: AbortSignal) => Promise<ChatPage<T>>,
  onFailure: (message: string, appending: boolean) => void,
) {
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
    if (!appending) {
      error.value = '';
      if (scope !== loadedScope) hasMore.value = false;
    }
    const offset = appending ? nextOffset : 0;

    try {
      const page = await fetchPage(offset, request.signal);
      if (request.signal.aborted || scope !== scopeKey()) return;
      const merged = new Map((appending ? items.value : []).map((item) => [item.id, item]));
      for (const item of page.items) {
        if (!merged.has(item.id)) merged.set(item.id, item);
      }
      items.value = [...merged.values()];
      loadedScope = scope;
      nextOffset = page.offset + page.items.length;
      hasMore.value = page.hasMore && nextOffset > offset;
    } catch {
      if (request.signal.aborted || scope !== scopeKey()) return;
      const message = chatT('roomsUnavailable');
      if (!appending) error.value = message;
      onFailure(message, appending);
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

export function useChatRoomList(options: {
  organizationId: Ref<string>;
  context: ComputedRef<ChatContext | undefined>;
  onError: (message: string) => void;
}) {
  const tab = ref<RoomTab>('all');
  const searchQuery = ref('');
  const query = computed(() => searchQuery.value.trim());
  const searchScheduled = ref(false);
  let refreshTimer: ReturnType<typeof setTimeout> | undefined;
  let searchTimer: ReturnType<typeof setTimeout> | undefined;
  let resetting = false;

  const contextScope = computed(() => {
    const organization = options.organizationId.value;
    const context = options.context.value;
    return organization ? [organization, context?.type, context?.id] : null;
  });
  const rooms = useChatPages<ChatRoomSummary>(
    () => contextScope.value && JSON.stringify([...contextScope.value, tab.value, query.value]),
    (offset, signal) =>
      chatApi.listRooms(options.organizationId.value, {
        tab: tab.value,
        q: query.value || undefined,
        contextType: options.context.value?.type,
        contextId: options.context.value?.id,
        limit: PAGE_SIZE,
        offset,
        signal,
      }),
    options.onError,
  );
  const messages = useChatPages<ChatMessageSearchHit>(
    () =>
      contextScope.value && query.value.length >= 2
        ? JSON.stringify([...contextScope.value, query.value])
        : null,
    (offset, signal) =>
      chatApi.searchMessages(
        options.organizationId.value,
        query.value,
        undefined,
        options.context.value,
        { limit: PAGE_SIZE, offset, signal },
      ),
    (message, appending) => {
      if (appending) options.onError(message);
    },
  );
  const searchLoading = computed(() => searchScheduled.value || messages.loading.value);
  const showSearchEmpty = computed(
    () =>
      Boolean(contextScope.value) &&
      query.value.length >= 2 &&
      !searchLoading.value &&
      !messages.error.value &&
      messages.items.value.length === 0,
  );

  function loadRooms(): Promise<void> {
    return rooms.load();
  }

  function scheduleRoomListRefresh(): void {
    if (refreshTimer !== undefined) return;
    refreshTimer = setTimeout(() => {
      refreshTimer = undefined;
      void loadRooms();
    }, 100);
  }

  function reset(): void {
    clearTimeout(refreshTimer);
    clearTimeout(searchTimer);
    refreshTimer = undefined;
    searchTimer = undefined;
    searchScheduled.value = false;
    rooms.reset();
    messages.reset();
    resetting = true;
    tab.value = 'all';
    searchQuery.value = '';
    resetting = false;
  }

  watch(
    tab,
    () => {
      if (!resetting) void loadRooms();
    },
    { flush: 'sync' },
  );

  watch(
    query,
    (value) => {
      if (resetting) return;
      clearTimeout(searchTimer);
      messages.reset();
      searchScheduled.value = value.length >= 2 && Boolean(contextScope.value);
      searchTimer = setTimeout(() => {
        searchTimer = undefined;
        searchScheduled.value = false;
        void loadRooms();
        void messages.load();
      }, 300);
    },
    { flush: 'sync' },
  );

  return {
    rooms: rooms.items,
    roomsLoading: rooms.loading,
    roomsError: rooms.error,
    hasMoreRooms: rooms.hasMore,
    loadingMoreRooms: rooms.loadingMore,
    tab,
    searchQuery,
    searchResults: messages.items,
    searchLoading,
    searchLoadingMore: messages.loadingMore,
    searchError: messages.error,
    searchHasMore: messages.hasMore,
    showSearchEmpty,
    loadRooms,
    loadMoreRooms: () => rooms.load(true),
    loadMoreSearchResults: () => messages.load(true),
    scheduleRoomListRefresh,
    reset,
    cleanup: reset,
  };
}
