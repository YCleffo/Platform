<script setup lang="ts">
import { computed } from 'vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { AppIcon } from '@/shared/ui/icons';
import type { ChatMessageSearchHit, ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';
import ChatMessageSearchResults from './ChatMessageSearchResults.vue';
import { isRoomMuted, kindLabel, roomTypeLabel, wsStatusLabel } from './chatLabels';

defineProps<{
  headingLevel: 1 | 2;
  rooms: ChatRoomSummary[];
  activeRoomId: string;
  roomsLoading: boolean;
  roomsError: string;
  hasMoreRooms: boolean;
  loadingMoreRooms: boolean;
  tab: 'all' | 'unread' | 'group' | 'archived';
  searchQuery: string;
  searchResults: ChatMessageSearchHit[];
  searchLoading: boolean;
  searchLoadingMore: boolean;
  searchHasMore: boolean;
  searchError: string;
  showSearchEmpty: boolean;
  wsStatus: 'disconnected' | 'connecting' | 'connected';
  formatTime: (value: string | null | undefined) => string;
}>();

const emit = defineEmits<{
  'update:tab': [value: 'all' | 'unread' | 'group' | 'archived'];
  'update:searchQuery': [value: string];
  'new-chat': [];
  'open-room': [roomId: string];
  jump: [roomId: string, messageId: string];
  'load-more-rooms': [];
  'load-more-search': [];
  'retry-rooms': [];
}>();

const tabItems = computed<AppTabItem[]>(() => [
  { value: 'all', label: chatT('tabAll') },
  { value: 'unread', label: chatT('tabUnread') },
  { value: 'group', label: chatT('tabGroups') },
  { value: 'archived', label: chatT('tabArchived') },
]);

function selectTab(value: string): void {
  emit('update:tab', value as 'all' | 'unread' | 'group' | 'archived');
}

function onSearchInput(value: string | number): void {
  emit('update:searchQuery', value === undefined || value === null ? '' : String(value));
}

function roomPreview(room: ChatRoomSummary): string {
  if (room.draftText) return room.draftText;
  if (room.lastMessageBody) return room.lastMessageBody;
  if (room.lastMessageKind) return kindLabel(room.lastMessageKind);
  return roomTypeLabel(room.roomType);
}
</script>

<template>
  <aside class="uchat__sidebar">
    <AppPageHeader
      class="uchat__sidebar-top"
      :title="chatT('title')"
      title-class="uchat__title"
      :heading-level="headingLevel"
      size="m"
    >
      <template #status>
        <span class="uchat__ws-pill">
          <span
            class="uchat__dot"
            :class="{
              'uchat__dot--online': wsStatus === 'connected',
              'uchat__dot--connecting': wsStatus === 'connecting',
            }"
          />
          {{ wsStatusLabel(wsStatus) }}
        </span>
      </template>
      <template #actions>
        <AppButton
          size="s"
          variant="primary"
          @click="emit('new-chat')"
        >
          {{ chatT('newChat') }}
        </AppButton>
      </template>
    </AppPageHeader>

    <div class="uchat__search">
      <AppSearchField
        id="uchat-search"
        :model-value="searchQuery"
        :label="chatT('searchPlaceholder')"
        size="s"
        :placeholder="chatT('searchPlaceholder')"
        @update:model-value="onSearchInput"
      />
    </div>

    <AppTabs
      :model-value="tab"
      :items="tabItems"
      :label="chatT('title')"
      size="s"
      @update:model-value="selectTab"
    />

    <ChatMessageSearchResults
      :items="searchResults"
      :loading="searchLoading"
      :loading-more="searchLoadingMore"
      :has-more="searchHasMore"
      :error="searchError"
      :empty="showSearchEmpty"
      @jump="(roomId, messageId) => emit('jump', roomId, messageId)"
      @load-more="emit('load-more-search')"
    />

    <ul class="uchat__rooms app-scroll-surface">
      <li
        v-if="roomsLoading && rooms.length === 0"
        class="uchat__empty"
        role="status"
      >
        {{ chatT('loadingRooms') }}
      </li>
      <li
        v-else-if="roomsError && rooms.length === 0"
        class="uchat__empty"
        role="alert"
      >
        {{ roomsError }}
      </li>
      <li
        v-else-if="rooms.length === 0"
        class="uchat__empty"
      >
        {{ chatT('emptyRooms') }}
      </li>
      <li
        v-for="room in rooms"
        :key="room.id"
      >
        <button
          type="button"
          class="uchat__room-btn"
          :class="{ 'uchat__room-btn--active': room.id === activeRoomId }"
          :aria-current="room.id === activeRoomId ? 'page' : undefined"
          @click="emit('open-room', room.id)"
        >
          <div class="uchat__room-top">
            <span class="uchat__room-name">
              <span
                v-if="room.peerPresence"
                class="uchat__dot"
                :class="{ 'uchat__dot--online': room.peerPresence.status === 'online' }"
              />
              {{ room.roomType === 'direct' ? room.peerName || room.title : room.title }}
            </span>
            <span class="uchat__room-side">
              <span
                v-if="room.pinnedOrder !== null"
                class="uchat__room-flag"
                role="img"
                :aria-label="chatT('pinnedRoom')"
              >
                <AppIcon
                  name="pin"
                  :size="14"
                />
              </span>
              <span
                v-if="isRoomMuted(room)"
                class="uchat__room-flag"
                role="img"
                :aria-label="chatT('mutedRoom')"
              >
                <AppIcon
                  name="bell-off"
                  :size="14"
                />
              </span>
              <span
                v-if="room.lastMessageAt"
                class="uchat__room-time"
              >
                {{ formatTime(room.lastMessageAt) }}
              </span>
              <AppBadge
                v-if="room.unreadCount > 0"
                variant="primary"
              >
                {{ room.unreadCount }}
              </AppBadge>
            </span>
          </div>
          <div class="uchat__room-preview">
            <template v-if="room.draftText">
              <strong>{{ chatT('draftLabel') }}</strong>
              {{ room.draftText }}
            </template>
            <template v-else>
              {{ roomPreview(room) }}
            </template>
          </div>
        </button>
      </li>
    </ul>
    <AppButton
      v-if="hasMoreRooms || loadingMoreRooms"
      variant="ghost"
      size="s"
      :disabled="loadingMoreRooms"
      @click="emit('load-more-rooms')"
    >
      {{ loadingMoreRooms ? chatT('loadingRooms') : chatT('loadMoreRooms') }}
    </AppButton>
    <AppButton
      v-if="roomsError && rooms.length > 0"
      variant="ghost"
      size="s"
      @click="emit('retry-rooms')"
    >
      {{ chatT('retry') }}
    </AppButton>
  </aside>
</template>
