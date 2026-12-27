<script setup lang="ts">
import { computed, ref } from 'vue';
import { Archive, Bell, BellOff, LogOut, People, Pin } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import { visiblePresence } from '@/shared/realtime/presence';
import type { ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';
import { isRoomMuted, kindLabel, roomLabel, wsStatusLabel } from './chatLabels';

const props = defineProps<{
  room: ChatRoomSummary;
  headingLevel: 1 | 2;
  typingText: string;
  wsStatus: 'disconnected' | 'connecting' | 'connected';
  showMobileSearch: boolean;
  canToggleSearch: boolean;
  pinnedMessage: Record<string, unknown> | null;
  membersBusy: boolean;
}>();

const emit = defineEmits<{
  back: [];
  'toggle-search': [];
  'open-members': [];
  mute: [];
  'toggle-pin': [];
  archive: [];
  unpin: [];
  leave: [];
  jump: [roomId: string, messageId: string];
}>();

const confirmLeave = ref(false);
const peerStatus = computed(() =>
  props.room.roomType === 'direct' ? visiblePresence(props.room.peerPresence) : null,
);
const roomActions = computed<ContextMenuItem[]>(() => {
  const muted = isRoomMuted(props.room);
  const items: ContextMenuItem[] = [
    {
      id: 'members',
      label: chatT('membersTitle'),
      icon: People,
      disabled: props.membersBusy,
    },
    {
      id: 'mute',
      label: muted ? chatT('unmuteRoom') : chatT('muteRoom'),
      icon: muted ? Bell : BellOff,
    },
    {
      id: 'pin-room',
      label: props.room.pinnedOrder === null ? chatT('pinRoom') : chatT('unpinRoom'),
      icon: Pin,
    },
    {
      id: 'archive',
      label: props.room.archivedAt ? chatT('unarchiveRoom') : chatT('archiveRoom'),
      icon: Archive,
    },
  ];
  if (props.pinnedMessage) items.push({ id: 'unpin-message', label: chatT('unpin'), icon: Pin });
  if (props.room.roomType !== 'direct') {
    items.push(
      { id: 'separator', kind: 'separator', label: '' },
      {
        id: 'leave',
        label: chatT('leaveRoom'),
        icon: LogOut,
        danger: true,
        disabled: props.membersBusy,
      },
    );
  }
  return items;
});

function chooseRoomAction(item: MenuItem): void {
  if (!roomActions.value.some((action) => action.id === item.id && !action.disabled)) return;
  if (item.id === 'members') emit('open-members');
  if (item.id === 'mute') emit('mute');
  if (item.id === 'pin-room') emit('toggle-pin');
  if (item.id === 'archive') emit('archive');
  if (item.id === 'unpin-message') emit('unpin');
  if (item.id === 'leave') confirmLeave.value = true;
}

function jumpToPinned(): void {
  const messageId = props.pinnedMessage?.id;
  if (messageId) emit('jump', props.room.id, String(messageId));
}

const pinnedText = computed(() =>
  String(props.pinnedMessage?.body || kindLabel(String(props.pinnedMessage?.kind ?? ''))),
);
</script>

<template>
  <AppContextMenu
    as="div"
    class="uchat__header"
    :label="chatT('roomActions')"
    :items="roomActions"
    show-trigger
    @select="chooseRoomAction"
  >
    <AppButton
      icon="arrow-left"
      :label="chatT('backToChats')"
      variant="ghost"
      size="s"
      @click="emit('back')"
    />
    <AppPageHeader
      class="uchat__header-copy"
      :title="roomLabel(room)"
      keep-title-in-page
      title-class="uchat__room-heading"
      :heading-level="headingLevel"
      size="m"
    >
      <template #meta>
        <div class="uchat__header-meta">
          <span v-if="typingText">{{ typingText }}</span>
          <span v-else-if="peerStatus">{{ chatT(peerStatus) }}</span>
          <span
            v-else-if="room.roomType !== 'direct' || !room.peerPresence"
            class="uchat__member-count"
          >
            <People
              size="var(--icon-s)"
              aria-hidden="true"
            />
            <span class="visually-hidden">{{ chatT('membersTitle') }}</span>
            {{ room.memberCount }}
          </span>
          <span
            v-if="wsStatus !== 'connected'"
            class="uchat__header-ws"
          >
            {{ wsStatusLabel(wsStatus) }}
          </span>
        </div>
      </template>
    </AppPageHeader>
    <slot name="calls" />
    <span
      v-if="canToggleSearch"
      class="uchat__mobile-only"
    >
      <AppButton
        icon="search"
        :label="chatT('search')"
        :aria-pressed="showMobileSearch"
        variant="ghost"
        size="s"
        @click="emit('toggle-search')"
      />
    </span>
  </AppContextMenu>

  <slot name="search" />

  <div
    v-if="pinnedMessage"
    class="uchat__pin-bar"
  >
    <AppButton
      variant="ghost"
      size="s"
      leading-icon="pin"
      align="start"
      block
      @click="jumpToPinned"
    >
      <span class="uchat__pin-text">
        <strong>{{ chatT('pinnedLabel') }}</strong>
        {{ pinnedText }}
      </span>
    </AppButton>
  </div>

  <AppConfirmDialog
    v-model="confirmLeave"
    :title="chatT('confirmLeave')"
    :description="roomLabel(room)"
    :confirm-label="chatT('leaveRoom')"
    :confirm-disabled="membersBusy"
    danger
    @confirm="
      confirmLeave = false;
      emit('leave');
    "
  />
</template>
