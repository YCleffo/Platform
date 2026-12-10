<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { AppIcon, Archive, Bell, BellOff, Pin } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';
import type { MenuItem } from '@/shared/ui/menus/types';
import ChatMessageSearchResults from './ChatMessageSearchResults.vue';
import type { ChatMessageSearchHit, ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';
import { isRoomMuted, wsStatusLabel } from './chatLabels';

const props = defineProps<{
  room: ChatRoomSummary;
  headingLevel: 1 | 2;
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

const { t } = useI18n();
const roomMenuOpen = ref(false);
const roomMenuAnchor = ref<HTMLElement>();
const roomActions = computed<MenuItem[]>(() => [
  {
    id: 'mute',
    label: isRoomMuted(props.room) ? chatT('unmuteRoom') : chatT('muteRoom'),
    icon: isRoomMuted(props.room) ? Bell : BellOff,
  },
  {
    id: 'pin',
    label: props.room.pinnedOrder === null ? chatT('pinRoom') : chatT('unpinRoom'),
    icon: Pin,
  },
  {
    id: 'archive',
    label: props.room.archivedAt ? chatT('unarchiveRoom') : chatT('archiveRoom'),
    icon: Archive,
  },
]);

watch(
  () => props.room.id,
  () => {
    roomMenuOpen.value = false;
  },
);

function toggleRoomMenu(event: Event): void {
  if (!(event.currentTarget instanceof HTMLElement)) return;
  roomMenuAnchor.value = event.currentTarget;
  roomMenuOpen.value = !roomMenuOpen.value;
}

function chooseRoomAction(item: MenuItem): void {
  if (item.id === 'mute') emit('mute');
  if (item.id === 'pin') emit('toggle-pin');
  if (item.id === 'archive') emit('archive');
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
  <div class="uchat__header">
    <AppIconButton
      :label="chatT('backToChats')"
      variant="ghost"
      size="s"
      @click="emit('back')"
    >
      <AppIcon
        name="arrow-left"
        :size="18"
      />
    </AppIconButton>
    <AppPageHeader
      class="uchat__header-copy"
      :title="room.roomType === 'direct' ? room.peerName || room.title : room.title"
      :heading-level="headingLevel"
      size="m"
      inline-actions
    >
      <template #meta>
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
      </template>
      <template #actions>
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
          <AppIconButton
            :label="t('common.actions')"
            aria-haspopup="menu"
            :aria-expanded="roomMenuOpen"
            variant="ghost"
            size="s"
            @click="toggleRoomMenu"
            @keydown.down.prevent="!roomMenuOpen && toggleRoomMenu($event)"
          >
            <AppIcon
              name="more-horizontal"
              :size="18"
            />
          </AppIconButton>
          <AppMenu
            v-model="roomMenuOpen"
            :anchor="roomMenuAnchor"
            :label="t('common.actions')"
            :items="roomActions"
            close-on-anchor
            @select="chooseRoomAction"
          />
        </div>
      </template>
    </AppPageHeader>
  </div>

  <div
    v-if="showMobileSearch"
    class="uchat__mobile-search"
  >
    <AppSearchField
      id="uchat-mobile-search"
      :model-value="searchQuery"
      :label="chatT('searchPlaceholder')"
      :placeholder="chatT('searchPlaceholder')"
      @update:model-value="emit('update:searchQuery', $event)"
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
    <AppButton
      variant="ghost"
      size="s"
      class="uchat__pin-link"
      @click="jumpToPinned"
    >
      <strong>{{ chatT('pinnedLabel') }}</strong>
      {{ pinnedText() }}
    </AppButton>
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
