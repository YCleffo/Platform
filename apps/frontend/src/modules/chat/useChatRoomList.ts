import { computed, ref, watch, type ComputedRef, type Ref } from 'vue';
import { chatApi, type ChatMessageSearchHit, type ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';
import type { ChatContext } from './chatTypes';

export type RoomTab = 'all' | 'unread' | 'group' | 'archived';

export function useChatRoomList(options: {
  organizationId: Ref<string>;
  context: ComputedRef<ChatContext | undefined>;
  onError: (message: string) => void;
}) {
  const rooms = ref<ChatRoomSummary[]>([]);
  const roomsLoading = ref(false);
  const tab = ref<RoomTab>('all');
  const searchQuery = ref('');
  const searchResults = ref<ChatMessageSearchHit[]>([]);
  const searchLoading = ref(false);

  let listGeneration = 0;
  let refreshTimer: ReturnType<typeof setTimeout> | null = null;
  let searchTimer: ReturnType<typeof setTimeout> | null = null;

  const showSearchEmpty = computed(
    () =>
      searchQuery.value.trim().length >= 2 &&
      !searchLoading.value &&
      searchResults.value.length === 0,
  );

  async function loadRooms(): Promise<void> {
    const organization = options.organizationId.value;
    if (!organization) return;
    const generation = ++listGeneration;
    roomsLoading.value = true;
    try {
      const res = await chatApi.listRooms(organization, {
        tab: tab.value,
        q: searchQuery.value.trim() || undefined,
        contextType: options.context.value?.type,
        contextId: options.context.value?.id,
      });
      if (generation !== listGeneration || organization !== options.organizationId.value) return;
      rooms.value = res.items;
    } catch (error) {
      if (generation === listGeneration) {
        options.onError(error instanceof Error ? error.message : chatT('roomsUnavailable'));
      }
    } finally {
      if (generation === listGeneration) roomsLoading.value = false;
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
    if (refreshTimer) {
      clearTimeout(refreshTimer);
      refreshTimer = null;
    }
    rooms.value = [];
    searchResults.value = [];
  }

  function cleanup(): void {
    listGeneration++;
    if (refreshTimer) clearTimeout(refreshTimer);
    if (searchTimer) clearTimeout(searchTimer);
    refreshTimer = null;
    searchTimer = null;
  }

  watch(tab, () => {
    void loadRooms();
  });

  watch(searchQuery, (value) => {
    if (searchTimer) clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
      void loadRooms();
      if (value.trim().length >= 2 && options.organizationId.value) {
        searchLoading.value = true;
        void chatApi
          .searchMessages(
            options.organizationId.value,
            value.trim(),
            undefined,
            options.context.value,
          )
          .then((result) => {
            if (value === searchQuery.value) searchResults.value = result.items;
          })
          .catch(() => {
            if (value === searchQuery.value) searchResults.value = [];
          })
          .finally(() => {
            if (value === searchQuery.value) searchLoading.value = false;
          });
      } else {
        searchResults.value = [];
        searchLoading.value = false;
      }
    }, 300);
  });

  return {
    rooms,
    roomsLoading,
    tab,
    searchQuery,
    searchResults,
    searchLoading,
    showSearchEmpty,
    loadRooms,
    scheduleRoomListRefresh,
    reset,
    cleanup,
  };
}
