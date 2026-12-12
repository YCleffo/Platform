<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { chatApi, type ChatContact, type ChatMember, type ChatMessage } from './chatApi';
import { chatT } from './chatI18n';
import { isRoomMuted } from './chatLabels';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { useHeaderSearch } from '@/shared/navigation/headerSearch';
import ChatConversationList from './ChatConversationList.vue';
import ChatMessageSearchResults from './ChatMessageSearchResults.vue';
import ChatMessageItem from './ChatMessageItem.vue';
import ChatComposer from './ChatComposer.vue';
import ChatRoomHeader from './ChatRoomHeader.vue';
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
    timezone: 'UTC',
    headingLevel: 2,
  },
);

const emit = defineEmits<{
  'select-room': [roomId: string];
  'close-room': [];
}>();

const organizationId = computed(() => props.organizationId);
const currentPersonId = computed(() => props.currentPersonId);
const timezone = computed(() => props.timezone);
const context = computed(() =>
  props.contextType && props.contextId
    ? { type: props.contextType, id: props.contextId }
    : undefined,
);

const wsStatus = ref<'disconnected' | 'connecting' | 'connected'>(
  realtimeClient.getConnectionStatus(),
);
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
const isNewChatOpen = ref(false);
const isMembersOpen = ref(false);
const forwardingMessage = ref<ChatMessage | null>(null);
const contacts = ref<ChatContact[]>([]);
const keyboardOffset = ref(0);
let contactsGeneration = 0;
let contactsController: AbortController | null = null;
let contactsContextKey = '';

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
  onReply: (message) => {
    composer.replyingTo.value = message;
    composer.editingMessage.value = null;
  },
  onForward: (message) => {
    forwardingMessage.value = message;
  },
  onPin: (messageId) => void session.onPin(messageId),
  onEdit: (message) => {
    composer.editingMessage.value = message;
    composer.composerText.value = message.body || '';
  },
  onDelete: (message, mode) => void session.onDeleteMessage(message, mode),
});

const messagesById = computed(
  () => new Map(messages.value.map((message) => [message.id, message])),
);

function messageMenuSource(target: HTMLElement): HTMLElement | null {
  return target.closest<HTMLElement>('[data-message-id]');
}

function messageForMenu(target: HTMLElement | null): ChatMessage | undefined {
  const id = target && messageMenuSource(target)?.dataset.messageId;
  return id ? messagesById.value.get(id) : undefined;
}

function messageMenuItems(target: HTMLElement): readonly ContextMenuItem[] | undefined {
  const message = messageForMenu(target);
  return message ? messageMenu.items(message) : undefined;
}

function selectMessageMenuItem(item: MenuItem, target: HTMLElement | null): void {
  const message = messageForMenu(target);
  if (message) messageMenu.select(item, message);
}

const activeRoom = session.activeRoom;
const mobile = useMediaQuery('(max-width: 767px)');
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
const newBelowLabel = computed(() =>
  timeline.newBelowCount.value > 0
    ? `${timeline.newBelowCount.value} ${chatT('newMessages')}`
    : chatT('jumpToLatest'),
);
const forwardingOpen = computed({
  get: () => Boolean(forwardingMessage.value),
  set: (value: boolean) => {
    if (!value) forwardingMessage.value = null;
  },
});

function currentContactsKey(): string {
  return [props.organizationId, context.value?.type ?? '', context.value?.id ?? ''].join('|');
}

function resetMembersContacts(): void {
  contactsGeneration += 1;
  contactsController?.abort();
  contactsController = null;
  contacts.value = [];
  contactsContextKey = '';
}

async function loadMembersContacts(): Promise<void> {
  const organization = props.organizationId;
  const contextKey = currentContactsKey();
  if (!organization || contactsContextKey === contextKey) return;
  contactsGeneration += 1;
  contactsController?.abort();
  const controller = new AbortController();
  contactsController = controller;
  const generation = contactsGeneration;
  try {
    const result = await chatApi.listContacts(organization, undefined, context.value, {
      limit: 100,
      signal: controller.signal,
    });
    if (
      controller.signal.aborted ||
      generation !== contactsGeneration ||
      organization !== props.organizationId ||
      contextKey !== currentContactsKey()
    )
      return;
    contacts.value = result.items;
    contactsContextKey = contextKey;
  } catch {
    if (!controller.signal.aborted && generation === contactsGeneration) {
      setError(chatT('contactsUnavailable'));
    }
  } finally {
    if (contactsController === controller) contactsController = null;
  }
}

function openMembersModal(): void {
  isMembersOpen.value = true;
  void loadMembersContacts();
}

async function addRoomMember(personId: string): Promise<void> {
  if (!activeRoomId.value || !personId) return;
  try {
    await chatApi.addMember(props.organizationId, activeRoomId.value, personId);
    await session.refreshRoomDetails();
    await roomList.loadRooms();
  } catch {
    setError(chatT('memberUpdateFailed'));
  }
}

async function removeRoomMember(personId: string): Promise<void> {
  if (!activeRoomId.value) return;
  try {
    await chatApi.removeMember(props.organizationId, activeRoomId.value, personId);
    await session.refreshRoomDetails();
    await roomList.loadRooms();
  } catch {
    setError(chatT('memberUpdateFailed'));
  }
}

async function changeMemberRole(
  member: ChatMember,
  role: 'member' | 'moderator' | 'readonly',
): Promise<void> {
  if (!activeRoomId.value) return;
  const roomId = activeRoomId.value;
  try {
    const updated = await chatApi.updateMember(props.organizationId, roomId, member.personId, role);
    if (roomId === activeRoomId.value) Object.assign(member, updated);
  } catch {
    setError(chatT('memberUpdateFailed'));
  }
}

async function onForwardTo(targetRoomId: string): Promise<void> {
  const source = forwardingMessage.value;
  if (!source) return;
  forwardingMessage.value = null;
  await session.onForwardTo(targetRoomId, source);
}

function onSearchJump(roomId: string, messageId: string): void {
  showMobileSearch.value = false;
  searchQuery.value = '';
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
    touch && touch.clientX < 40 && window.matchMedia('(max-width: 767px)').matches
      ? { x: touch.clientX, y: touch.clientY }
      : null;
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

async function leaveCurrentRoom(): Promise<void> {
  const organization = props.organizationId;
  const roomId = activeRoomId.value;
  if (!roomId) return;
  await chatApi.leaveRoom(organization, roomId);
  if (organization !== props.organizationId) return;
  isMembersOpen.value = false;
  session.clearActiveRoom();
  emit('close-room');
  await roomList.loadRooms();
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
  ([organization, personId], previous) => {
    if (
      previous &&
      (previous[0] !== organization ||
        previous[1] !== personId ||
        previous[2] !== props.contextId ||
        previous[3] !== props.contextType)
    ) {
      session.clearActiveRoom();
      outbound.resetQueue();
      resetMembersContacts();
      isMembersOpen.value = false;
      roomList.reset();
      activeRoomId.value = props.initialRoomId;
    }
    session.bindIdentitySubscriptions();
    if (!organization) return;
    void roomList.loadRooms().then(() => {
      if (organization !== props.organizationId || personId !== props.currentPersonId) return;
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

let hadDisconnect = false;
let unsubStatus: (() => void) | null = null;

onMounted(() => {
  unsubStatus = realtimeClient.onStatusChange((status) => {
    wsStatus.value = status;
    if (status !== 'connected') composer.resetTypingUsers();
    if (status === 'disconnected') {
      hadDisconnect = true;
    } else if (status === 'connected') {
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
  composer.saveCurrentDraft();
  outbound.dispose();
  session.cleanup();
  attachments.cancelMediaUpload();
  unsubStatus?.();
  window.removeEventListener('online', outbound.flushOfflineQueue);
  window.visualViewport?.removeEventListener('resize', fitComposerToViewport);
  window.visualViewport?.removeEventListener('scroll', fitComposerToViewport);
  roomList.cleanup();
  resetMembersContacts();
});
</script>

<template>
  <section
    class="uchat"
    :class="{ 'uchat--has-active': Boolean(activeRoomId) }"
    :data-ws-status="wsStatus"
    :style="{ '--uchat-keyboard-offset': keyboardOffset + 'px' }"
  >
    <ChatConversationList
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
        {{
          activeRoom
            ? activeRoom.roomType === 'direct'
              ? activeRoom.peerName || activeRoom.title
              : activeRoom.title
            : chatT('title')
        }}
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
          :heading-level="showRoomPageHeading ? 1 : 2"
          :room="activeRoom"
          :typing-text="composer.activeTypingText.value"
          :ws-status="wsStatus"
          :show-mobile-search="showMobileSearch"
          :can-toggle-search="!shellSearch"
          :pinned-message="roomDetails?.pinnedMessage ?? null"
          @back="closeRoom"
          @toggle-search="toggleMobileSearch"
          @open-members="openMembersModal"
          @mute="toggleMuteRoom"
          @toggle-pin="toggleRoomPin"
          @archive="toggleArchiveRoom"
          @unpin="session.onPin(null)"
          @jump="(roomId, messageId) => jumpToMessage(roomId, messageId)"
        >
          <template #search>
            <div
              v-show="showRoomSearch"
              ref="roomSearchTarget"
              class="uchat__mobile-search"
            />
          </template>
        </ChatRoomHeader>

        <div class="uchat__timeline">
          <div
            ref="messagesBox"
            class="uchat__messages app-scroll-surface"
            role="log"
            aria-live="polite"
            aria-relevant="additions text"
            :aria-label="chatT('messagesLog')"
            tabindex="0"
            @scroll="timeline.onMessagesScroll"
            @wheel.passive="timeline.cancelJumpToBottom"
            @touchstart.passive="timeline.cancelJumpToBottom"
            @pointerdown.passive="timeline.cancelJumpToBottom"
            @keydown="timeline.cancelJumpToBottom"
          >
            <AppButton
              v-if="timeline.hasMoreMessages.value"
              type="button"
              class="uchat__load-older"
              :disabled="timeline.loadingOlder.value"
              @click="timeline.loadOlderMessages"
              variant="secondary"
              size="s"
            >
              {{ timeline.loadingOlder.value ? chatT('loadingOlder') : chatT('loadOlder') }}
            </AppButton>

            <AppContextMenu
              v-slot="{ triggerAttrs }"
              v-model="messageMenuOpen"
              :label="chatT('moreActions')"
              :items-for="messageMenuItems"
              :source-for="messageMenuSource"
              @select="selectMessageMenuItem"
            >
              <div
                ref="messagesContent"
                class="uchat__message-list"
              >
                <p
                  v-if="session.roomLoading.value"
                  class="uchat__empty"
                  role="status"
                >
                  {{ chatT('loadingMessages') }}
                </p>
                <p
                  v-else-if="session.messagesError.value"
                  class="uchat__empty"
                  role="alert"
                >
                  {{ session.messagesError.value }}
                </p>
                <p
                  v-else-if="messages.length === 0"
                  class="uchat__empty"
                >
                  {{ chatT('emptyMessages') }}
                </p>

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
                    @reply="composer.replyingTo.value = message"
                    @react="(emoji) => session.onReact(message, emoji)"
                    @jump="(messageId) => jumpToMessage(activeRoomId, messageId)"
                    @retry="outbound.flushOfflineQueue"
                    @audio="presentation.activateMessageAudioQueue(message)"
                  />
                </template>
              </div>
            </AppContextMenu>
          </div>
          <AppButton
            v-if="!timeline.stickToBottom.value"
            type="button"
            class="uchat__jump"
            @click="jumpToLatest"
            variant="secondary"
            size="s"
          >
            {{ newBelowLabel }}
          </AppButton>
        </div>

        <ChatComposer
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

      <div
        v-else
        class="uchat__empty"
      >
        {{ chatT('selectRoomHint') }}
      </div>
    </section>

    <ChatNewChatDialog
      v-model="isNewChatOpen"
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
      @error="setError"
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
      @add="addRoomMember"
      @remove="removeRoomMember"
      @update-role="changeMemberRole"
      @leave="leaveCurrentRoom"
    />
  </section>
</template>
