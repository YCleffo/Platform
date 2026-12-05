<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon, Forward, Pencil, Pin, Reply, Trash2 } from '@/shared/ui/icons';
import { useI18n } from 'vue-i18n';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { realtimeClient, type RealtimeEventEnvelope } from '@/shared/realtime/realtimeClient';
import { mediaApi } from '@/shared/api/mediaApi';
import { ApiError } from '@/shared/api/errors';
import { assetPlayback } from '@/shared/media/assetPlayback';
import { mediaController } from '@/shared/media/mediaController';
import type { MediaQueueItem } from '@/shared/media/types';
import {
  useOperationsCenter,
  type UploadTrackerHandle,
} from '@/modules/workspace/useOperationsCenter';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';
import type { MenuItem } from '@/shared/ui/menus/types';
import AudioPlayer from '@/shared/ui/media/AudioPlayer.vue';
import VoiceMessagePlayer from '@/shared/ui/media/VoiceMessagePlayer.vue';
import AudioRecorder from '@/shared/ui/media/AudioRecorder.vue';
import VideoPlayer from '@/shared/ui/media/VideoPlayer.vue';
import VideoNotePlayer from '@/shared/ui/media/VideoNotePlayer.vue';
import VideoNoteRecorder from '@/shared/ui/media/VideoNoteRecorder.vue';
import type { ViewerFile } from '@/shared/media/fileViewer';
import MediaPlayer from '@/shared/ui/media/MediaPlayer.vue';
import {
  chatApi,
  type ChatContact,
  type ChatMember,
  type ChatMessage,
  type ChatRoomSummary,
} from './chatApi';
import { chatT } from './chatI18n';
import './chat.css';

const { t, locale } = useI18n();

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
  }>(),
  {
    initialRoomId: '',
    contextType: '',
    contextId: '',
    timezone: 'UTC',
  },
);

const emit = defineEmits<{
  'select-room': [roomId: string];
  'close-room': [];
}>();

const wsStatus = ref<'disconnected' | 'connecting' | 'connected'>(
  realtimeClient.getConnectionStatus(),
);
const rooms = ref<ChatRoomSummary[]>([]);
const activeRoomId = ref<string>(props.initialRoomId);
const roomDetails = ref<
  | (ChatRoomSummary & { members: ChatMember[]; pinnedMessage: Record<string, unknown> | null })
  | null
>(null);
const messages = ref<ChatMessage[]>([]);
const searchResults = ref<
  Array<{
    id: string;
    roomId: string;
    roomTitle: string;
    senderName: string;
    body: string;
    createdAt: string;
  }>
>([]);

const tab = ref<'all' | 'unread' | 'group' | 'archived'>('all');
const searchQuery = ref('');
const composerText = ref('');
const editingMessage = ref<ChatMessage | null>(null);
const replyingTo = ref<ChatMessage | null>(null);
const forwardingMessage = ref<ChatMessage | null>(null);

const isRecordingVoice = ref(false);
const isRecordingVideo = ref(false);
const isAttachingFile = ref(false);
const uploadMediaBusy = ref(false);
const isNewChatOpen = ref(false);
const creatingRoom = ref(false);
type PendingAttachment = {
  kind: 'voice' | 'video_note' | 'audio' | 'video' | 'image' | 'document';
  blob: Blob;
  filename: string;
  durationSec?: number;
};
const pendingAttachments: PendingAttachment[] = [];
let drainingAttachments = false;
const context = computed(() =>
  props.contextType && props.contextId
    ? { type: props.contextType, id: props.contextId }
    : undefined,
);
const newRoomType = ref<'direct' | 'group' | 'organization' | 'support'>('direct');
const newRoomTitle = ref('');
const newRoomFirstBody = ref('');
const selectedContactIds = ref<string[]>([]);
const contacts = ref<ChatContact[]>([]);

const typingUsers = ref<Record<string, { displayName: string; expiresAt: number }>>({});
const roomScrollTops = new Map<string, number>();
const messagesBox = ref<HTMLElement | null>(null);
const messagesContent = ref<HTMLElement | null>(null);
const errorBanner = ref('');
const roomsLoading = ref(false);
const roomLoading = ref(false);
const searchLoading = ref(false);
const hasMoreMessages = ref(false);
const loadingOlder = ref(false);
const stickToBottom = ref(true);
const newBelowCount = ref(0);
const keyboardOffset = ref(0);
const highlightedMessageId = ref('');
const isMembersOpen = ref(false);
const selectedAddPersonId = ref('');
const contactQuery = ref('');
const messageMenuOpen = ref(false);
const messageMenuAnchor = ref<HTMLElement | null>(null);
const messageMenuPoint = ref<{ x: number; y: number } | null>(null);
const messageMenuTarget = ref<ChatMessage | null>(null);
const failedAttachment = ref<PendingAttachment | null>(null);
const attachmentError = ref('');
const forwardingOpen = computed({
  get: () => Boolean(forwardingMessage.value),
  set: (value: boolean) => {
    if (!value) forwardingMessage.value = null;
  },
});
const operations = useOperationsCenter();
const uploadMediaProgress = ref<number | null>(null);
let mediaUploadController: AbortController | null = null;
let mediaUploadHandle: UploadTrackerHandle | null = null;
let timelineObserver: ResizeObserver | null = null;
let highlightTimer: ReturnType<typeof setTimeout> | null = null;

// Client-side offline outbound queue
interface OutboundQueueItem {
  roomId: string;
  body?: string;
  kind?: string;
  mediaAssetId?: string;
  clientKey: string;
  replyToId?: string;
}
const offlineQueue = ref<OutboundQueueItem[]>([]);
let retryingQueue = false;
let newRoomClientKey = '';

let unsubStatus: (() => void) | null = null;
let unsubRoom: (() => void) | null = null;
let unsubUser: (() => void) | null = null;
let unsubOrg: (() => void) | null = null;
let draftTimer: ReturnType<typeof setTimeout> | null = null;
let typingStopTimer: ReturnType<typeof setTimeout> | null = null;
let searchTimer: ReturnType<typeof setTimeout> | null = null;
let typingGcTimer: ReturnType<typeof setInterval> | null = null;
let roomLoadGeneration = 0;
let roomListGeneration = 0;
let roomListRefresh: ReturnType<typeof setTimeout> | null = null;
let cursorTimer: ReturnType<typeof setTimeout> | null = null;

const activeRoom = computed(() => {
  const summary = rooms.value.find((room) => room.id === activeRoomId.value);
  if (!roomDetails.value) return summary ?? null;
  return { ...summary, ...roomDetails.value };
});
// Keep the existing reaction keys used by the API and stored messages.
const quickReactions = [
  { key: '\u{1f44d}', icon: 'like', label: 'reactionLike' },
  { key: '\u2764\ufe0f', icon: 'heart', label: 'reactionHeart' },
] as const;

const savedReactionIcons: Record<string, { icon: string; label: Parameters<typeof chatT>[0] }> = {
  [quickReactions[0].key]: quickReactions[0],
  [quickReactions[1].key]: quickReactions[1],
  '\u2764': quickReactions[1],
  '\u{1f389}': { icon: 'confetti', label: 'reactionCelebration' },
  '\u{1f44f}': { icon: 'hands', label: 'reactionApplause' },
  '\u{1f602}': { icon: 'reaction', label: 'reactionLaugh' },
};

function reactionAppearance(key: string) {
  return Object.hasOwn(savedReactionIcons, key)
    ? savedReactionIcons[key]!
    : { icon: 'reaction', label: 'reactionOther' as const };
}

const timelineZone = computed(() => {
  try {
    new Intl.DateTimeFormat('en', { timeZone: props.timezone });
    return props.timezone || undefined;
  } catch {
    return undefined;
  }
});
const dayFormatter = computed(
  () =>
    new Intl.DateTimeFormat(locale.value, {
      weekday: 'short',
      day: 'numeric',
      month: 'short',
      timeZone: timelineZone.value,
    }),
);
const clockFormatter = computed(
  () =>
    new Intl.DateTimeFormat(locale.value, {
      hour: '2-digit',
      minute: '2-digit',
      timeZone: timelineZone.value,
    }),
);
const dayKeyFormatter = computed(
  () =>
    new Intl.DateTimeFormat('en-CA', {
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      timeZone: timelineZone.value,
    }),
);
const shortDateFormatter = computed(
  () =>
    new Intl.DateTimeFormat(locale.value, {
      day: 'numeric',
      month: 'short',
      timeZone: timelineZone.value,
    }),
);

function validDate(value: string | null | undefined): Date | null {
  if (!value) return null;
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : date;
}

function dayKey(date: Date): string {
  return dayKeyFormatter.value.format(date);
}

function formatRoomTime(value: string | null | undefined): string {
  const date = validDate(value);
  if (!date) return '';
  return dayKey(date) === dayKey(new Date())
    ? clockFormatter.value.format(date)
    : shortDateFormatter.value.format(date);
}

type MessageMeta = { showSender: boolean; dayLabel: string; timeLabel: string };
const messageMeta = computed(() => {
  const result = new Map<string, MessageMeta>();
  const groupWindow = 5 * 60 * 1000;
  let previous: ChatMessage | undefined;
  let previousDay = '';
  for (const message of messages.value) {
    const date = validDate(message.createdAt);
    const currentDay = date ? dayKey(date) : '';
    const startsDay = Boolean(currentDay && currentDay !== previousDay);
    const previousDate = previous ? validDate(previous.createdAt) : null;
    const sameSender = previous?.senderPersonId === message.senderPersonId;
    const closeEnough =
      date && previousDate ? date.getTime() - previousDate.getTime() < groupWindow : false;
    const mine = message.senderPersonId === props.currentPersonId;
    result.set(message.id, {
      showSender:
        Boolean(message.senderName) && !mine && (startsDay || !sameSender || !closeEnough),
      dayLabel: startsDay && date ? dayFormatter.value.format(date) : '',
      timeLabel: date ? clockFormatter.value.format(date) : '',
    });
    previous = message;
    if (currentDay) previousDay = currentDay;
  }
  return result;
});

function metaFor(message: ChatMessage): MessageMeta {
  return messageMeta.value.get(message.id) ?? { showSender: false, dayLabel: '', timeLabel: '' };
}

function kindLabel(kind: string | null | undefined): string {
  switch (kind) {
    case 'image':
      return chatT('kindImage');
    case 'video':
      return chatT('kindVideo');
    case 'audio':
      return chatT('kindAudio');
    case 'voice':
      return chatT('kindVoice');
    case 'video_note':
      return chatT('kindVideoNote');
    case 'file':
    case 'document':
      return chatT('kindFile');
    default:
      return kind ? `[${kind}]` : '';
  }
}

function roomTypeLabel(type: ChatRoomSummary['roomType']): string {
  if (type === 'direct') return chatT('roomTypeDirect');
  if (type === 'group') return chatT('roomTypeGroup');
  if (type === 'organization') return chatT('roomTypeOrg');
  if (type === 'support') return chatT('roomTypeSupport');
  return chatT('roomTypeContext');
}

function roomPreview(room: ChatRoomSummary): string {
  if (room.draftText) return room.draftText;
  if (room.lastMessageBody) return room.lastMessageBody;
  if (room.lastMessageKind) return kindLabel(room.lastMessageKind);
  return roomTypeLabel(room.roomType);
}

const filteredContacts = computed(() => {
  const needle = contactQuery.value.trim().toLocaleLowerCase();
  if (!needle) return contacts.value;
  return contacts.value.filter(
    (contact) =>
      contact.name.toLocaleLowerCase().includes(needle) ||
      contact.role.toLocaleLowerCase().includes(needle),
  );
});

const showSearchEmpty = computed(
  () =>
    searchQuery.value.trim().length >= 2 &&
    !searchLoading.value &&
    searchResults.value.length === 0,
);

const messageMenuItems = computed<MenuItem[]>(() => {
  const message = messageMenuTarget.value;
  if (!message) return [];
  const mine = message.senderPersonId === props.currentPersonId;
  const items: MenuItem[] = [
    { id: 'reply', label: chatT('reply'), icon: Reply },
    { id: 'forward', label: chatT('forward'), icon: Forward },
    { id: 'pin', label: chatT('pin'), icon: Pin },
  ];
  if (mine && message.body) {
    items.push({ id: 'edit', label: chatT('edit'), icon: Pencil });
  }
  items.push(
    { id: 'separator', label: '', kind: 'separator' },
    { id: 'delete-me', label: chatT('deleteForMe'), icon: Trash2 },
  );
  if (mine) {
    items.push({
      id: 'delete-all',
      label: chatT('deleteForAll'),
      icon: Trash2,
    });
  }
  return items;
});

const newBelowLabel = computed(() =>
  newBelowCount.value > 0
    ? `${newBelowCount.value} ${chatT('newMessages')}`
    : chatT('jumpToLatest'),
);

const activeTypingText = computed(() => {
  const now = Date.now();
  const names = Object.entries(typingUsers.value)
    .filter(([pid, v]) => pid !== props.currentPersonId && v.expiresAt > now)
    .map(([, v]) => v.displayName);
  if (names.length === 0) return '';
  return `${names.join(', ')} ${chatT('typing')}`;
});

function wsStatusLabel(): string {
  if (wsStatus.value === 'connected') return chatT('wsConnected');
  if (wsStatus.value === 'connecting') return chatT('wsConnecting');
  return chatT('wsDisconnected');
}

function messageAssetId(message: ChatMessage): string | undefined {
  return message.media?.id || message.mediaAssetId || undefined;
}

function messagePlayback(message: ChatMessage) {
  return assetPlayback(props.organizationId, messageAssetId(message)!, message.id);
}

function messageViewer(message: ChatMessage): ViewerFile {
  return {
    id: message.id,
    name: message.media?.name || t('media.preview'),
    mime: message.media?.mime,
    sizeBytes: message.media?.size,
    kind: message.kind === 'image' ? 'image' : undefined,
    ...messagePlayback(message),
  };
}

const attachmentFiles = computed(() =>
  messages.value
    .filter(
      (message) =>
        !message.deletedAt &&
        ['image', 'file', 'document'].includes(message.kind) &&
        messageAssetId(message) &&
        (!message.media?.status || message.media.status === 'READY'),
    )
    .map(messageViewer),
);
const attachmentsById = computed(
  () => new Map(attachmentFiles.value.map((file) => [file.id, file])),
);

async function loadRooms(): Promise<void> {
  const organization = props.organizationId;
  if (!organization) return;
  const generation = ++roomListGeneration;
  roomsLoading.value = true;
  try {
    const res = await chatApi.listRooms(organization, {
      tab: tab.value,
      q: searchQuery.value.trim() || undefined,
      contextType: props.contextType || undefined,
      contextId: props.contextId || undefined,
    });
    if (generation !== roomListGeneration || organization !== props.organizationId) return;
    rooms.value = res.items;
    if (!activeRoomId.value && props.initialRoomId) {
      activeRoomId.value = props.initialRoomId;
    }
  } catch (err) {
    if (generation === roomListGeneration)
      errorBanner.value = err instanceof Error ? err.message : chatT('roomsUnavailable');
  } finally {
    if (generation === roomListGeneration) roomsLoading.value = false;
  }
}

function clearActiveRoom(revoked = false): void {
  roomLoadGeneration++;
  mediaController.reset();
  cancelMediaUpload();
  if (cursorTimer) clearTimeout(cursorTimer);
  if (draftTimer) clearTimeout(draftTimer);
  if (typingStopTimer) clearTimeout(typingStopTimer);
  if (revoked)
    offlineQueue.value = offlineQueue.value.filter((item) => item.roomId !== activeRoomId.value);
  unsubRoom?.();
  unsubRoom = null;
  activeRoomId.value = '';
  roomDetails.value = null;
  messages.value = [];
  composerText.value = '';
  replyingTo.value = null;
  editingMessage.value = null;
  roomLoading.value = false;
  stickToBottom.value = true;
  newBelowCount.value = 0;
  messageMenuOpen.value = false;
  messageMenuTarget.value = null;
  failedAttachment.value = null;
  attachmentError.value = '';
}

async function openRoom(roomId: string, aroundMessageId?: string): Promise<void> {
  const organizationId = props.organizationId;
  if (!roomId || !organizationId) return;
  errorBanner.value = '';
  const generation = ++roomLoadGeneration;
  if (activeRoomId.value !== roomId) {
    if (activeRoomId.value && composerText.value && !editingMessage.value) {
      void chatApi
        .saveDraft(organizationId, activeRoomId.value, composerText.value, replyingTo.value?.id)
        .catch(() => undefined);
    }
    if (activeRoomId.value && messagesBox.value) {
      roomScrollTops.set(activeRoomId.value, messagesBox.value.scrollTop);
    }
    cancelMediaUpload();
    if (draftTimer) clearTimeout(draftTimer);
    composerText.value = '';
    replyingTo.value = null;
    messages.value = [];
    roomDetails.value = null;
    hasMoreMessages.value = false;
    stickToBottom.value = true;
    newBelowCount.value = 0;
  }
  activeRoomId.value = roomId;
  typingUsers.value = {};
  editingMessage.value = null;
  messageMenuOpen.value = false;
  messageMenuTarget.value = null;
  roomLoading.value = true;

  unsubRoom?.();
  unsubRoom = realtimeClient.subscribe(`room:${roomId}`, handleRoomEvent);
  const previousIds = new Set(messages.value.map((message) => message.id));

  try {
    const roomRequest = context.value
      ? chatApi.getRoom(organizationId, roomId, context.value)
      : chatApi.getRoom(organizationId, roomId);
    const [detail, msgs] = await Promise.all([
      roomRequest.then((loadedRoom) => {
        if (generation !== roomLoadGeneration || organizationId !== props.organizationId)
          return loadedRoom;
        if (
          context.value &&
          (loadedRoom.contextType !== context.value.type ||
            loadedRoom.contextId !== context.value.id)
        ) {
          throw new ApiError(404, 'room_not_found', chatT('roomUnavailable'));
        }
        roomDetails.value = loadedRoom;
        emit('select-room', roomId);
        return loadedRoom;
      }),
      chatApi.listMessages(
        organizationId,
        roomId,
        aroundMessageId || context.value ? { aroundMessageId, context: context.value } : undefined,
      ),
    ]);
    if (
      generation !== roomLoadGeneration ||
      organizationId !== props.organizationId ||
      roomId !== activeRoomId.value
    )
      return;
    const ids = new Set(msgs.items.map((message) => message.id));
    const clientKeys = new Set(msgs.items.map((message) => message.clientKey));
    const pending = messages.value.filter(
      (message) =>
        (message.optimisticPending || !previousIds.has(message.id)) &&
        !ids.has(message.id) &&
        (!message.clientKey || !clientKeys.has(message.clientKey)),
    );
    messages.value = [...[...msgs.items].reverse(), ...pending];
    hasMoreMessages.value = msgs.hasMore;
    if (detail.draftText && !composerText.value) {
      composerText.value = detail.draftText;
      replyingTo.value =
        messages.value.find((message) => message.id === detail.draftReplyToId) ?? null;
    }
    const latest = messages.value[messages.value.length - 1];
    if (latest && !aroundMessageId) scheduleCursor(latest);

    await nextTick();
    if (generation !== roomLoadGeneration) return;
    roomLoading.value = false;
    if (aroundMessageId) {
      scrollToMessage(aroundMessageId);
      updateStickToBottom();
    } else if (roomScrollTops.has(roomId) && messagesBox.value) {
      messagesBox.value.scrollTop = roomScrollTops.get(roomId)!;
      updateStickToBottom();
    } else {
      scrollToBottom();
    }
  } catch (err) {
    if (
      generation !== roomLoadGeneration ||
      organizationId !== props.organizationId ||
      roomId !== activeRoomId.value
    )
      return;
    errorBanner.value = err instanceof Error ? err.message : chatT('roomUnavailable');
    if (!aroundMessageId)
      clearActiveRoom(err instanceof ApiError && [403, 404].includes(err.status));
  } finally {
    if (
      generation === roomLoadGeneration &&
      organizationId === props.organizationId &&
      roomId === activeRoomId.value
    ) {
      roomLoading.value = false;
    }
  }
}

async function loadOlderMessages(): Promise<void> {
  if (
    !activeRoomId.value ||
    !props.organizationId ||
    loadingOlder.value ||
    !hasMoreMessages.value
  ) {
    return;
  }
  const oldest = messages.value[0];
  if (!oldest?.seq) return;
  loadingOlder.value = true;
  stickToBottom.value = false;
  newBelowCount.value = 0;
  const el = messagesBox.value;
  const prevHeight = el?.scrollHeight ?? 0;
  try {
    const generation = roomLoadGeneration;
    const top = el?.scrollTop ?? 0;
    const res = await chatApi.listMessages(props.organizationId, activeRoomId.value, {
      beforeSeq: oldest.seq,
      context: context.value,
    });
    if (generation !== roomLoadGeneration) return;
    hasMoreMessages.value = res.hasMore;
    const older = [...res.items].reverse();
    const existingIds = new Set(messages.value.map((m) => m.id));
    const uniqueOlder = older.filter((m) => !existingIds.has(m.id));
    if (uniqueOlder.length > 0) {
      messages.value = [...uniqueOlder, ...messages.value];
      await nextTick();
      if (el) {
        el.scrollTop = top + el.scrollHeight - prevHeight;
      }
    }
  } catch {
    errorBanner.value = chatT('roomUnavailable');
  } finally {
    loadingOlder.value = false;
  }
}

function scrollToMessage(messageId: string): void {
  const container = messagesBox.value;
  if (!container) return;
  const target = container.querySelector<HTMLElement>(`[data-message-id="${messageId}"]`);
  if (target) {
    const containerRect = container.getBoundingClientRect();
    const targetRect = target.getBoundingClientRect();
    const top =
      container.scrollTop +
      targetRect.top -
      containerRect.top -
      container.clientHeight / 2 +
      target.clientHeight / 2;
    container.scrollTo?.({ top, behavior: 'smooth' });
    if (typeof container.scrollTo !== 'function') container.scrollTop = Math.max(0, top);
    stickToBottom.value = false;
    highlightedMessageId.value = messageId;
    if (highlightTimer) clearTimeout(highlightTimer);
    highlightTimer = setTimeout(() => {
      if (highlightedMessageId.value === messageId) {
        highlightedMessageId.value = '';
      }
    }, 2000);
  }
}

function updateStickToBottom(): void {
  const box = messagesBox.value;
  if (!box) return;
  stickToBottom.value = box.scrollHeight - box.scrollTop - box.clientHeight < 48;
  if (stickToBottom.value) newBelowCount.value = 0;
}

async function jumpToMessage(roomId: string, messageId: string): Promise<void> {
  if (!roomId || !messageId) return;
  if (roomId !== activeRoomId.value || !messages.value.some((m) => m.id === messageId)) {
    await openRoom(roomId, messageId);
    return;
  }
  await nextTick();
  scrollToMessage(messageId);
}

function onMessagesScroll(): void {
  const box = messagesBox.value;
  if (box && activeRoomId.value) {
    roomScrollTops.set(activeRoomId.value, box.scrollTop);
  }
  updateStickToBottom();
  if (box && box.scrollTop < 40 && hasMoreMessages.value && !loadingOlder.value) {
    void loadOlderMessages();
  }
}

function activateMessageAudioQueue(msg: ChatMessage): void {
  const playable = messages.value.filter(
    (m) => !m.deletedAt && (m.kind === 'voice' || m.kind === 'audio') && Boolean(messageAssetId(m)),
  );
  if (playable.length === 0) return;
  const items: MediaQueueItem[] = playable.map((m) => ({
    id: `chat-msg-${m.id}`,
    ...messagePlayback(m),
    kind: m.kind === 'voice' ? 'voice' : 'audio',
    src: '',
    title: m.media?.name || (m.kind === 'voice' ? chatT('voiceMessage') : t('media.audio')),
    artist: m.senderName || undefined,
    durationHint: m.media?.duration ?? undefined,
  }));
  const startIndex = playable.findIndex((m) => m.id === msg.id);
  mediaController.setQueue(items, startIndex >= 0 ? startIndex : 0);
}

function scheduleCursor(message: ChatMessage): void {
  const org = props.organizationId;
  const room = message.roomId;
  const person = props.currentPersonId;
  if (cursorTimer) clearTimeout(cursorTimer);
  cursorTimer = setTimeout(() => {
    if (
      org !== props.organizationId ||
      room !== activeRoomId.value ||
      person !== props.currentPersonId
    )
      return;
    if (message.senderPersonId !== person) {
      void chatApi.acknowledgeDelivery(org, room, message.id).catch(() => undefined);
    }
    if (
      document.visibilityState === 'visible' &&
      !message.optimisticPending &&
      !message.deletedAt
    ) {
      void chatApi
        .markRead(org, room, message.id)
        .then(() => {
          const summary = rooms.value.find((item) => item.id === room);
          if (summary) summary.unreadCount = 0;
        })
        .catch(() => undefined);
    }
  }, 120);
}

function scheduleRoomListRefresh(): void {
  if (roomListRefresh) return;
  roomListRefresh = setTimeout(() => {
    roomListRefresh = null;
    void loadRooms();
  }, 100);
}

function handleRoomEvent(ev: RealtimeEventEnvelope): void {
  const payload = ev.payload;
  if (ev.eventType === 'chat.message.created') {
    const msg = payload.message as ChatMessage | undefined;
    if (!msg || msg.roomId !== activeRoomId.value) return;
    const follow = stickToBottom.value;
    const existingIdx = messages.value.findIndex((m) => m.id === msg.id);
    let added = false;
    if (existingIdx >= 0) {
      messages.value[existingIdx] = msg;
    } else {
      const optIdx = msg.clientKey
        ? messages.value.findIndex(
            (message) => message.optimisticPending && message.clientKey === msg.clientKey,
          )
        : -1;
      if (optIdx >= 0) {
        messages.value[optIdx] = msg;
      } else {
        messages.value.push(msg);
        added = true;
      }
    }
    if (msg.senderPersonId !== props.currentPersonId) scheduleCursor(msg);
    if (follow) {
      void nextTick().then(() => scrollToBottom());
    } else if (added) {
      newBelowCount.value += 1;
    }
  } else if (ev.eventType === 'chat.message.updated') {
    const msg = payload.message as ChatMessage | undefined;
    if (!msg) return;
    const idx = messages.value.findIndex((m) => m.id === msg.id);
    if (idx >= 0) messages.value[idx] = msg;
  } else if (ev.eventType === 'chat.message.deleted') {
    const messageId = String(payload.messageId ?? '');
    const mode = String(payload.mode ?? 'for_me');
    if (mode === 'for_all') {
      const m = messages.value.find((x) => x.id === messageId);
      if (m) {
        m.body = null;
        m.deletedAt = new Date().toISOString();
        m.deletedForAll = true;
        m.media = null;
        m.mediaAssetId = null;
      }
    } else {
      messages.value = messages.value.filter((x) => x.id !== messageId);
    }
  } else if (ev.eventType === 'chat.reaction.updated') {
    const messageId = String(payload.messageId ?? '');
    const reactions = payload.reactions as ChatMessage['reactions'] | undefined;
    const m = messages.value.find((x) => x.id === messageId);
    if (m && reactions) {
      m.reactions = reactions.map((reaction) => ({
        ...reaction,
        reacted:
          ev.actorPersonId === props.currentPersonId
            ? reaction.reacted
            : m.reactions.some((previous) => previous.emoji === reaction.emoji && previous.reacted),
      }));
    }
  } else if (ev.eventType === 'chat.read' || ev.eventType === 'chat.delivered') {
    const reader = String(payload.personId ?? '');
    if (reader && reader !== props.currentPersonId) {
      const read = ev.eventType === 'chat.read';
      const cursorAt = read ? payload.lastReadAt : payload.lastDeliveredAt;
      const at = typeof cursorAt === 'string' ? Date.parse(cursorAt) : NaN;
      const id = String((read ? payload.lastReadMessageId : payload.lastDeliveredMessageId) ?? '');
      for (const m of messages.value) {
        const created = Date.parse(m.createdAt);
        if (
          m.senderPersonId === props.currentPersonId &&
          !m.optimisticPending &&
          (created < at || (created === at && m.id <= id))
        ) {
          m.isDeliveredToPeer = true;
          if (read) m.isReadByPeer = true;
        }
      }
    }
  } else if (ev.eventType === 'chat.room.pinned') {
    if (roomDetails.value) {
      roomDetails.value.pinnedMessageId = (payload.pinnedMessageId as string | null) ?? null;
    }
    if (activeRoomId.value) void openRoom(activeRoomId.value);
  } else if (ev.eventType === 'chat.member.added' || ev.eventType === 'chat.member.updated') {
    if (activeRoomId.value && String(payload.roomId ?? '') === activeRoomId.value) {
      const generation = roomLoadGeneration;
      void chatApi
        .getRoom(props.organizationId, activeRoomId.value)
        .then((d) => {
          if (roomLoadGeneration === generation) roomDetails.value = d;
        })
        .catch(() => undefined);
    }
  } else if (ev.eventType === 'chat.member.removed') {
    const removedPid = String(payload.personId ?? '');
    const removedRoomId = String(payload.roomId ?? '');
    if (removedPid === props.currentPersonId && removedRoomId === activeRoomId.value) {
      clearActiveRoom(true);
      void loadRooms();
    } else if (roomDetails.value && removedRoomId === activeRoomId.value) {
      roomDetails.value.members = roomDetails.value.members.filter(
        (m) => m.personId !== removedPid,
      );
    }
  } else if (ev.eventType === 'chat.typing') {
    const pid = String(payload.personId ?? '');
    const typing = Boolean(payload.typing);
    const displayName = String(payload.displayName ?? 'User');
    if (!pid || pid === props.currentPersonId) return;
    if (typing) {
      typingUsers.value = {
        ...typingUsers.value,
        [pid]: { displayName, expiresAt: Date.now() + 5500 },
      };
    } else {
      const copy = { ...typingUsers.value };
      delete copy[pid];
      typingUsers.value = copy;
    }
  }
}

function handleUserOrOrgEvent(ev: RealtimeEventEnvelope): void {
  if (ev.eventType === 'chat.room.created' || ev.eventType === 'chat.room.updated') {
    scheduleRoomListRefresh();
  } else if (ev.eventType === 'chat.member.removed') {
    const removedPid = String(ev.payload.personId ?? '');
    const removedRoomId = String(ev.payload.roomId ?? '');
    if (removedPid === props.currentPersonId) {
      if (removedRoomId === activeRoomId.value) {
        clearActiveRoom(true);
        emit('close-room');
      }
      void loadRooms();
    }
  } else if (ev.eventType === 'presence.changed') {
    const pid = String(ev.payload.personId ?? '');
    const status = ev.payload.status === 'online' ? 'online' : 'offline';
    const lastSeenAt = typeof ev.payload.lastSeenAt === 'string' ? ev.payload.lastSeenAt : null;
    for (const r of rooms.value) {
      if (r.peerPersonId === pid && r.peerPresence) {
        r.peerPresence = { personId: pid, status, lastSeenAt };
      }
    }
    if (roomDetails.value) {
      for (const m of roomDetails.value.members) {
        if (m.personId === pid) {
          m.presence = { personId: pid, status, lastSeenAt };
        }
      }
    }
  } else if (ev.eventType === 'chat.draft.updated') {
    const rid = String(ev.payload.roomId ?? '');
    if (
      rid === activeRoomId.value &&
      typeof ev.payload.draftText === 'string' &&
      composerText.value === ''
    ) {
      composerText.value = ev.payload.draftText;
    }
  }
}

function scrollToBottom(smooth = false): void {
  const box = messagesBox.value;
  if (!box) return;
  stickToBottom.value = true;
  newBelowCount.value = 0;
  if (smooth && typeof box.scrollTo === 'function') {
    box.scrollTo({ top: box.scrollHeight, behavior: 'smooth' });
  } else {
    box.scrollTop = box.scrollHeight;
  }
}

function observeTimeline(): void {
  timelineObserver?.disconnect();
  timelineObserver = null;
  if (typeof ResizeObserver === 'undefined') return;
  const observer = new ResizeObserver(() => {
    if (!stickToBottom.value || loadingOlder.value) return;
    void nextTick().then(() => {
      if (stickToBottom.value && !loadingOlder.value) scrollToBottom();
    });
  });
  if (messagesBox.value) observer.observe(messagesBox.value);
  if (messagesContent.value) observer.observe(messagesContent.value);
  timelineObserver = observer;
}

function onComposerInput(): void {
  if (!activeRoomId.value) return;
  const rid = activeRoomId.value;
  const org = props.organizationId;
  const draft = composerText.value;
  const reply = replyingTo.value?.id ?? null;
  realtimeClient.sendTyping(rid, composerText.value.length > 0);
  if (typingStopTimer) clearTimeout(typingStopTimer);
  typingStopTimer = setTimeout(() => realtimeClient.sendTyping(rid, false), 3000);

  if (draftTimer) clearTimeout(draftTimer);
  draftTimer = setTimeout(() => {
    if (editingMessage.value) return;
    void chatApi.saveDraft(org, rid, draft || null, reply).catch(() => undefined);
  }, 600);
}

function onComposerEnter(event: KeyboardEvent): void {
  if (event.isComposing) return;
  event.preventDefault();
  void sendTextMessage();
}

async function sendTextMessage(): Promise<void> {
  const rid = activeRoomId.value;
  const body = composerText.value.trim();
  if (!rid || !body || !roomDetails.value?.canWrite) return;

  if (editingMessage.value) {
    const target = editingMessage.value;
    try {
      const updated = await chatApi.editMessage(props.organizationId, rid, target.id, body);
      if (rid !== activeRoomId.value) return;
      editingMessage.value = null;
      composerText.value = '';
      const idx = messages.value.findIndex((m) => m.id === updated.id);
      if (idx >= 0) messages.value[idx] = updated;
    } catch (error) {
      errorBanner.value = error instanceof Error ? error.message : chatT('roomUpdateFailed');
    }
    return;
  }

  const clientKey = crypto.randomUUID();
  const replyId = replyingTo.value?.id;
  if (draftTimer) clearTimeout(draftTimer);
  replyingTo.value = null;
  composerText.value = '';
  realtimeClient.sendTyping(rid, false);

  const optimistic: ChatMessage = {
    id: `temp-${clientKey}`,
    roomId: rid,
    senderPersonId: props.currentPersonId,
    body,
    kind: 'text',
    mediaAssetId: null,
    replyToId: replyId ?? null,
    forwardedFromMessageId: null,
    forwardedFromRoomId: null,
    metadata: { clientKey },
    editedAt: null,
    deletedAt: null,
    deletedForAll: false,
    pinnedAt: null,
    createdAt: new Date().toISOString(),
    media: null,
    replyTo: null,
    isReadByPeer: false,
    reactions: [],
    optimisticPending: true,
    clientKey,
  };
  messages.value.push(optimistic);
  await nextTick();
  scrollToBottom();

  const item = { roomId: rid, body, clientKey, replyToId: replyId };
  if (navigator.onLine === false) {
    offlineQueue.value.push(item);
    return;
  }
  await transmit(item);
}

async function transmit(item: OutboundQueueItem): Promise<boolean> {
  const org = props.organizationId;
  const person = props.currentPersonId;
  const stillHere = () => org === props.organizationId && person === props.currentPersonId;
  try {
    const { roomId, ...payload } = item;
    const saved = await chatApi.sendMessage(org, roomId, payload);
    if (!stillHere()) return false;
    offlineQueue.value = offlineQueue.value.filter(
      (pending) => pending.clientKey !== item.clientKey,
    );
    if (roomId === activeRoomId.value) {
      const index = messages.value.findIndex(
        (message) => message.clientKey === item.clientKey || message.id === saved.id,
      );
      if (index >= 0) messages.value[index] = saved;
      else messages.value.push(saved);
    }
    scheduleRoomListRefresh();
    return true;
  } catch (error) {
    if (!stillHere()) return false;
    const retryable = !(error instanceof ApiError) || error.status === 429 || error.status >= 500;
    const pending = messages.value.find((message) => message.clientKey === item.clientKey);
    if (pending) pending.optimisticFailed = true;
    if (retryable && !offlineQueue.value.some((queued) => queued.clientKey === item.clientKey)) {
      offlineQueue.value.push(item);
    } else if (!retryable) {
      offlineQueue.value = offlineQueue.value.filter(
        (queued) => queued.clientKey !== item.clientKey,
      );
    }
    errorBanner.value = error instanceof Error ? error.message : chatT('roomUpdateFailed');
    return false;
  }
}

async function flushOfflineQueue(): Promise<void> {
  if (retryingQueue || !props.organizationId || !offlineQueue.value.length) return;
  retryingQueue = true;
  try {
    const org = props.organizationId;
    const pending = [...offlineQueue.value];
    for (const item of pending) {
      if (
        org !== props.organizationId ||
        !offlineQueue.value.some((entry) => entry.clientKey === item.clientKey)
      )
        break;
      await transmit(item);
    }
  } finally {
    retryingQueue = false;
  }
}

function cancelMediaUpload(): void {
  pendingAttachments.length = 0;
  failedAttachment.value = null;
  attachmentError.value = '';
  if (mediaUploadHandle) {
    void operations.cancelUpload(mediaUploadHandle.id);
  } else {
    mediaUploadController?.abort();
  }
}

async function uploadAndSendMedia({
  kind,
  blob,
  filename,
  durationSec,
}: PendingAttachment): Promise<boolean> {
  const rid = activeRoomId.value;
  const org = props.organizationId;
  const replyToId = replyingTo.value?.id;
  if (!rid || !org || uploadMediaBusy.value) return false;
  uploadMediaBusy.value = true;
  uploadMediaProgress.value = 0;
  const controller = new AbortController();
  mediaUploadController = controller;
  const tracker = operations.registerUpload({
    organizationId: org,
    label: filename,
    total: blob.size,
    abortController: controller,
  });
  mediaUploadHandle = tracker;

  try {
    const mediaAssetId = await mediaApi.uploadAsset(
      org,
      blob,
      { kind, name: filename, durationSeconds: durationSec },
      {
        signal: controller.signal,
        onReserved: (reserved) => tracker.setMediaId(reserved.id),
        onProgress: (info) => {
          uploadMediaProgress.value = info.percent;
          tracker.updateProgress(info);
        },
      },
    );
    tracker.markCompleted();
    if (org !== props.organizationId || rid !== activeRoomId.value || controller.signal.aborted)
      return false;
    const sent = await transmit({
      roomId: rid,
      kind: kind === 'document' ? 'file' : kind,
      mediaAssetId,
      replyToId,
      clientKey: crypto.randomUUID(),
    });
    if (!sent) return false;
    replyingTo.value = null;
    failedAttachment.value = null;
    attachmentError.value = '';
    void loadRooms();
    return true;
  } catch (err) {
    if (controller.signal.aborted || (err instanceof DOMException && err.name === 'AbortError')) {
      tracker.markCancelled();
    } else {
      const msg = err instanceof Error ? err.message : chatT('uploadFailed');
      tracker.markFailed(msg);
      failedAttachment.value = { kind, blob, filename, durationSec };
      attachmentError.value = msg;
      errorBanner.value = msg;
    }
    return false;
  } finally {
    if (mediaUploadController === controller) {
      mediaUploadController = null;
      mediaUploadHandle = null;
    }
    uploadMediaBusy.value = false;
    uploadMediaProgress.value = null;
  }
}

function inferChatMediaKind(file: File): 'image' | 'video' | 'audio' | 'document' {
  const mime = (file.type || '').toLowerCase();
  if (mime.startsWith('image/')) return 'image';
  if (mime.startsWith('video/')) return 'video';
  if (mime.startsWith('audio/')) return 'audio';
  return 'document';
}

async function queueAttachments(attachments: PendingAttachment[]): Promise<void> {
  if (roomDetails.value?.canWrite !== true) return;
  pendingAttachments.push(...attachments);
  if (drainingAttachments) return;
  drainingAttachments = true;
  try {
    let attachment: PendingAttachment | undefined;
    while ((attachment = pendingAttachments.shift()) !== undefined) {
      await uploadAndSendMedia(attachment);
    }
    isAttachingFile.value = false;
  } finally {
    drainingAttachments = false;
  }
}

function onFilesSelected(files: File[]): void {
  failedAttachment.value = null;
  attachmentError.value = '';
  void queueAttachments(
    files.map((file) => ({ kind: inferChatMediaKind(file), blob: file, filename: file.name })),
  );
}

function retryFailedAttachment(): void {
  const attachment = failedAttachment.value;
  if (!attachment || uploadMediaBusy.value) return;
  failedAttachment.value = null;
  attachmentError.value = '';
  void uploadAndSendMedia(attachment);
}

function onVoiceRecorded(payload: { blob: Blob; durationSeconds: number }): void {
  isRecordingVoice.value = false;
  void queueAttachments([
    {
      kind: 'voice',
      blob: payload.blob,
      filename: 'voice.webm',
      durationSec: payload.durationSeconds,
    },
  ]);
}

function onVideoNoteRecorded(payload: { blob: Blob; durationSeconds: number }): void {
  isRecordingVideo.value = false;
  void queueAttachments([
    {
      kind: 'video_note',
      blob: payload.blob,
      filename: 'video-note.webm',
      durationSec: payload.durationSeconds,
    },
  ]);
}

function onComposerPaste(event: ClipboardEvent): void {
  const files = Array.from(event.clipboardData?.files ?? []);
  if (files.length) {
    event.preventDefault();
    onFilesSelected(files);
  }
}

function onComposerDrop(event: DragEvent): void {
  if (event.defaultPrevented) return;
  const files = Array.from(event.dataTransfer?.files ?? []);
  if (files.length) {
    event.preventDefault();
    onFilesSelected(files);
  }
}

async function onReact(msg: ChatMessage, emoji: string): Promise<void> {
  if (!activeRoomId.value) return;
  try {
    const res = await chatApi.toggleReaction(
      props.organizationId,
      activeRoomId.value,
      msg.id,
      emoji,
    );
    msg.reactions = res.reactions;
  } catch {
    errorBanner.value = chatT('reactionFailed');
  }
}

async function onDeleteMessage(msg: ChatMessage, mode: 'for_me' | 'for_all'): Promise<void> {
  if (!activeRoomId.value) return;
  try {
    await chatApi.deleteMessage(props.organizationId, activeRoomId.value, msg.id, mode);
    if (mode === 'for_all') {
      msg.body = null;
      msg.deletedAt = new Date().toISOString();
      msg.deletedForAll = true;
      msg.media = null;
      msg.mediaAssetId = null;
    } else {
      messages.value = messages.value.filter((x) => x.id !== msg.id);
    }
  } catch {
    errorBanner.value = chatT('roomUpdateFailed');
  }
}

async function onPin(msgId: string | null): Promise<void> {
  if (!activeRoomId.value) return;
  try {
    const res = await chatApi.pinMessage(props.organizationId, activeRoomId.value, msgId);
    if (roomDetails.value) {
      roomDetails.value.pinnedMessageId = res.pinnedMessageId;
    }
    await openRoom(activeRoomId.value);
  } catch {
    errorBanner.value = chatT('roomUpdateFailed');
  }
}

async function onForwardTo(targetRoomId: string): Promise<void> {
  if (!forwardingMessage.value) return;
  const src = forwardingMessage.value;
  forwardingMessage.value = null;
  try {
    await chatApi.sendMessage(props.organizationId, targetRoomId, {
      forwardedFromMessageId: src.id,
    });
    await openRoom(targetRoomId);
  } catch {
    errorBanner.value = chatT('roomUpdateFailed');
  }
}

async function openNewChatModal(): Promise<void> {
  if (!isNewChatOpen.value) newRoomClientKey = crypto.randomUUID();
  isNewChatOpen.value = true;
  contactQuery.value = '';
  const org = props.organizationId;
  try {
    const res = await chatApi.listContacts(org, undefined, context.value);
    if (org !== props.organizationId || !isNewChatOpen.value) return;
    contacts.value = res.items;
    if (
      props.initialRecipientId &&
      res.items.some((contact) => contact.personId === props.initialRecipientId)
    ) {
      selectedContactIds.value = [props.initialRecipientId];
    }
  } catch {
    errorBanner.value = chatT('contactsUnavailable');
  }
}

function toggleContact(personId: string, selected: boolean): void {
  if (newRoomType.value === 'direct') {
    selectedContactIds.value = selected ? [personId] : [];
    return;
  }
  selectedContactIds.value = selected
    ? Array.from(new Set([...selectedContactIds.value, personId]))
    : selectedContactIds.value.filter((id) => id !== personId);
}

async function submitNewChat(): Promise<void> {
  if (!props.organizationId || creatingRoom.value) return;
  creatingRoom.value = true;
  const org = props.organizationId;
  try {
    const onlyContact =
      selectedContactIds.value.length === 1
        ? contacts.value.find((contact) => contact.personId === selectedContactIds.value[0])
        : undefined;
    const targetContext =
      context.value ??
      (onlyContact?.role === 'parent' && onlyContact.contextType && onlyContact.contextId
        ? { type: onlyContact.contextType, id: onlyContact.contextId }
        : undefined);
    const created = await chatApi.createRoom(org, {
      roomType: targetContext ? 'context' : newRoomType.value,
      title: newRoomTitle.value.trim() || undefined,
      memberPersonIds: newRoomType.value === 'organization' ? [] : selectedContactIds.value,
      includeAllOrgMembers: newRoomType.value === 'organization',
      contextType: targetContext?.type,
      contextId: targetContext?.id,
      body: newRoomFirstBody.value.trim() || undefined,
      clientKey: newRoomClientKey,
    });
    if (org !== props.organizationId) return;
    isNewChatOpen.value = false;
    newRoomTitle.value = '';
    newRoomFirstBody.value = '';
    selectedContactIds.value = [];
    await loadRooms();
    await openRoom(created.id);
  } catch {
    errorBanner.value = chatT('createUnavailable');
  } finally {
    creatingRoom.value = false;
  }
}

const canManageMembers = computed(() => {
  const role = roomDetails.value?.myRole;
  return role === 'owner' || role === 'admin' || role === 'moderator';
});

const addMemberOptions = computed(() => [
  { value: '', label: chatT('addMember') },
  ...availableToAdd.value.map((candidate) => ({
    value: candidate.personId,
    label: `${candidate.name} (${candidate.role})`,
  })),
]);
function memberRoleOptions(member: ChatMember) {
  const options = [];
  if (member.role === 'admin') options.push({ value: 'admin', label: chatT('roleAdmin') });
  options.push(
    { value: 'member', label: chatT('roleMember') },
    { value: 'moderator', label: chatT('roleModerator') },
    { value: 'readonly', label: chatT('roleReadonly') },
  );
  return options;
}
const availableToAdd = computed(() => {
  const existing = new Set((roomDetails.value?.members ?? []).map((m) => m.personId));
  return contacts.value.filter((c) => !existing.has(c.personId));
});

async function openMembersModal(): Promise<void> {
  isMembersOpen.value = true;
  if (props.organizationId && contacts.value.length === 0) {
    try {
      const res = await chatApi.listContacts(props.organizationId, undefined, context.value);
      contacts.value = res.items;
    } catch {
      errorBanner.value = chatT('contactsUnavailable');
    }
  }
}

async function addRoomMember(): Promise<void> {
  if (!activeRoomId.value || !selectedAddPersonId.value) return;
  try {
    await chatApi.addMember(props.organizationId, activeRoomId.value, selectedAddPersonId.value);
    selectedAddPersonId.value = '';
    roomDetails.value = await chatApi.getRoom(props.organizationId, activeRoomId.value);
    await loadRooms();
  } catch {
    errorBanner.value = chatT('memberUpdateFailed');
  }
}

async function removeRoomMember(personId: string): Promise<void> {
  if (!activeRoomId.value) return;
  try {
    await chatApi.removeMember(props.organizationId, activeRoomId.value, personId);
    roomDetails.value = await chatApi.getRoom(props.organizationId, activeRoomId.value);
    await loadRooms();
  } catch {
    errorBanner.value = chatT('memberUpdateFailed');
  }
}

async function changeMemberRole(member: ChatMember, value: string | string[]): Promise<void> {
  if (!activeRoomId.value) return;
  const roomId = activeRoomId.value;
  const role = Array.isArray(value) ? value[0] : value;
  if (role !== 'member' && role !== 'moderator' && role !== 'readonly') return;
  try {
    const updated = await chatApi.updateMember(props.organizationId, roomId, member.personId, role);
    if (roomId === activeRoomId.value) Object.assign(member, updated);
  } catch {
    errorBanner.value = chatT('memberUpdateFailed');
  }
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
  const room = activeRoomId.value;
  if (room && messagesBox.value) roomScrollTops.set(room, messagesBox.value.scrollTop);
  if (room && !editingMessage.value) {
    void chatApi
      .saveDraft(props.organizationId, room, composerText.value || null, replyingTo.value?.id)
      .catch(() => undefined);
  }
  clearActiveRoom();
  emit('close-room');
}

async function leaveCurrentRoom(): Promise<void> {
  if (!activeRoomId.value) return;
  await chatApi.leaveRoom(props.organizationId, activeRoomId.value);
  isMembersOpen.value = false;
  clearActiveRoom();
  emit('close-room');
  await loadRooms();
}

function openMessageMenu(msg: ChatMessage, event?: MouseEvent | KeyboardEvent): void {
  if (msg.deletedAt || msg.optimisticPending) return;
  messageMenuTarget.value = msg;
  messageMenuPoint.value = null;
  messageMenuAnchor.value = null;
  if (event instanceof MouseEvent && event.type === 'contextmenu') {
    messageMenuPoint.value = { x: event.clientX, y: event.clientY };
  } else if (event?.currentTarget instanceof HTMLElement) {
    messageMenuAnchor.value = event.currentTarget;
  }
  messageMenuOpen.value = true;
}

function onMessageMenuSelect(item: MenuItem): void {
  const message = messageMenuTarget.value;
  if (!message) return;
  if (item.id === 'reply') {
    replyingTo.value = message;
    editingMessage.value = null;
  } else if (item.id === 'forward') {
    forwardingMessage.value = message;
  } else if (item.id === 'pin') {
    void onPin(message.id);
  } else if (item.id === 'edit') {
    editingMessage.value = message;
    composerText.value = message.body || '';
  } else if (item.id === 'delete-me') {
    void onDeleteMessage(message, 'for_me');
  } else if (item.id === 'delete-all') {
    void onDeleteMessage(message, 'for_all');
  }
}

async function syncActiveRoomOnReconnect(): Promise<void> {
  if (!props.organizationId) return;
  await loadRooms();
  if (!activeRoomId.value) return;
  const generation = roomLoadGeneration;
  try {
    const res = await chatApi.listMessages(
      props.organizationId,
      activeRoomId.value,
      context.value ? { context: context.value } : undefined,
    );
    if (generation !== roomLoadGeneration) return;
    const latest = [...res.items].reverse();
    const cutoff = latest[0];
    const retained = messages.value.filter(
      (message) =>
        message.optimisticPending ||
        (res.hasMore && cutoff && Date.parse(message.createdAt) < Date.parse(cutoff.createdAt)),
    );
    const serverKeys = new Set(latest.map((message) => message.clientKey));
    const byId = new Map(
      retained
        .filter((message) => !message.clientKey || !serverKeys.has(message.clientKey))
        .map((message) => [message.id, message]),
    );
    for (const message of latest) byId.set(message.id, message);
    messages.value = Array.from(byId.values()).sort(
      (a, b) => Date.parse(a.createdAt) - Date.parse(b.createdAt) || a.id.localeCompare(b.id),
    );
  } catch (error) {
    if (
      generation === roomLoadGeneration &&
      error instanceof ApiError &&
      [403, 404].includes(error.status)
    ) {
      clearActiveRoom(true);
      emit('close-room');
    }
  }
}

function isMuted(room: ChatRoomSummary): boolean {
  return room.mutedUntil !== null && Date.parse(room.mutedUntil) > Date.now();
}

async function toggleRoomPin(): Promise<void> {
  const room = activeRoom.value;
  if (!room) return;
  try {
    const updated = await chatApi.updatePreferences(props.organizationId, room.id, {
      pinnedOrder: room.pinnedOrder === null ? 0 : null,
    });
    if (roomDetails.value?.id === room.id) roomDetails.value.pinnedOrder = updated.pinnedOrder;
    await loadRooms();
  } catch {
    errorBanner.value = chatT('roomUpdateFailed');
  }
}

async function toggleArchiveRoom(): Promise<void> {
  if (!activeRoom.value) return;
  const room = activeRoom.value;
  try {
    await chatApi.updatePreferences(props.organizationId, room.id, { archived: !room.archivedAt });
    if (activeRoom.value?.id === room.id) closeRoom();
    await loadRooms();
  } catch {
    errorBanner.value = chatT('roomUpdateFailed');
  }
}

async function toggleMuteRoom(): Promise<void> {
  if (!activeRoom.value) return;
  const room = activeRoom.value;
  try {
    const updated = await chatApi.updatePreferences(props.organizationId, room.id, {
      mutedMinutes: isMuted(room) ? 0 : 480,
    });
    if (roomDetails.value?.id === room.id) roomDetails.value.mutedUntil = updated.mutedUntil;
  } catch {
    errorBanner.value = chatT('roomUpdateFailed');
  }
}

watch(searchQuery, (val) => {
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    void loadRooms();
    if (val.trim().length >= 2 && props.organizationId) {
      searchLoading.value = true;
      void chatApi
        .searchMessages(props.organizationId, val.trim(), undefined, context.value)
        .then((r) => {
          if (val === searchQuery.value) searchResults.value = r.items;
        })
        .catch(() => {
          if (val === searchQuery.value) searchResults.value = [];
        })
        .finally(() => {
          if (val === searchQuery.value) searchLoading.value = false;
        });
    } else {
      searchResults.value = [];
      searchLoading.value = false;
    }
  }, 300);
});

watch(tab, () => {
  void loadRooms();
});

watch(
  () => [props.organizationId, props.currentPersonId, props.contextId] as const,
  ([org, personId], prev) => {
    if (prev && (prev[0] !== org || prev[1] !== personId)) {
      clearActiveRoom();
      offlineQueue.value = [];
      searchResults.value = [];
      roomListGeneration++;
      rooms.value = [];
      unsubRoom?.();
      unsubRoom = null;
      activeRoomId.value = props.initialRoomId;
    }
    unsubUser?.();
    unsubOrg?.();
    if (!org) return;
    if (props.currentPersonId) {
      unsubUser = realtimeClient.subscribe(`user:${props.currentPersonId}`, handleUserOrOrgEvent);
    }
    unsubOrg = realtimeClient.subscribe(`org:${org}`, handleUserOrOrgEvent);
    void loadRooms().then(() => {
      if (org !== props.organizationId || personId !== props.currentPersonId) return;
      if (
        activeRoomId.value &&
        (!roomDetails.value || roomDetails.value.id !== activeRoomId.value)
      ) {
        void openRoom(activeRoomId.value, props.initialMessageId || undefined);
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
    if (startNew && (!previous?.[3] || recipient !== previous?.[2])) void openNewChatModal();
    if (
      previous &&
      roomId &&
      (roomId !== activeRoomId.value || (messageId && messageId !== previous[1]))
    )
      void openRoom(roomId, messageId);
    if (!roomId && activeRoomId.value && !startNew) clearActiveRoom();
  },
  { immediate: true },
);

let hadDisconnect = false;
function fitComposerToViewport(): void {
  const viewport = window.visualViewport;
  keyboardOffset.value =
    viewport && viewport.scale === 1 ? Math.max(0, window.innerHeight - viewport.height) : 0;
}

watch([messagesBox, messagesContent], observeTimeline, { flush: 'post' });

onMounted(() => {
  unsubStatus = realtimeClient.onStatusChange((st) => {
    wsStatus.value = st;
    if (st === 'disconnected') {
      hadDisconnect = true;
    } else if (st === 'connected') {
      void flushOfflineQueue();
      if (hadDisconnect) {
        hadDisconnect = false;
        void syncActiveRoomOnReconnect();
      }
    }
  });
  window.addEventListener('online', flushOfflineQueue);
  window.visualViewport?.addEventListener('resize', fitComposerToViewport);
  window.visualViewport?.addEventListener('scroll', fitComposerToViewport);
  fitComposerToViewport();
  typingGcTimer = setInterval(() => {
    const now = Date.now();
    const copy = { ...typingUsers.value };
    let changed = false;
    for (const [k, v] of Object.entries(copy)) {
      if (v.expiresAt <= now) {
        delete copy[k];
        changed = true;
      }
    }
    if (changed) typingUsers.value = copy;
  }, 1500);
});

onBeforeUnmount(() => {
  roomListGeneration++;
  roomLoadGeneration++;
  cancelMediaUpload();
  timelineObserver?.disconnect();
  timelineObserver = null;
  unsubStatus?.();
  unsubRoom?.();
  unsubUser?.();
  unsubOrg?.();
  window.removeEventListener('online', flushOfflineQueue);
  window.visualViewport?.removeEventListener('resize', fitComposerToViewport);
  window.visualViewport?.removeEventListener('scroll', fitComposerToViewport);
  if (cursorTimer) clearTimeout(cursorTimer);
  if (draftTimer) clearTimeout(draftTimer);
  if (typingStopTimer) clearTimeout(typingStopTimer);
  if (searchTimer) clearTimeout(searchTimer);
  if (roomListRefresh) clearTimeout(roomListRefresh);
  if (highlightTimer) clearTimeout(highlightTimer);
  if (typingGcTimer) clearInterval(typingGcTimer);
});
</script>

<template>
  <section
    class="uchat"
    :class="{ 'uchat--has-active': Boolean(activeRoomId) }"
    :style="{ '--uchat-keyboard-offset': keyboardOffset + 'px' }"
  >
    <aside class="uchat__sidebar">
      <div class="uchat__sidebar-top">
        <div>
          <h2 class="uchat__title">{{ chatT('title') }}</h2>
          <span class="uchat__ws-pill">
            <span
              class="uchat__dot"
              :class="{
                'uchat__dot--online': wsStatus === 'connected',
                'uchat__dot--connecting': wsStatus === 'connecting',
              }"
            />
            {{ wsStatusLabel() }}
          </span>
        </div>
        <AppButton
          size="s"
          variant="primary"
          @click="openNewChatModal"
        >
          {{ chatT('newChat') }}
        </AppButton>
      </div>

      <div class="uchat__search">
        <AppInput
          id="uchat-search"
          v-model="searchQuery"
          :label="chatT('searchPlaceholder')"
          hide-label
          :placeholder="chatT('searchPlaceholder')"
        />
      </div>

      <div class="uchat__tabs">
        <button
          v-for="key in ['all', 'unread', 'group', 'archived'] as const"
          :key="key"
          type="button"
          class="uchat__tab"
          :class="{ 'uchat__tab--active': tab === key }"
          @click="tab = key"
        >
          {{
            key === 'all'
              ? chatT('tabAll')
              : key === 'unread'
                ? chatT('tabUnread')
                : key === 'group'
                  ? chatT('tabGroups')
                  : chatT('tabArchived')
          }}
        </button>
      </div>

      <div
        v-if="searchResults.length > 0 || searchLoading || showSearchEmpty"
        class="uchat__search"
      >
        <div class="uchat__header-meta">{{ chatT('searchMessagesTitle') }}</div>
        <p
          v-if="searchLoading"
          class="uchat__search-state"
          role="status"
        >
          {{ chatT('loadingMessages') }}
        </p>
        <p
          v-else-if="showSearchEmpty"
          class="uchat__search-state"
          role="status"
        >
          {{ chatT('noSearchResults') }}
        </p>
        <button
          v-for="hit in searchResults"
          :key="hit.id"
          type="button"
          class="uchat__room-btn"
          @click="jumpToMessage(hit.roomId, hit.id)"
        >
          <strong>{{ hit.roomTitle }} — {{ hit.senderName }}</strong>
          <span class="uchat__room-preview">{{ hit.body }}</span>
        </button>
      </div>

      <ul class="uchat__rooms">
        <li
          v-if="roomsLoading && rooms.length === 0"
          class="uchat__empty"
          role="status"
        >
          {{ chatT('loadingRooms') }}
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
            @click="openRoom(room.id)"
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
                  v-if="room.lastMessageAt"
                  class="uchat__room-time"
                >
                  {{ formatRoomTime(room.lastMessageAt) }}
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
    </aside>

    <main
      class="uchat__main"
      @touchstart.passive="onRoomTouchStart"
      @touchend.passive="onRoomTouchEnd"
    >
      <p
        v-if="errorBanner"
        class="uchat__error"
        role="alert"
      >
        {{ errorBanner }}
      </p>
      <template v-if="activeRoom">
        <header class="uchat__header">
          <div>
            <div class="uchat__room-name">
              <AppIconButton
                :label="chatT('backToChats')"
                @click="closeRoom"
                variant="secondary"
                size="s"
              >
                <AppIcon
                  name="arrow-left"
                  :size="18"
                />
              </AppIconButton>
              <strong>
                {{
                  activeRoom.roomType === 'direct'
                    ? activeRoom.peerName || activeRoom.title
                    : activeRoom.title
                }}
              </strong>
            </div>
            <div class="uchat__header-meta">
              <span v-if="activeTypingText">{{ activeTypingText }}</span>
              <span v-else-if="activeRoom.roomType === 'direct' && activeRoom.peerPresence">
                {{
                  activeRoom.peerPresence.status === 'online' ? chatT('online') : chatT('offline')
                }}
              </span>
              <span v-else>{{ activeRoom.memberCount }} {{ chatT('membersCount') }}</span>
            </div>
          </div>
          <div class="uchat__msg-actions">
            <AppIconButton
              :label="chatT('membersTitle')"
              @click="openMembersModal"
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
              @click="toggleMuteRoom"
              variant="secondary"
              size="s"
            >
              {{ isMuted(activeRoom) ? chatT('unmuteRoom') : chatT('muteRoom') }}
            </AppButton>
            <AppButton
              type="button"
              @click="toggleRoomPin"
              variant="secondary"
              size="s"
            >
              {{ activeRoom.pinnedOrder !== null ? chatT('unpinRoom') : chatT('pinRoom') }}
            </AppButton>
            <AppButton
              type="button"
              @click="toggleArchiveRoom"
              variant="secondary"
              size="s"
            >
              {{ activeRoom.archivedAt ? chatT('unarchiveRoom') : chatT('archiveRoom') }}
            </AppButton>
          </div>
        </header>

        <div
          v-if="roomDetails?.pinnedMessage"
          class="uchat__pin-bar"
        >
          <span
            style="cursor: pointer"
            @click="
              roomDetails.pinnedMessage?.id &&
              jumpToMessage(activeRoomId, String(roomDetails.pinnedMessage.id))
            "
          >
            <strong>{{ chatT('pinnedLabel') }}</strong>
            {{ String(roomDetails.pinnedMessage.body || roomDetails.pinnedMessage.kind || '') }}
          </span>
          <AppButton
            type="button"
            @click="onPin(null)"
            variant="secondary"
            size="s"
          >
            {{ chatT('unpin') }}
          </AppButton>
        </div>

        <div
          ref="messagesBox"
          class="uchat__messages"
          @scroll="onMessagesScroll"
        >
          <AppButton
            v-if="hasMoreMessages"
            type="button"
            class="uchat__load-older"
            :disabled="loadingOlder"
            @click="loadOlderMessages"
            variant="secondary"
            size="s"
          >
            {{ loadingOlder ? chatT('loadingOlder') : chatT('loadOlder') }}
          </AppButton>

          <div
            ref="messagesContent"
            class="uchat__message-list"
          >
            <p
              v-if="roomLoading"
              class="uchat__empty"
              role="status"
            >
              {{ chatT('loadingMessages') }}
            </p>
            <p
              v-else-if="messages.length === 0"
              class="uchat__empty"
            >
              {{ chatT('emptyMessages') }}
            </p>

            <template
              v-for="msg in messages"
              :key="msg.id"
            >
              <div
                v-if="metaFor(msg).dayLabel"
                class="uchat__day"
                role="separator"
              >
                {{ metaFor(msg).dayLabel }}
              </div>
              <article
                :data-message-id="msg.id"
                class="uchat__msg"
                :class="{
                  'uchat__msg--mine': msg.senderPersonId === currentPersonId,
                  'uchat__msg--deleted': Boolean(msg.deletedAt),
                  'uchat__msg--highlighted': highlightedMessageId === msg.id,
                  'uchat__msg--continuation': !metaFor(msg).dayLabel && !metaFor(msg).showSender,
                }"
                @contextmenu.prevent="openMessageMenu(msg, $event)"
              >
                <div
                  v-if="metaFor(msg).showSender"
                  class="uchat__msg-sender"
                >
                  {{ msg.senderName }}
                </div>

                <div
                  v-if="msg.forwardedFromMessageId"
                  class="uchat__header-meta"
                >
                  {{ chatT('forwardedBadge') }}
                </div>

                <div
                  v-if="msg.replyTo"
                  class="uchat__msg-quote"
                  style="cursor: pointer"
                  @click="jumpToMessage(activeRoomId, msg.replyTo.id)"
                >
                  {{ msg.replyTo.body || '...' }}
                </div>

                <div
                  v-if="msg.deletedAt"
                  class="uchat__msg-body"
                >
                  {{ chatT('deletedPlaceholder') }}
                </div>
                <template v-else>
                  <VoiceMessagePlayer
                    v-if="msg.kind === 'voice' && messageAssetId(msg)"
                    :track-key="messagePlayback(msg).trackKey"
                    :resolve-source="messagePlayback(msg).resolveSource"
                    :duration-hint="msg.media?.duration ?? undefined"
                    :title="msg.media?.name"
                    @start="activateMessageAudioQueue(msg)"
                  />
                  <AudioPlayer
                    v-else-if="msg.kind === 'audio' && messageAssetId(msg)"
                    :track-key="messagePlayback(msg).trackKey"
                    :resolve-source="messagePlayback(msg).resolveSource"
                    :duration-hint="msg.media?.duration ?? undefined"
                    :title="msg.media?.name || t('media.audio')"
                    :show-download="true"
                    @start="activateMessageAudioQueue(msg)"
                  />
                  <VideoNotePlayer
                    v-else-if="msg.kind === 'video_note' && messageAssetId(msg)"
                    :track-key="messagePlayback(msg).trackKey"
                    :resolve-source="messagePlayback(msg).resolveSource"
                  />
                  <VideoPlayer
                    v-else-if="msg.kind === 'video' && messageAssetId(msg)"
                    :track-key="messagePlayback(msg).trackKey"
                    :resolve-source="messagePlayback(msg).resolveSource"
                    :title="msg.media?.name || t('media.video')"
                  />
                  <MediaPlayer
                    v-else-if="attachmentsById.has(msg.id)"
                    :key="JSON.stringify([organizationId, currentPersonId, activeRoomId, msg.id])"
                    :file="attachmentsById.get(msg.id)"
                    :collection="attachmentFiles"
                  />
                  <div
                    v-else-if="msg.kind === 'activity_card'"
                    class="uchat__msg-quote"
                  >
                    <strong>{{ String(msg.metadata?.title || 'Activity') }}</strong>
                    <div v-if="msg.metadata?.activityId">
                      <RouterLink :to="`/activities/${String(msg.metadata.activityId)}/run`">
                        {{ chatT('openActivity') }}
                      </RouterLink>
                    </div>
                  </div>
                  <div
                    v-else-if="msg.media || msg.mediaAssetId"
                    class="uchat__attachment-unavailable"
                    role="status"
                  >
                    <AppIcon
                      name="file-text"
                      :size="18"
                    />
                    <span>{{ msg.media?.name || kindLabel(msg.kind) }}</span>
                    <small>{{ chatT('attachmentUnavailable') }}</small>
                  </div>
                  <div
                    v-if="msg.body"
                    class="uchat__msg-body"
                  >
                    {{ msg.body }}
                  </div>
                </template>

                <div
                  v-if="msg.reactions?.length"
                  class="uchat__reactions"
                >
                  <button
                    v-for="r in msg.reactions"
                    :key="r.emoji"
                    type="button"
                    class="uchat__reaction"
                    v-tooltip="true"
                    :aria-label="chatT(reactionAppearance(r.emoji).label) + ': ' + r.count"
                    :aria-pressed="r.reacted"
                    @click="onReact(msg, r.emoji)"
                  >
                    <AppIcon
                      :name="reactionAppearance(r.emoji).icon"
                      :size="16"
                    />
                    {{ r.count }}
                  </button>
                </div>

                <div class="uchat__msg-footer">
                  <span>
                    {{ msg.optimisticPending ? chatT('queuedOffline') : metaFor(msg).timeLabel }}
                    <template v-if="msg.editedAt">· {{ chatT('editedBadge') }}</template>
                    <AppIconButton
                      :label="chatT('retry')"
                      v-if="
                        msg.optimisticFailed &&
                        offlineQueue.some((item) => item.clientKey === msg.clientKey)
                      "
                      @click="flushOfflineQueue"
                      variant="secondary"
                      size="s"
                    >
                      <AppIcon
                        name="restart"
                        :size="18"
                      />
                    </AppIconButton>
                    <template
                      v-if="msg.senderPersonId === currentPersonId && !msg.optimisticPending"
                    >
                      <span
                        role="img"
                        :class="{ uchat__read: msg.isReadByPeer }"
                        :aria-label="
                          chatT(
                            msg.isReadByPeer
                              ? 'messageRead'
                              : msg.isDeliveredToPeer
                                ? 'messageDelivered'
                                : 'messageSent',
                          )
                        "
                      >
                        <AppIcon
                          :name="msg.isReadByPeer || msg.isDeliveredToPeer ? 'read-all' : 'check'"
                          :size="16"
                        />
                      </span>
                    </template>
                  </span>

                  <div
                    v-if="!msg.deletedAt && !msg.optimisticPending"
                    class="uchat__msg-actions"
                  >
                    <AppIconButton
                      v-for="reaction in quickReactions"
                      :key="reaction.key"
                      size="s"
                      :label="chatT(reaction.label)"
                      :aria-pressed="
                        msg.reactions.some((item) => item.emoji === reaction.key && item.reacted)
                      "
                      @click="onReact(msg, reaction.key)"
                    >
                      <AppIcon
                        :name="reaction.icon"
                        :size="18"
                      />
                    </AppIconButton>
                    <AppIconButton
                      :label="chatT('reply')"
                      @click="replyingTo = msg"
                      variant="secondary"
                      size="s"
                    >
                      <AppIcon
                        name="reply"
                        :size="18"
                      />
                    </AppIconButton>
                    <AppIconButton
                      :label="chatT('moreActions')"
                      @click.stop="openMessageMenu(msg, $event)"
                      variant="secondary"
                      size="s"
                    >
                      <AppIcon
                        name="more-horizontal"
                        :size="18"
                      />
                    </AppIconButton>
                  </div>
                </div>
              </article>
            </template>
          </div>

          <AppButton
            v-if="!stickToBottom"
            type="button"
            class="uchat__jump"
            @click="scrollToBottom(true)"
            variant="secondary"
            size="s"
          >
            {{ newBelowLabel }}
          </AppButton>
        </div>

        <footer
          v-if="roomDetails?.canWrite"
          class="uchat__composer"
          @dragover.prevent
          @drop="onComposerDrop"
        >
          <div
            v-if="editingMessage || replyingTo"
            class="uchat__pin-bar"
          >
            <span>
              <strong>{{ editingMessage ? chatT('editingTitle') : chatT('replyingTitle') }}</strong>
              :
              {{ (editingMessage || replyingTo)?.body || '...' }}
            </span>
            <AppIconButton
              :label="chatT(editingMessage ? 'cancelEdit' : 'cancelReply')"
              @click="
                editingMessage = null;
                replyingTo = null;
                composerText = '';
              "
              variant="secondary"
              size="s"
            >
              <AppIcon
                name="close"
                :size="18"
              />
            </AppIconButton>
          </div>

          <AudioRecorder
            v-if="isRecordingVoice"
            auto-start
            @record-complete="onVoiceRecorded"
            @cancel="isRecordingVoice = false"
          />
          <VideoNoteRecorder
            v-else-if="isRecordingVideo"
            @record-complete="onVideoNoteRecorded"
            @cancel="isRecordingVideo = false"
          />

          <AppFileDropzone
            v-if="isAttachingFile || uploadMediaBusy || failedAttachment"
            compact
            multiple
            :busy="uploadMediaBusy"
            :progress="uploadMediaProgress"
            :cancellable="uploadMediaBusy"
            :status-text="uploadMediaBusy ? chatT('attachFile') : ''"
            :error="attachmentError"
            :retryable="Boolean(failedAttachment)"
            :retry-label="chatT('retryUpload')"
            @select="onFilesSelected"
            @cancel="cancelMediaUpload"
            @retry="retryFailedAttachment"
          />

          <div class="uchat__composer-row">
            <div class="uchat__composer-actions">
              <AppButton
                size="s"
                variant="secondary"
                icon="microphone"
                :label="chatT('voiceMessage')"
                :aria-pressed="isRecordingVoice"
                @click="isRecordingVoice = !isRecordingVoice"
              />
              <AppButton
                size="s"
                variant="secondary"
                icon="video-camera"
                :label="chatT('videoNote')"
                :aria-pressed="isRecordingVideo"
                @click="isRecordingVideo = !isRecordingVideo"
              />
              <AppButton
                size="s"
                variant="secondary"
                icon="paperclip"
                :label="chatT('attachFile')"
                :aria-pressed="isAttachingFile"
                @click="isAttachingFile = !isAttachingFile"
              />
            </div>
            <AppInput
              id="uchat-composer"
              v-model="composerText"
              class="uchat__composer-input"
              :label="chatT('messagePlaceholder')"
              hide-label
              multiline
              auto-grow
              :max-rows="6"
              :rows="1"
              :placeholder="chatT('messagePlaceholder')"
              @input="onComposerInput"
              @paste="onComposerPaste"
              @keydown.enter.exact="onComposerEnter"
            />
            <AppButton
              :icon="editingMessage ? 'check' : 'send'"
              :label="editingMessage ? chatT('saveEdit') : chatT('send')"
              variant="primary"
              @click="sendTextMessage"
            />
          </div>
        </footer>
        <footer
          v-else
          class="uchat__composer uchat__composer--readonly"
        >
          <p class="uchat__readonly">{{ chatT('readOnlyNotice') }}</p>
        </footer>
      </template>

      <div
        v-else
        class="uchat__empty"
      >
        {{ chatT('selectRoomHint') }}
      </div>
    </main>

    <AppDialog
      v-model="isNewChatOpen"
      :title="chatT('newChat')"
      size="m"
    >
      <div
        v-if="!context"
        class="uchat__tabs"
      >
        <button
          v-for="rt in ['direct', 'group', 'organization', 'support'] as const"
          :key="rt"
          type="button"
          class="uchat__tab"
          :class="{ 'uchat__tab--active': newRoomType === rt }"
          @click="newRoomType = rt"
        >
          {{
            rt === 'direct'
              ? chatT('roomTypeDirect')
              : rt === 'group'
                ? chatT('roomTypeGroup')
                : rt === 'support'
                  ? chatT('roomTypeSupport')
                  : chatT('roomTypeOrg')
          }}
        </button>
      </div>
      <AppInput
        id="uchat-new-title"
        v-model="newRoomTitle"
        :label="chatT('roomTitleLabel')"
      />
      <div
        v-if="newRoomType !== 'organization'"
        class="uchat__contact-block"
      >
        <div class="uchat__header-meta">{{ chatT('selectParticipants') }}</div>
        <AppInput
          id="uchat-contact-search"
          v-model="contactQuery"
          :label="chatT('searchContacts')"
          :placeholder="chatT('searchContacts')"
          hide-label
        />
        <div class="uchat__contact-list">
          <AppCheckbox
            v-for="c in filteredContacts"
            :id="`chat-contact-${c.personId}`"
            :key="c.personId"
            :label="`${c.name} (${c.role})`"
            :model-value="selectedContactIds.includes(c.personId)"
            @update:model-value="toggleContact(c.personId, $event)"
          />
          <p
            v-if="filteredContacts.length === 0"
            class="uchat__empty"
          >
            {{ contacts.length === 0 ? chatT('noContacts') : chatT('noSearchResults') }}
          </p>
        </div>
      </div>
      <AppInput
        id="uchat-new-body"
        v-model="newRoomFirstBody"
        :label="chatT('firstMessage')"
      />
      <template #footer>
        <AppButton
          :disabled="
            creatingRoom ||
            (newRoomType !== 'organization' &&
              (selectedContactIds.length === 0 ||
                (newRoomType === 'direct' && selectedContactIds.length !== 1)))
          "
          variant="primary"
          @click="submitNewChat"
        >
          {{ chatT('createRoom') }}
        </AppButton>
        <AppButton
          variant="ghost"
          @click="isNewChatOpen = false"
        >
          {{ chatT('cancelEdit') }}
        </AppButton>
      </template>
    </AppDialog>

    <AppDialog
      v-model="forwardingOpen"
      :title="chatT('forwardingTitle')"
      size="s"
    >
      <div class="uchat__contact-list">
        <button
          v-for="r in rooms"
          :key="r.id"
          type="button"
          class="uchat__room-btn"
          @click="onForwardTo(r.id)"
        >
          {{ r.peerName || r.title }}
        </button>
      </div>
      <template #footer>
        <AppButton
          variant="ghost"
          @click="forwardingMessage = null"
        >
          {{ chatT('cancelEdit') }}
        </AppButton>
      </template>
    </AppDialog>

    <AppDialog
      v-if="roomDetails"
      v-model="isMembersOpen"
      :title="`${chatT('membersTitle')} (${roomDetails.members.length})`"
      size="l"
    >
      <div
        v-for="m in roomDetails.members"
        :key="m.personId"
        class="uchat__member-row"
      >
        <span>
          <span
            v-if="m.presence"
            class="uchat__dot"
            :class="{ 'uchat__dot--online': m.presence.status === 'online' }"
          />
          {{ m.name }} · {{ m.role }}
        </span>
        <AppDropdown
          v-if="
            roomDetails.myRole === 'owner' &&
            roomDetails.roomType !== 'direct' &&
            m.personId !== currentPersonId &&
            m.role !== 'owner'
          "
          :id="`chat-member-role-${m.personId}`"
          :label="chatT('memberRole') + ' ' + m.name"
          :model-value="m.role"
          :options="memberRoleOptions(m)"
          size="s"
          @update:model-value="changeMemberRole(m, $event)"
        />
        <AppButton
          v-if="canManageMembers && m.personId !== currentPersonId && m.role !== 'owner'"
          type="button"
          @click="removeRoomMember(m.personId)"
          variant="secondary"
          size="s"
        >
          {{ chatT('removeMember') }}
        </AppButton>
      </div>

      <div
        v-if="canManageMembers && roomDetails.roomType !== 'direct' && availableToAdd.length > 0"
        class="uchat__composer-row"
      >
        <AppDropdown
          id="chat-add-member"
          v-model="selectedAddPersonId"
          class="uchat__member-picker"
          :label="chatT('addMember')"
          :options="addMemberOptions"
          size="s"
        />
        <AppButton
          size="s"
          variant="primary"
          :disabled="!selectedAddPersonId"
          @click="addRoomMember"
        >
          {{ chatT('addMember') }}
        </AppButton>
      </div>

      <template #footer>
        <AppButton
          v-if="roomDetails.roomType !== 'direct'"
          variant="ghost"
          @click="leaveCurrentRoom"
        >
          {{ chatT('leaveRoom') }}
        </AppButton>
        <AppButton
          variant="ghost"
          @click="isMembersOpen = false"
        >
          {{ chatT('close') }}
        </AppButton>
      </template>
    </AppDialog>

    <AppMenu
      v-model="messageMenuOpen"
      :items="messageMenuItems"
      :label="chatT('moreActions')"
      :anchor="messageMenuAnchor"
      :point="messageMenuPoint"
      @select="onMessageMenuSelect"
    />
  </section>
</template>
