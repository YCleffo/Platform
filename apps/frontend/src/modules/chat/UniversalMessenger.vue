<script setup lang="ts">
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { availableChatTypes } from './chatTypes';
import { coreAdminSession } from '@/core/admin/session';
import { useI18n } from 'vue-i18n';
import { formatNumber } from '@/shared/formatting/number';
import { useChatRoomMembers } from './useChatRoomMembers';
import { chatApi, type ChatMessage } from './chatApi';
import { chatT } from './chatI18n';
import { isRoomMuted, roomLabel } from './chatLabels';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { useContentWidth } from '@/shared/composables/useContentWidth';
import { useAppearance } from '@/app/appearance';
import { useHeaderSearch } from '@/shared/navigation/headerSearch';
import ChatConversationList from './ChatConversationList.vue';
import ChatMessageSearchResults from './ChatMessageSearchResults.vue';
import ChatMessageItem from './ChatMessageItem.vue';
import ChatComposer from './ChatComposer.vue';
import ChatRoomHeader from './ChatRoomHeader.vue';
import CallActions from './calls/CallActions.vue';
import ChatNewChatDialog from './ChatNewChatDialog.vue';
import ChatRoomMembersDialog from './ChatRoomMembersDialog.vue';
import ChatForwardDialog from './ChatForwardDialog.vue';
import { useChatRoomList } from './useChatRoomList';
import { useChatMessages } from './useChatMessages';
import { useChatComposer } from './useChatComposer';
import { useChatTimeline } from './useChatTimeline';
import { useChatSession, type ChatRoomDetails } from './useChatSession';
import { useChatOutbound } from './useChatOutbound';
import { useChatAttachments } from './useChatAttachments';
import { useChatMessagePresentation } from './useChatMessagePresentation';
import { useChatMessageMenu } from './useChatMessageMenu';
import './chat.css';

const props = withDefaults(
  defineProps<{
    organizationId: string;
    currentPersonId: string;
    initialRoomId?: string;
    startNew?: boolean;
    canRecover?: boolean;
    initialMessageId?: string;
    initialRecipientId?: string;
    contextType?: string;
    contextId?: string;
    timezone?: string;
    headingLevel?: 1 | 2;
  }>(),
  {
    initialRoomId: '',
    contextType: '',
    contextId: '',
    headingLevel: 2,
  },
);

const emit = defineEmits<{
  'select-room': [roomId: string];
  'close-room': [];
  recover: [];
}>();

const organizationId = computed(() => props.organizationId);
const currentPersonId = computed(() => props.currentPersonId);
const sessionEpoch = coreAdminSession.epoch();
const timezone = computed(() => props.timezone);
const context = computed(() =>
  props.contextType && props.contextId
    ? { type: props.contextType, id: props.contextId }
    : undefined,
);

const wsStatus = ref<'disconnected' | 'connecting' | 'connected'>(
  realtimeClient.getConnectionStatus(),
);
let hadDisconnect = false;
const errorBanner = ref('');

function setError(message: string): void {
  errorBanner.value = message;
}
function clearError(): void {
  errorBanner.value = '';
}

const activeRoomId = ref(props.initialRoomId);
const roomDetails = ref<ChatRoomDetails | null>(null);
const shellSearch = useHeaderSearch();
const searchField = ref<InstanceType<typeof AppSearchField> | null>(null);
const roomSearchTarget = ref<HTMLElement | null>(null);
const showMobileSearch = ref(false);
const auth = useAdminAuthStore();
const allowedTypes = computed(() => availableChatTypes(auth.can, !!context.value));
const isNewChatOpen = ref(false);
const forwardingMessage = ref<ChatMessage | null>(null);
const keyboardOffset = ref(0);

const roomList = useChatRoomList({ organizationId, context, onError: setError });
const {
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
} = roomList;
const messagesStore = useChatMessages();
const { messages, hasNewerMessages, upsertMessage, replaceMessage, removeMessage } = messagesStore;
const composer = useChatComposer({ organizationId, currentPersonId, activeRoomId });
const presentation = useChatMessagePresentation({
  organizationId,
  currentPersonId,
  messages,
  timezone,
});

const timeline = useChatTimeline({
  organizationId,
  currentPersonId,
  activeRoomId,
  messages,
  hasNewerMessages,
  context,
  onError: setError,
  onRoomRead(roomId) {
    const summary = rooms.value.find((room) => room.id === roomId);
    if (summary) summary.unreadCount = 0;
  },
});

const { messagesBox, messagesContent } = timeline;

const outbound = useChatOutbound({
  organizationId,
  currentPersonId,
  activeRoomId,
  messages,
  canWrite: () => roomDetails.value?.canWrite === true,
  composerText: composer.composerText,
  editingMessage: composer.editingMessage,
  replyingTo: composer.replyingTo,
  stopTypingPulse: composer.stopTypingPulse,
  cancelDraftTimer: composer.cancelDraftTimer,
  upsertMessage,
  replaceMessage,
  scrollToBottom: () => timeline.scrollToBottom(),
  scheduleRoomListRefresh: roomList.scheduleRoomListRefresh,
  onError: setError,
});

const attachments = useChatAttachments({
  organizationId,
  activeRoomId,
  replyingTo: composer.replyingTo,
  canWrite: () => roomDetails.value?.canWrite === true,
  transmit: outbound.transmit,
  onSent: () => void roomList.loadRooms(),
  onError: setError,
});

const messageMenuOpen = ref(false);

const session = useChatSession({
  organizationId,
  currentPersonId,
  activeRoomId,
  roomDetails,
  messages,
  hasNewerMessages,
  rooms,
  context,
  composer,
  timeline,
  attachmentsCancel: attachments.cancelMediaUpload,
  dropQueuedForRoom: outbound.dropQueuedForRoom,
  upsertMessage,
  replaceMessage,
  removeMessage,
  timelineScrollFollowing: () => timeline.stickToBottom.value || timeline.jumpingToBottom.value,
  loadRooms: roomList.loadRooms,
  scheduleRoomListRefresh: roomList.scheduleRoomListRefresh,
  onClearError: clearError,
  onError: setError,
  onSelectRoom: (roomId) => emit('select-room', roomId),
  onCloseRoom: () => emit('close-room'),
  onRoomOpened: () => {
    showMobileSearch.value = false;
  },
  onRoomMenuClose: () => {
    messageMenuOpen.value = false;
  },
});

const messageMenu = useChatMessageMenu({
  currentPersonId,
  roomDetails,
  messages,
  attachmentsById: presentation.attachmentsById,
  onReact: (message, emoji) => void session.onReact(message, emoji),
  onError: setError,
  onReply: (message) => {
    composer.replyingTo.value = message;
    composer.editingMessage.value = null;
  },
  onForward: (message) => {
    forwardingMessage.value = message;
  },
  onPin: (messageId) => void session.onPin(messageId),
  onEdit: (message) => {
    composer.replyingTo.value = null;
    composer.editingMessage.value = message;
    composer.composerText.value = message.body || '';
  },
  onDelete: (message, mode) => void session.onDeleteMessage(message, mode),
});

const activeRoom = session.activeRoom;
const { measure, width } = useContentWidth();
const { appearance } = useAppearance();
// Reserve space for the room list and a usable composer, including both action buttons.
const mobile = computed(
  () => width.value > 0 && width.value < 340 + Math.max(360, 300 * appearance.fontScale),
);
const searchInRoom = computed(
  () => mobile.value && Boolean(activeRoom.value) && Boolean(roomSearchTarget.value),
);
const showRoomSearch = computed(
  () => showMobileSearch.value || Boolean(shellSearch && searchQuery.value.trim().length >= 2),
);
const roomRegionLabel = useId();
const showRoomPageHeading = computed(
  () => props.headingLevel === 1 && mobile.value && !!activeRoomId.value,
);
const { locale } = useI18n();
const newBelowCount = computed(() =>
  timeline.newBelowCount.value > 0 ? formatNumber(timeline.newBelowCount.value, locale.value) : '',
);
const newBelowLabel = computed(() =>
  newBelowCount.value
    ? `${chatT('jumpToLatest')} · ${chatT('newMessages')}: ${newBelowCount.value}`
    : chatT('jumpToLatest'),
);
const forwardingOpen = computed({
  get: () => Boolean(forwardingMessage.value),
  set: (value: boolean) => {
    if (!value) forwardingMessage.value = null;
  },
});

const {
  isMembersOpen,
  busy: membersBusy,
  contacts,
  contactQuery,
  more: moreContacts,
  loadContacts,
  addRoomMember,
  removeRoomMember,
  changeMemberRole,
  leaveCurrentRoom,
  transferOwnership,
  deleteCurrentRoom,
} = useChatRoomMembers({
  organizationId,
  currentPersonId,
  activeRoomId,
  roomDetails,
  context,
  refreshRoom: session.refreshRoomDetails,
  loadRooms: roomList.loadRooms,
  onLeave: () => {
    session.clearActiveRoom(true);
    emit('close-room');
  },
  onError: setError,
});

async function onForwardTo(targetRoomId: string): Promise<void> {
  const source = forwardingMessage.value;
  if (!source) return;
  forwardingMessage.value = null;
  await session.onForwardTo(targetRoomId, source);
}

function onSearchJump(roomId: string, messageId: string): void {
  showMobileSearch.value = false;
  if (shellSearch) shellSearch.close();
  else searchQuery.value = '';
  void jumpToMessage(roomId, messageId);
}

function toggleMobileSearch(): void {
  showMobileSearch.value = !showMobileSearch.value;
  if (showMobileSearch.value) void nextTick(() => searchField.value?.focus());
}

async function jumpToMessage(roomId: string, messageId: string): Promise<void> {
  if (!roomId || !messageId) return;
  if (roomId !== activeRoomId.value || !messages.value.some((item) => item.id === messageId)) {
    await session.openRoom(roomId, messageId);
    return;
  }
  await nextTick();
  timeline.scrollToMessage(messageId);
}

async function jumpToLatest(): Promise<void> {
  if (hasNewerMessages.value && activeRoomId.value) {
    await session.openRoom(activeRoomId.value);
    return;
  }
  timeline.scrollToBottom(true);
}

let swipeStart: { x: number; y: number } | null = null;

function onRoomTouchStart(event: TouchEvent): void {
  const touch = event.touches[0];
  swipeStart =
    touch && touch.clientX < 40 && mobile.value ? { x: touch.clientX, y: touch.clientY } : null;
}

function onRoomTouchEnd(event: TouchEvent): void {
  const start = swipeStart;
  const touch = event.changedTouches[0];
  swipeStart = null;
  if (start && touch && touch.clientX - start.x > 80 && Math.abs(touch.clientY - start.y) < 40) {
    closeRoom();
  }
}

function closeRoom(): void {
  if (activeRoomId.value) timeline.rememberScroll(activeRoomId.value);
  composer.saveCurrentDraft(true);
  session.clearActiveRoom();
  emit('close-room');
}

async function toggleRoomPin(): Promise<void> {
  const organization = props.organizationId;
  const room = activeRoom.value;
  if (!room) return;
  try {
    const updated = await chatApi.updatePreferences(organization, room.id, {
      pinnedOrder: room.pinnedOrder === null ? 0 : null,
    });
    if (organization !== props.organizationId) return;
    if (roomDetails.value?.id === room.id) roomDetails.value.pinnedOrder = updated.pinnedOrder;
    await roomList.loadRooms();
  } catch {
    setError(chatT('roomUpdateFailed'));
  }
}

async function toggleArchiveRoom(): Promise<void> {
  const organization = props.organizationId;
  const room = activeRoom.value;
  if (!room) return;
  try {
    await chatApi.updatePreferences(organization, room.id, {
      archived: !room.archivedAt,
    });
    if (organization !== props.organizationId) return;
    if (activeRoom.value?.id === room.id) closeRoom();
    await roomList.loadRooms();
  } catch {
    setError(chatT('roomUpdateFailed'));
  }
}

async function toggleMuteRoom(): Promise<void> {
  const room = activeRoom.value;
  if (!room) return;
  try {
    const updated = await chatApi.updatePreferences(props.organizationId, room.id, {
      mutedMinutes: isRoomMuted(room) ? 0 : 480,
    });
    if (roomDetails.value?.id === room.id) roomDetails.value.mutedUntil = updated.mutedUntil;
  } catch {
    setError(chatT('roomUpdateFailed'));
  }
}

watch(
  () => [props.organizationId, props.currentPersonId, props.contextId, props.contextType] as const,
  ([organization, personId], previous, onCleanup) => {
    let active = true;
    onCleanup(() => {
      active = false;
    });
    if (
      previous &&
      (previous[0] !== organization ||
        previous[1] !== personId ||
        previous[2] !== props.contextId ||
        previous[3] !== props.contextType)
    ) {
      hadDisconnect = false;
      session.clearActiveRoom(true);
      outbound.resetQueue();
      forwardingMessage.value = null;
      isNewChatOpen.value = false;
      roomList.reset();
      activeRoomId.value = props.initialRoomId;
    }
    session.bindIdentitySubscriptions();
    if (!organization) return;
    void roomList.loadRooms().then(() => {
      if (!active || organization !== props.organizationId || personId !== props.currentPersonId)
        return;
      if (
        activeRoomId.value &&
        (!roomDetails.value || roomDetails.value.id !== activeRoomId.value)
      ) {
        void session.openRoom(activeRoomId.value, props.initialMessageId || undefined);
      }
    });
  },
  { immediate: true },
);

watch(
  () =>
    [
      props.initialRoomId,
      props.initialMessageId,
      props.initialRecipientId,
      props.startNew,
    ] as const,
  ([roomId, messageId, recipient, startNew], previous) => {
    if (startNew && (!previous?.[3] || recipient !== previous?.[2])) isNewChatOpen.value = true;
    if (
      previous &&
      roomId &&
      (roomId !== activeRoomId.value || (messageId && messageId !== previous[1]))
    ) {
      void session.openRoom(roomId, messageId);
    }
    if (!roomId && activeRoomId.value && !startNew) session.clearActiveRoom();
  },
  { immediate: true },
);

function fitComposerToViewport(): void {
  const viewport = window.visualViewport;
  keyboardOffset.value =
    viewport && viewport.scale === 1 ? Math.max(0, window.innerHeight - viewport.height) : 0;
}

let unsubStatus: (() => void) | null = null;

onMounted(() => {
  unsubStatus = realtimeClient.onStatusChange((status) => {
    if (status !== 'connected' && wsStatus.value === 'connected') {
      hadDisconnect = true;
      session.cancelReconnect();
    }
    wsStatus.value = status;
    if (status !== 'connected') composer.resetTypingUsers();
    else {
      void outbound.flushOfflineQueue();
      if (hadDisconnect) {
        hadDisconnect = false;
        void session.syncActiveRoomOnReconnect();
      }
    }
  });
  window.addEventListener('online', outbound.flushOfflineQueue);
  window.visualViewport?.addEventListener('resize', fitComposerToViewport);
  window.visualViewport?.addEventListener('scroll', fitComposerToViewport);
  fitComposerToViewport();
});

onBeforeUnmount(() => {
  if (coreAdminSession.epoch() === sessionEpoch) composer.saveCurrentDraft();
  outbound.dispose();
  session.cleanup();
  attachments.cancelMediaUpload();
  unsubStatus?.();
  window.removeEventListener('online', outbound.flushOfflineQueue);
  window.visualViewport?.removeEventListener('resize', fitComposerToViewport);
  window.visualViewport?.removeEventListener('scroll', fitComposerToViewport);
  roomList.cleanup();
});
</script>

<template>
  <section
    :ref="measure"
    class="uchat"
    :class="{ 'uchat--has-active': Boolean(activeRoomId), 'uchat--compact': mobile }"
    :data-ws-status="wsStatus"
    :style="{ '--uchat-keyboard-offset': keyboardOffset + 'px' }"
  >
    <ChatConversationList
      :can-create="allowedTypes.length > 0"
      :searching="Boolean(searchQuery.trim())"
      :heading-level="showRoomPageHeading ? 2 : headingLevel"
      :rooms="rooms"
      :active-room-id="activeRoomId"
      :rooms-loading="roomsLoading"
      :rooms-error="roomsError"
      :has-more-rooms="hasMoreRooms"
      :loading-more-rooms="loadingMoreRooms"
      :tab="tab"
      :ws-status="wsStatus"
      :format-time="presentation.formatRoomTime"
      @update:tab="tab = $event"
      @new-chat="isNewChatOpen = true"
      @open-room="session.openRoom"
      @load-more-rooms="roomList.loadMoreRooms"
      @retry-rooms="roomList.loadRooms"
    >
      <template
        v-if="$slots.organizations"
        #organizations
      >
        <slot name="organizations" />
      </template>
      <template
        v-if="canRecover"
        #actions
      >
        <AppButton
          icon="shield-star"
          size="s"
          :label="chatT('recoverRoom')"
          variant="ghost"
          @click="emit('recover')"
        />
      </template>
      <template #search>
        <Teleport
          :to="roomSearchTarget ?? 'body'"
          :disabled="!searchInRoom || Boolean(shellSearch)"
        >
          <div
            v-show="!searchInRoom || showMobileSearch"
            class="uchat__search uchat__search-field"
          >
            <AppSearchField
              id="uchat-search"
              ref="searchField"
              v-model="searchQuery"
              header-search="local"
              :label="chatT('searchPlaceholder')"
              size="s"
            />
          </div>
        </Teleport>
      </template>
      <template #search-results>
        <Teleport
          :to="roomSearchTarget ?? 'body'"
          :disabled="!searchInRoom"
        >
          <ChatMessageSearchResults
            :items="searchResults"
            :query="searchQuery"
            :loading="searchLoading"
            :loading-more="searchLoadingMore"
            :has-more="searchHasMore"
            :error="searchError"
            :empty="showSearchEmpty"
            @jump="
              (roomId, messageId) =>
                searchInRoom ? onSearchJump(roomId, messageId) : jumpToMessage(roomId, messageId)
            "
            @load-more="roomList.loadMoreSearchResults"
          />
        </Teleport>
      </template>
    </ChatConversationList>

    <section
      class="uchat__main"
      :aria-labelledby="roomRegionLabel"
      @touchstart.passive="onRoomTouchStart"
      @touchend.passive="onRoomTouchEnd"
    >
      <span
        :id="roomRegionLabel"
        class="visually-hidden"
      >
        {{ activeRoom ? roomLabel(activeRoom) : chatT('title') }}
      </span>
      <AppPageHeader
        v-if="showRoomPageHeading && !activeRoom"
        :title="chatT('title')"
        size="m"
      />
      <p
        v-if="errorBanner"
        class="uchat__error"
        role="alert"
      >
        {{ errorBanner }}
      </p>
      <template v-if="activeRoom">
        <ChatRoomHeader
          :key="activeRoom.id"
          :heading-level="showRoomPageHeading ? 1 : 2"
          :room="roomDetails?.id === activeRoom.id ? roomDetails : activeRoom"
          :has-other-owner="
            roomDetails?.members.some((m) => m.role === 'owner' && m.personId !== currentPersonId)
          "
          :typing-text="composer.activeTypingText.value"
          :ws-status="wsStatus"
          :show-mobile-search="showMobileSearch"
          :can-toggle-search="!shellSearch"
          :can-recover="canRecover && mobile"
          @recover="emit('recover')"
          :pinned-message="roomDetails?.pinnedMessage ?? null"
          :members-busy="membersBusy || roomDetails?.id !== activeRoom.id"
          @back="closeRoom"
          @toggle-search="toggleMobileSearch"
          @open-members="isMembersOpen = true"
          @leave="leaveCurrentRoom"
          @delete-room="deleteCurrentRoom"
          @mute="toggleMuteRoom"
          @toggle-pin="toggleRoomPin"
          @archive="toggleArchiveRoom"
          @unpin="session.onPin(null)"
          @jump="(roomId, messageId) => jumpToMessage(roomId, messageId)"
        >
          <template #calls>
            <CallActions
              v-if="roomDetails?.id === activeRoom.id && roomDetails.canWrite"
              :room="activeRoom"
              :organization-id="organizationId"
              :person-id="currentPersonId"
            />
          </template>
          <template #search>
            <div
              v-show="showRoomSearch"
              ref="roomSearchTarget"
              class="uchat__mobile-search"
            />
          </template>
        </ChatRoomHeader>

        <div class="uchat__timeline">
          <AppScrollArea
            v-model:element="messagesBox"
            v-slot="{ viewport }"
            overlay
            class="uchat__scroller"
            @wheel.capture.passive="timeline.cancelJumpToBottom"
            @touchstart.capture.passive="timeline.cancelJumpToBottom"
            @pointerdown.capture.passive="timeline.cancelJumpToBottom"
            @keydown.capture="timeline.cancelJumpToBottom"
            :label="chatT('messagesLog')"
          >
            <div
              v-bind="viewport"
              class="uchat__messages"
              role="log"
              aria-live="polite"
              aria-relevant="additions text"
              :aria-label="chatT('messagesLog')"
              tabindex="0"
              @scroll="timeline.onMessagesScroll"
            >
              <AppButton
                v-if="timeline.hasMoreMessages.value"
                type="button"
                class="uchat__load-older"
                icon="chevron-up"
                :label="timeline.loadingOlder.value ? chatT('loadingOlder') : chatT('loadOlder')"
                :loading="timeline.loadingOlder.value"
                @click="timeline.loadOlderMessages"
                variant="secondary"
                size="s"
              />

              <AppContextMenu
                v-slot="{ triggerAttrs }"
                v-model="messageMenuOpen"
                :label="chatT('messageActions')"
                :items-for="messageMenu.itemsFor"
                :quick-actions-for="messageMenu.quickActionsFor"
                :source-for="messageMenu.sourceFor"
                @select="messageMenu.select"
              >
                <div
                  ref="messagesContent"
                  class="uchat__message-list"
                >
                  <AppContentState
                    :loading="session.roomLoading.value"
                    loading-variant="list"
                    :loading-lines="3"
                    :error="session.messagesError.value"
                    :empty="messages.length === 0 ? chatT('emptyMessages') : null"
                    compact
                  />

                  <template
                    v-for="message in messages"
                    :key="message.id"
                  >
                    <div
                      v-if="presentation.metaFor(message).dayLabel"
                      class="uchat__day"
                      role="separator"
                    >
                      {{ presentation.metaFor(message).dayLabel }}
                    </div>
                    <ChatMessageItem
                      :message="message"
                      :current-person-id="currentPersonId"
                      :organization-id="organizationId"
                      :meta="presentation.metaFor(message)"
                      :highlighted="timeline.highlightedMessageId.value === message.id"
                      :attachment-files="presentation.attachmentFiles.value"
                      :attachment-file="presentation.attachmentsById.value.get(message.id)"
                      :can-retry="outbound.isQueued(message.clientKey)"
                      :menu-trigger-attrs="triggerAttrs(message.id)"
                      @react="(emoji) => session.onReact(message, emoji)"
                      @jump="(messageId) => jumpToMessage(activeRoomId, messageId)"
                      @retry="outbound.flushOfflineQueue"
                      @audio="presentation.activateMessageAudioQueue(message)"
                    />
                  </template>
                </div>
              </AppContextMenu>
            </div>
          </AppScrollArea>
          <AppButton
            v-if="!timeline.stickToBottom.value"
            type="button"
            class="uchat__jump"
            :icon="newBelowCount ? undefined : 'arrow-down'"
            leading-icon="arrow-down"
            :label="newBelowLabel"
            :tooltip="true"
            @click="jumpToLatest"
            variant="secondary"
            size="s"
          >
            {{ newBelowCount }}
          </AppButton>
        </div>

        <ChatComposer
          :key="roomDetails?.id"
          v-model="composer.composerText.value"
          :reply-to="composer.replyingTo.value"
          :editing="composer.editingMessage.value"
          :can-write="Boolean(roomDetails?.canWrite)"
          :attachment-error="attachments.attachmentError.value"
          :upload-busy="attachments.uploadMediaBusy.value"
          :upload-files="attachments.uploadFiles.value"
          :upload-progress="attachments.uploadMediaProgress.value"
          :failed-attachment-name="attachments.failedAttachment.value?.filename ?? null"
          @input="composer.onComposerInput"
          @send="outbound.sendTextMessage"
          @cancel="composer.cancelComposerContext"
          @attach-files="attachments.onFilesSelected"
          @retry-upload="attachments.retryFailedAttachment"
          @cancel-upload="attachments.cancelMediaUpload"
          @voice-recorded="attachments.onVoiceRecorded"
          @video-note-recorded="attachments.onVideoNoteRecorded"
        />
      </template>

      <AppContentState
        v-else
        :empty="chatT('selectRoomHint')"
        compact
        state-class="uchat__room-placeholder"
      />
    </section>

    <ChatNewChatDialog
      v-model="isNewChatOpen"
      :allowed-types="allowedTypes"
      :organization-id="organizationId"
      :context-type="contextType"
      :context-id="contextId"
      :initial-recipient-id="initialRecipientId"
      @created="
        async (roomId) => {
          await roomList.loadRooms();
          await session.openRoom(roomId);
        }
      "
    />

    <ChatForwardDialog
      v-model="forwardingOpen"
      :rooms="rooms"
      @forward="onForwardTo"
    />

    <ChatRoomMembersDialog
      v-if="roomDetails"
      v-model="isMembersOpen"
      :room-details="roomDetails"
      :current-person-id="currentPersonId"
      :contacts="contacts"
      :busy="membersBusy"
      :more="moreContacts"
      @search="contactQuery = $event"
      @more="loadContacts"
      @add="addRoomMember"
      @remove="removeRoomMember"
      @update-role="changeMemberRole"
      @transfer="transferOwnership"
    />
  </section>
</template>
