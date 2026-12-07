<script setup lang="ts">
import { AppIcon } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import ChatMessageSearchResults from './ChatMessageSearchResults.vue';
import type { ChatMessageSearchHit, ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';
import { isRoomMuted, wsStatusLabel } from './chatLabels';

const props = defineProps<{
  room: ChatRoomSummary;
  typingText: string;
  wsStatus: 'disconnected' | 'connecting' | 'connected';
  showMobileSearch: boolean;
  searchQuery: string;
  searchResults: ChatMessageSearchHit[];
  searchLoading: boolean;
  searchLoadingMore: boolean;
  searchHasMore: boolean;
  searchError: string;
  showSearchEmpty: boolean;
  pinnedMessage: Record<string, unknown> | null;
}>();

const emit = defineEmits<{
  back: [];
  'toggle-search': [];
  'open-members': [];
  mute: [];
  'toggle-pin': [];
  archive: [];
  unpin: [];
  jump: [roomId: string, messageId: string];
  'search-jump': [roomId: string, messageId: string];
  'load-more-search': [];
  'update:searchQuery': [value: string];
}>();

function searchValue(value: string | number): void {
  emit('update:searchQuery', value === undefined || value === null ? '' : String(value));
}

function jumpToPinned(): void {
  const messageId = props.pinnedMessage?.id;
  if (messageId) emit('jump', props.room.id, String(messageId));
}

function pinnedText(): string {
  return String(props.pinnedMessage?.body || props.pinnedMessage?.kind || '');
}
</script>

<template>
  <header class="uchat__header">
    <div>
      <div class="uchat__room-name">
        <AppIconButton
          :label="chatT('backToChats')"
          @click="emit('back')"
          variant="secondary"
          size="s"
        >
          <AppIcon
            name="arrow-left"
            :size="18"
          />
        </AppIconButton>
        <strong>
          {{ room.roomType === 'direct' ? room.peerName || room.title : room.title }}
        </strong>
      </div>
      <div class="uchat__header-meta">
        <span v-if="typingText">{{ typingText }}</span>
        <span v-else-if="room.roomType === 'direct' && room.peerPresence">
          {{ room.peerPresence.status === 'online' ? chatT('online') : chatT('offline') }}
        </span>
        <span v-else>{{ room.memberCount }} {{ chatT('membersCount') }}</span>
        <span class="uchat__ws-pill uchat__header-ws">
          <span
            class="uchat__dot"
            :class="{
              'uchat__dot--online': wsStatus === 'connected',
              'uchat__dot--connecting': wsStatus === 'connecting',
            }"
          />
          {{ wsStatusLabel(wsStatus) }}
        </span>
      </div>
    </div>
    <div class="uchat__msg-actions">
      <span class="uchat__mobile-only">
        <AppIconButton
          :label="chatT('search')"
          :aria-pressed="showMobileSearch"
          @click="emit('toggle-search')"
          variant="secondary"
          size="s"
        >
          <AppIcon
            name="search"
            :size="18"
          />
        </AppIconButton>
      </span>
      <AppIconButton
        :label="chatT('membersTitle')"
        @click="emit('open-members')"
        variant="secondary"
        size="s"
      >
        <AppIcon
          name="people"
          :size="18"
        />
      </AppIconButton>
      <AppButton
        type="button"
        @click="emit('mute')"
        variant="secondary"
        size="s"
      >
        {{ isRoomMuted(room) ? chatT('unmuteRoom') : chatT('muteRoom') }}
      </AppButton>
      <AppButton
        type="button"
        @click="emit('toggle-pin')"
        variant="secondary"
        size="s"
      >
        {{ room.pinnedOrder !== null ? chatT('unpinRoom') : chatT('pinRoom') }}
      </AppButton>
      <AppButton
        type="button"
        @click="emit('archive')"
        variant="secondary"
        size="s"
      >
        {{ room.archivedAt ? chatT('unarchiveRoom') : chatT('archiveRoom') }}
      </AppButton>
    </div>
  </header>

  <div
    v-if="showMobileSearch"
    class="uchat__mobile-search"
  >
    <AppInput
      id="uchat-mobile-search"
      :model-value="searchQuery"
      :label="chatT('searchPlaceholder')"
      hide-label
      :placeholder="chatT('searchPlaceholder')"
      @update:model-value="searchValue"
    />
    <ChatMessageSearchResults
      :items="searchResults"
      :loading="searchLoading"
      :loading-more="searchLoadingMore"
      :has-more="searchHasMore"
      :error="searchError"
      :empty="showSearchEmpty"
      @jump="(roomId, messageId) => emit('search-jump', roomId, messageId)"
      @load-more="emit('load-more-search')"
    />
  </div>

  <div
    v-if="pinnedMessage"
    class="uchat__pin-bar"
  >
    <button
      type="button"
      class="uchat__pin-link"
      @click="jumpToPinned"
    >
      <strong>{{ chatT('pinnedLabel') }}</strong>
      {{ pinnedText() }}
    </button>
    <AppButton
      type="button"
      @click="emit('unpin')"
      variant="secondary"
      size="s"
    >
      {{ chatT('unpin') }}
    </AppButton>
  </div>
</template>
