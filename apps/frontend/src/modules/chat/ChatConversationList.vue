<script setup lang="ts">
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import { computed } from 'vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import { visiblePresence } from '@/shared/realtime/presence';
import type { ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';
import { isRoomMuted, kindLabel, roomLabel, roomTypeLabel, wsStatusLabel } from './chatLabels';

defineProps<{
  headingLevel: 1 | 2;
  canCreate: boolean;
  searching: boolean;
  rooms: ChatRoomSummary[];
  activeRoomId: string;
  roomsLoading: boolean;
  roomsError: string;
  hasMoreRooms: boolean;
  loadingMoreRooms: boolean;
  tab: 'all' | 'unread' | 'group' | 'archived';
  wsStatus: 'disconnected' | 'connecting' | 'connected';
  formatTime: (value: string | null | undefined) => string;
}>();

const emit = defineEmits<{
  'update:tab': [value: 'all' | 'unread' | 'group' | 'archived'];
  'new-chat': [];
  'open-room': [roomId: string];
  'load-more-rooms': [];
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

function roomPreview(room: ChatRoomSummary): string {
  if (room.draftText) return room.draftText;
  if (room.lastMessageBody) return room.lastMessageBody;
  if (room.lastMessageKind) return kindLabel(room.lastMessageKind);
  return roomTypeLabel(room.roomType);
}
</script>

<template>
  <aside class="uchat__sidebar">
    <div class="uchat__sidebar-top">
      <AppPageHeader
        class="uchat__header-copy"
        :title="chatT('title')"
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
      </AppPageHeader>
      <slot name="actions" />
      <AppButton
        v-if="canCreate"
        icon="plus"
        :label="chatT('newChat')"
        size="s"
        variant="primary"
        @click="emit('new-chat')"
      />
    </div>

    <div
      v-if="$slots.organizations"
      class="uchat__search"
    >
      <slot name="organizations" />
    </div>
    <slot name="search" />

    <AppTabs
      class="uchat__room-tabs"
      :model-value="tab"
      :items="tabItems"
      :label="chatT('title')"
      size="s"
      panel-class="uchat__room-panel"
      @update:model-value="selectTab"
    >
      <template #panel>
        <slot name="search-results" />

        <AppScrollArea
          v-slot="{ viewport }"
          overlay
          class="uchat__scroller"
          :label="chatT('title')"
        >
          <TransitionGroup
            v-bind="viewport"
            class="uchat__rooms"
            tag="ul"
            name="uchat-rooms"
          >
            <li
              v-if="rooms.length === 0"
              key="state"
            >
              <AppContentState
                :loading="roomsLoading"
                loading-variant="list"
                :loading-lines="5"
                :error="roomsError"
                :empty="searching ? chatT('noRoomResults') : chatT('emptyRooms')"
                compact
              />
            </li>
            <li
              v-for="room in rooms"
              :key="room.id"
            >
              <AppButton
                variant="ghost"
                align="start"
                block
                class="uchat__room-btn"
                :aria-current="room.id === activeRoomId ? 'page' : undefined"
                @click="emit('open-room', room.id)"
              >
                <span class="uchat__room-content">
                  <span class="uchat__room-top">
                    <span class="uchat__room-name">
                      <span
                        v-if="visiblePresence(room.peerPresence)"
                        class="uchat__dot"
                        :class="{
                          'uchat__dot--online': visiblePresence(room.peerPresence) === 'online',
                        }"
                      />
                      <span
                        v-tooltip.right.overflow="roomLabel(room)"
                        class="uchat__room-title"
                      >
                        {{ roomLabel(room) }}
                      </span>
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
                          size="var(--icon-xs)"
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
                          size="var(--icon-xs)"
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
                  </span>
                  <span class="uchat__room-preview">
                    <template v-if="room.draftText">
                      <strong>{{ chatT('draftLabel') }}</strong>
                      {{ room.draftText }}
                    </template>
                    <template v-else>
                      {{ roomPreview(room) }}
                    </template>
                  </span>
                </span>
              </AppButton>
            </li>
          </TransitionGroup>
        </AppScrollArea>
        <AppButton
          v-if="roomsError"
          icon="restart"
          :label="chatT('retry')"
          class="uchat__list-action"
          variant="ghost"
          size="s"
          @click="emit('retry-rooms')"
        />
        <AppButton
          v-else-if="hasMoreRooms || loadingMoreRooms"
          icon="chevron-down"
          :label="loadingMoreRooms ? chatT('loadingRooms') : chatT('loadMoreRooms')"
          class="uchat__list-action"
          variant="ghost"
          size="s"
          :loading="loadingMoreRooms"
          @click="emit('load-more-rooms')"
        />
      </template>
    </AppTabs>
  </aside>
</template>
