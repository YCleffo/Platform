import { computed, ref, watch, type ComputedRef, type Ref } from 'vue';
import { chatApi, type ChatMessageSearchHit, type ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';
import type { ChatContext } from './chatTypes';

export type RoomTab = 'all' | 'unread' | 'group' | 'archived';

const ROOM_PAGE_SIZE = 50;
const SEARCH_PAGE_SIZE = 50;

export function useChatRoomList(options: {
  organizationId: Ref<string>;
  context: ComputedRef<ChatContext | undefined>;
  onError: (message: string) => void;
}) {
  const rooms = ref<ChatRoomSummary[]>([]);
  const roomsLoading = ref(false);
  const roomsError = ref('');
  const hasMoreRooms = ref(false);
  const loadingMoreRooms = ref(false);
  const tab = ref<RoomTab>('all');
  const searchQuery = ref('');
  const searchResults = ref<ChatMessageSearchHit[]>([]);
  const searchLoading = ref(false);
  const searchLoadingMore = ref(false);
  const searchError = ref('');
  const searchHasMore = ref(false);

  let listGeneration = 0;
  let searchGeneration = 0;
  let refreshTimer: ReturnType<typeof setTimeout> | null = null;
  let searchTimer: ReturnType<typeof setTimeout> | null = null;
  let listController: AbortController | null = null;
  let listMoreController: AbortController | null = null;
  let searchController: AbortController | null = null;
  let searchMoreController: AbortController | null = null;
  let resetting = false;

  const showSearchEmpty = computed(
    () =>
      searchQuery.value.trim().length >= 2 &&
      !searchLoading.value &&
      !searchError.value &&
      searchResults.value.length === 0,
  );

  async function loadRooms(): Promise<void> {
    const organization = options.organizationId.value;
    if (!organization) return;
    listController?.abort();
    listMoreController?.abort();
    const controller = new AbortController();
    listController = controller;
    const generation = ++listGeneration;
    roomsLoading.value = true;
    roomsError.value = '';
    try {
      const res = await chatApi.listRooms(organization, {
        tab: tab.value,
        q: searchQuery.value.trim() || undefined,
        contextType: options.context.value?.type,
        contextId: options.context.value?.id,
        limit: ROOM_PAGE_SIZE,
        signal: controller.signal,
      });
      if (
        controller.signal.aborted ||
        generation !== listGeneration ||
        organization !== options.organizationId.value
      )
        return;
      rooms.value = res.items;
      hasMoreRooms.value = res.hasMore;
    } catch {
      if (controller.signal.aborted || generation !== listGeneration) return;
      roomsError.value = chatT('roomsUnavailable');
      options.onError(chatT('roomsUnavailable'));
      if (rooms.value.length === 0) hasMoreRooms.value = false;
    } finally {
      if (generation === listGeneration) {
        roomsLoading.value = false;
        if (listController === controller) listController = null;
      }
    }
  }

  async function loadMoreRooms(): Promise<void> {
    if (roomsLoading.value || loadingMoreRooms.value || !hasMoreRooms.value) return;
    const organization = options.organizationId.value;
    if (!organization) return;
    const generation = listGeneration;
    const controller = new AbortController();
    listMoreController = controller;
    loadingMoreRooms.value = true;
    try {
      const res = await chatApi.listRooms(organization, {
        tab: tab.value,
        q: searchQuery.value.trim() || undefined,
        contextType: options.context.value?.type,
        contextId: options.context.value?.id,
        limit: ROOM_PAGE_SIZE,
        offset: rooms.value.length,
        signal: controller.signal,
      });
      if (
        controller.signal.aborted ||
        generation !== listGeneration ||
        organization !== options.organizationId.value
      )
        return;
      const known = new Set(rooms.value.map((room) => room.id));
      rooms.value = [...rooms.value, ...res.items.filter((room) => !known.has(room.id))];
      hasMoreRooms.value = res.hasMore;
    } catch {
      if (!controller.signal.aborted && generation === listGeneration) {
        options.onError(chatT('roomsUnavailable'));
      }
    } finally {
      if (generation === listGeneration) loadingMoreRooms.value = false;
      if (listMoreController === controller) listMoreController = null;
    }
  }

  function scheduleRoomListRefresh(): void {
    if (refreshTimer) return;
    refreshTimer = setTimeout(() => {
      refreshTimer = null;
      void loadRooms();
    }, 100);
  }

  function reset(): void {
    listGeneration++;
    searchGeneration++;
    listController?.abort();
    listMoreController?.abort();
    searchController?.abort();
    searchMoreController?.abort();
    listController = null;
    listMoreController = null;
    searchController = null;
    searchMoreController = null;
    if (refreshTimer) {
      clearTimeout(refreshTimer);
      refreshTimer = null;
    }
    if (searchTimer) {
      clearTimeout(searchTimer);
      searchTimer = null;
    }
    rooms.value = [];
    roomsLoading.value = false;
    roomsError.value = '';
    hasMoreRooms.value = false;
    loadingMoreRooms.value = false;
    resetting = true;
    tab.value = 'all';
    searchQuery.value = '';
    resetting = false;
    searchResults.value = [];
    searchError.value = '';
    searchHasMore.value = false;
    searchLoading.value = false;
    searchLoadingMore.value = false;
  }

  function cleanup(): void {
    reset();
  }

  function cancelSearch(): void {
    searchController?.abort();
    searchMoreController?.abort();
    searchController = null;
    searchMoreController = null;
    searchGeneration += 1;
    searchLoading.value = false;
    searchLoadingMore.value = false;
  }

  async function runSearch(value: string): Promise<void> {
    const organization = options.organizationId.value;
    if (!organization) return;
    cancelSearch();
    const controller = new AbortController();
    searchController = controller;
    const generation = searchGeneration;
    searchLoading.value = true;
    try {
      const result = await chatApi.searchMessages(
        organization,
        value,
        undefined,
        options.context.value,
        { limit: SEARCH_PAGE_SIZE, signal: controller.signal },
      );
      if (
        controller.signal.aborted ||
        generation !== searchGeneration ||
        value !== searchQuery.value ||
        organization !== options.organizationId.value
      )
        return;
      searchResults.value = result.items;
      searchHasMore.value = result.hasMore;
    } catch {
      if (controller.signal.aborted || generation !== searchGeneration) return;
      searchResults.value = [];
      searchHasMore.value = false;
      searchError.value = chatT('roomsUnavailable');
    } finally {
      if (generation === searchGeneration) {
        searchLoading.value = false;
        if (searchController === controller) searchController = null;
      }
    }
  }

  async function loadMoreSearchResults(): Promise<void> {
    const value = searchQuery.value.trim();
    const organization = options.organizationId.value;
    if (
      searchLoading.value ||
      searchLoadingMore.value ||
      !searchHasMore.value ||
      value.length < 2 ||
      !organization
    )
      return;
    const generation = searchGeneration;
    const controller = new AbortController();
    searchMoreController = controller;
    searchLoadingMore.value = true;
    try {
      const result = await chatApi.searchMessages(
        organization,
        value,
        undefined,
        options.context.value,
        { limit: SEARCH_PAGE_SIZE, offset: searchResults.value.length, signal: controller.signal },
      );
      if (
        controller.signal.aborted ||
        generation !== searchGeneration ||
        value !== searchQuery.value ||
        organization !== options.organizationId.value
      )
        return;
      const known = new Set(searchResults.value.map((hit) => hit.id));
      searchResults.value = [
        ...searchResults.value,
        ...result.items.filter((hit) => !known.has(hit.id)),
      ];
      searchHasMore.value = result.hasMore;
    } catch {
      if (!controller.signal.aborted && generation === searchGeneration) {
        options.onError(chatT('roomsUnavailable'));
      }
    } finally {
      if (generation === searchGeneration) searchLoadingMore.value = false;
      if (searchMoreController === controller) searchMoreController = null;
    }
  }

  watch(
    tab,
    () => {
      if (!resetting) void loadRooms();
    },
    { flush: 'sync' },
  );

  watch(searchQuery, (value) => {
    if (resetting) return;
    if (searchTimer) clearTimeout(searchTimer);
    cancelSearch();
    searchResults.value = [];
    searchError.value = '';
    searchHasMore.value = false;
    searchLoading.value = value.trim().length >= 2;
    searchTimer = setTimeout(() => {
      searchTimer = null;
      void loadRooms();
      const trimmed = value.trim();
      if (trimmed.length >= 2 && options.organizationId.value) {
        void runSearch(trimmed);
      }
    }, 300);
  }, { flush: 'sync' });

  return {
    rooms,
    roomsLoading,
    roomsError,
    hasMoreRooms,
    loadingMoreRooms,
    tab,
    searchQuery,
    searchResults,
    searchLoading,
    searchLoadingMore,
    searchError,
    searchHasMore,
    showSearchEmpty,
    loadRooms,
    loadMoreRooms,
    loadMoreSearchResults,
    scheduleRoomListRefresh,
    reset,
    cleanup,
  };
}
