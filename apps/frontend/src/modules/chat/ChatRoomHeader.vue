<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Archive, Bell, BellOff, LogOut, People, Pin, ShieldStar, Trash2 } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import { formatNumber } from '@/shared/formatting/number';
import { useI18n } from 'vue-i18n';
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
  hasOtherOwner?: boolean;
  canRecover?: boolean;
}>();

const emit = defineEmits<{
  back: [];
  recover: [];
  'toggle-search': [];
  'open-members': [];
  mute: [];
  'toggle-pin': [];
  archive: [];
  unpin: [];
  leave: [];
  'delete-room': [];
  jump: [roomId: string, messageId: string];
}>();

const { locale } = useI18n();
const confirmLeave = ref(false);
const lastOwner = computed(() => props.room.myRole === 'owner' && !props.hasOtherOwner);
const canDelete = computed(() => lastOwner.value && props.room.memberCount === 1);
watch([() => props.room.id, lastOwner, canDelete], () => {
  confirmLeave.value = false;
});
function confirmExit() {
  if (!confirmLeave.value || props.membersBusy || props.room.roomType === 'direct') return;
  confirmLeave.value = false;
  if (canDelete.value) emit('delete-room');
  else if (!lastOwner.value) emit('leave');
}
const peerStatus = computed(() =>
  props.room.roomType === 'direct' ? visiblePresence(props.room.peerPresence) : null,
);
const roomActions = computed<ContextMenuItem[]>(() => {
  const muted = isRoomMuted(props.room);
  const items: ContextMenuItem[] = [
    {
      id: 'members',
      label: `${chatT('membersTitle')} · ${formatNumber(props.room.memberCount, locale.value)}`,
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
  if (props.canRecover)
    items.push({ id: 'recover', label: chatT('recoverRoom'), icon: ShieldStar });
  if (props.pinnedMessage) items.push({ id: 'unpin-message', label: chatT('unpin'), icon: Pin });
  if (props.room.roomType !== 'direct') {
    items.push(
      { id: 'separator', kind: 'separator', label: '' },
      {
        id: canDelete.value ? 'delete-room' : lastOwner.value ? 'transfer' : 'leave',
        label: chatT(
          canDelete.value ? 'deleteRoom' : lastOwner.value ? 'transferOwner' : 'leaveRoom',
        ),
        icon: canDelete.value ? Trash2 : lastOwner.value ? ShieldStar : LogOut,
        danger: canDelete.value || !lastOwner.value,
        disabled: props.membersBusy,
      },
    );
  }
  return items;
});

function chooseRoomAction(item: MenuItem): void {
  if (!roomActions.value.some((action) => action.id === item.id && !action.disabled)) return;
  if (item.id === 'members' || item.id === 'transfer') emit('open-members');
  if (item.id === 'recover') emit('recover');
  if (item.id === 'mute') emit('mute');
  if (item.id === 'pin-room') emit('toggle-pin');
  if (item.id === 'archive') emit('archive');
  if (item.id === 'unpin-message') emit('unpin');
  if (item.id === 'leave' || item.id === 'delete-room') confirmLeave.value = true;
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
      size="s"
    >
      <template
        v-if="typingText || peerStatus || wsStatus !== 'connected'"
        #meta
      >
        <div class="uchat__header-meta">
          <span v-if="typingText">{{ typingText }}</span>
          <span v-else-if="peerStatus">{{ chatT(peerStatus) }}</span>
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
    :title="chatT(canDelete ? 'confirmDeleteRoom' : 'confirmLeave')"
    :description="canDelete ? roomLabel(room) + ' · ' + chatT('deleteRoomEffect') : roomLabel(room)"
    :confirm-label="chatT(canDelete ? 'deleteRoom' : 'leaveRoom')"
    :confirm-disabled="membersBusy"
    danger
    @confirm="confirmExit"
  />
</template>
