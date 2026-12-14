import { computed, ref, watch, type ComputedRef, type Ref } from 'vue';
import { chatApi, type ChatMessageSearchHit, type ChatRoomSummary } from './chatApi';
import { useChatPages } from './useChatPages';
import type { ChatContext } from './chatTypes';

export type RoomTab = 'all' | 'unread' | 'group' | 'archived';

const PAGE_SIZE = 50;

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
    { errorLabel: 'roomsUnavailable', onFailure: options.onError },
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
    {
      errorLabel: 'roomsUnavailable',
      onFailure(message, appending) {
        if (appending) options.onError(message);
      },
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
      if (resetting) return;
      rooms.reset();
      void loadRooms();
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
