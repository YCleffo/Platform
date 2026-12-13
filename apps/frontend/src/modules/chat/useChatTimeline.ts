import { nextTick, onBeforeUnmount, onMounted, ref, watch, type ComputedRef, type Ref } from 'vue';
import { chatApi, type ChatMessage } from './chatApi';
import { useAppearance } from '@/app/appearance';
import { chatT } from './chatI18n';
import type { ChatContext } from './chatTypes';
import {
  isNearTimelineBottom,
  readTimelineAnchor,
  restoreTimelineAnchor,
  type TimelineAnchor,
} from './timelineScroll';

const MAX_TIMELINE_MESSAGES = 400;

export function useChatTimeline(options: {
  organizationId: Ref<string>;
  currentPersonId: Ref<string>;
  activeRoomId: Ref<string>;
  messages: Ref<ChatMessage[]>;
  hasNewerMessages: Ref<boolean>;
  context: ComputedRef<ChatContext | undefined>;
  onError: (message: string) => void;
  onRoomRead: (roomId: string) => void;
}) {
  const messagesBox = ref<HTMLElement | null>(null);
  const { reducedMotion } = useAppearance();
  const messagesContent = ref<HTMLElement | null>(null);
  const hasMoreMessages = ref(false);
  const loadingOlder = ref(false);
  const stickToBottom = ref(true);
  const jumpingToBottom = ref(false);
  const newBelowCount = ref(0);
  const highlightedMessageId = ref('');
  const roomScrollTops = new Map<string, number>();

  let timelineObserver: ResizeObserver | null = null;
  let highlightTimer: ReturnType<typeof setTimeout> | null = null;
  let cursorTimer: ReturnType<typeof setTimeout> | null = null;
  let readReceiptTimer: ReturnType<typeof setTimeout> | null = null;
  let timelineAnchor: TimelineAnchor | null = null;
  let anchorCaptureFrame: number | null = null;
  let prependAdjusting = false;

  function rememberScroll(roomId: string): void {
    if (roomId && messagesBox.value) {
      roomScrollTops.set(roomId, messagesBox.value.scrollTop);
    }
  }

  function restoreRoomScroll(roomId: string): boolean {
    if (!roomScrollTops.has(roomId) || !messagesBox.value) return false;
    messagesBox.value.scrollTop = roomScrollTops.get(roomId)!;
    updateStickToBottom();
    return true;
  }

  function shouldMarkRead(): boolean {
    return (
      document.visibilityState === 'visible' &&
      !options.hasNewerMessages.value &&
      (stickToBottom.value || jumpingToBottom.value)
    );
  }

  function scheduleReadReceipt(): void {
    const latest = options.messages.value[options.messages.value.length - 1];
    if (!latest || latest.optimisticPending || latest.deletedAt) return;
    const organization = options.organizationId.value;
    const room = options.activeRoomId.value;
    const person = options.currentPersonId.value;
    if (!room) return;
    if (readReceiptTimer) clearTimeout(readReceiptTimer);
    readReceiptTimer = setTimeout(() => {
      readReceiptTimer = null;
      if (
        organization !== options.organizationId.value ||
        room !== options.activeRoomId.value ||
        person !== options.currentPersonId.value ||
        !shouldMarkRead()
      ) {
        return;
      }
      const newest = options.messages.value[options.messages.value.length - 1];
      if (!newest || newest.optimisticPending || newest.deletedAt) return;
      void chatApi
        .markRead(organization, room, newest.id)
        .then(() => options.onRoomRead(room))
        .catch(() => undefined);
    }, 120);
  }

  function scheduleCursor(message: ChatMessage): void {
    const organization = options.organizationId.value;
    const room = message.roomId;
    const person = options.currentPersonId.value;
    if (cursorTimer) clearTimeout(cursorTimer);
    cursorTimer = setTimeout(() => {
      cursorTimer = null;
      if (
        organization !== options.organizationId.value ||
        room !== options.activeRoomId.value ||
        person !== options.currentPersonId.value
      ) {
        return;
      }
      if (message.senderPersonId !== person) {
        void chatApi.acknowledgeDelivery(organization, room, message.id).catch(() => undefined);
      }
      if (!message.optimisticPending && !message.deletedAt && shouldMarkRead()) {
        scheduleReadReceipt();
      }
    }, 120);
  }

  async function loadOlderMessages(): Promise<void> {
    if (
      !options.activeRoomId.value ||
      !options.organizationId.value ||
      loadingOlder.value ||
      !hasMoreMessages.value
    ) {
      return;
    }
    const oldest = options.messages.value[0];
    if (!oldest?.seq) return;
    const loadingRoomId = options.activeRoomId.value;
    loadingOlder.value = true;
    stickToBottom.value = false;
    newBelowCount.value = 0;
    const element = messagesBox.value;
    const previousHeight = element?.scrollHeight ?? 0;
    const anchor = readTimelineAnchor(element);
    try {
      const generation = roomLoadGeneration();
      const top = element?.scrollTop ?? 0;
      const result = await chatApi.listMessages(options.organizationId.value, loadingRoomId, {
        beforeSeq: oldest.seq,
        context: options.context.value,
      });
      if (generation !== roomLoadGeneration() || loadingRoomId !== options.activeRoomId.value)
        return;
      hasMoreMessages.value = result.hasMore;
      const older = [...result.items].reverse();
      const existingIds = new Set(options.messages.value.map((message) => message.id));
      const uniqueOlder = older.filter((message) => !existingIds.has(message.id));
      if (uniqueOlder.length > 0) {
        prependAdjusting = true;
        options.messages.value = [...uniqueOlder, ...options.messages.value];
        await nextTick();
        if (!restoreAnchor(anchor) && element) {
          element.scrollTop = top + element.scrollHeight - previousHeight;
        }
        if (options.messages.value.length > MAX_TIMELINE_MESSAGES) {
          const overflow = options.messages.value.length - MAX_TIMELINE_MESSAGES;
          const dropped = options.messages.value.slice(-overflow);
          const pending = dropped.filter(
            (message) => message.optimisticPending || message.optimisticFailed,
          );
          options.messages.value = [
            ...options.messages.value.slice(0, MAX_TIMELINE_MESSAGES),
            ...pending,
          ];
          options.hasNewerMessages.value = true;
        }
        scheduleAnchorCapture();
        if (typeof requestAnimationFrame === 'undefined') {
          prependAdjusting = false;
        } else {
          requestAnimationFrame(() => {
            prependAdjusting = false;
          });
        }
      } else {
        hasMoreMessages.value = false;
      }
    } catch {
      options.onError(chatT('roomUnavailable'));
    } finally {
      loadingOlder.value = false;
    }
  }

  function scrollToMessage(messageId: string): void {
    const container = messagesBox.value;
    if (!container) return;
    const target = container.querySelector<HTMLElement>(`[data-message-id="${messageId}"]`);
    if (!target) return;
    const containerRect = container.getBoundingClientRect();
    const targetRect = target.getBoundingClientRect();
    const top =
      container.scrollTop +
      targetRect.top -
      containerRect.top -
      container.clientHeight / 2 +
      target.clientHeight / 2;
    container.scrollTo?.({ top, behavior: reducedMotion.value ? 'instant' : 'smooth' });
    if (typeof container.scrollTo !== 'function') container.scrollTop = Math.max(0, top);
    stickToBottom.value = false;
    highlightedMessageId.value = messageId;
    if (highlightTimer) clearTimeout(highlightTimer);
    highlightTimer = setTimeout(() => {
      if (highlightedMessageId.value === messageId) highlightedMessageId.value = '';
    }, 2000);
  }

  function updateStickToBottom(): void {
    const box = messagesBox.value;
    if (!box) return;
    const wasSticking = stickToBottom.value;
    const nearBottom = isNearTimelineBottom(box);
    stickToBottom.value = !options.hasNewerMessages.value && nearBottom;
    if (stickToBottom.value) {
      newBelowCount.value = 0;
      jumpingToBottom.value = false;
      if (!wasSticking) scheduleReadReceipt();
    }
  }

  function scrollToBottom(smooth = false): void {
    const box = messagesBox.value;
    if (!box) return;
    newBelowCount.value = 0;
    if (smooth && !reducedMotion.value && typeof box.scrollTo === 'function') {
      jumpingToBottom.value = true;
      box.scrollTo({ top: box.scrollHeight, behavior: 'smooth' });
      if (isNearTimelineBottom(box)) updateStickToBottom();
    } else {
      box.scrollTop = box.scrollHeight;
      updateStickToBottom();
    }
  }

  function cancelJumpToBottom(): void {
    jumpingToBottom.value = false;
  }

  function onMessagesScroll(): void {
    rememberScroll(options.activeRoomId.value);
    updateStickToBottom();
    scheduleAnchorCapture();
    const box = messagesBox.value;
    if (box && box.scrollTop < 40 && hasMoreMessages.value && !loadingOlder.value) {
      void loadOlderMessages();
    }
  }

  function scheduleAnchorCapture(): void {
    const box = messagesBox.value;
    if (typeof requestAnimationFrame === 'undefined') {
      timelineAnchor = readTimelineAnchor(box);
      return;
    }
    if (anchorCaptureFrame !== null) return;
    anchorCaptureFrame = requestAnimationFrame(() => {
      anchorCaptureFrame = null;
      timelineAnchor = readTimelineAnchor(messagesBox.value);
    });
  }

  function restoreAnchor(anchor: TimelineAnchor | null): boolean {
    const restored = restoreTimelineAnchor(messagesBox.value, anchor);
    if (restored) scheduleAnchorCapture();
    return restored;
  }

  function observeTimeline(): void {
    timelineObserver?.disconnect();
    timelineObserver = null;
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(() => {
      if (loadingOlder.value || prependAdjusting) return;
      if (stickToBottom.value || jumpingToBottom.value) {
        void nextTick().then(() => {
          if ((stickToBottom.value || jumpingToBottom.value) && !loadingOlder.value) {
            scrollToBottom(false);
          }
        });
        return;
      }
      restoreAnchor(timelineAnchor);
    });
    if (messagesBox.value) observer.observe(messagesBox.value);
    if (messagesContent.value) observer.observe(messagesContent.value);
    timelineObserver = observer;
  }

  let roomLoadGeneration = (): number => 0;
  function bindRoomLoadGeneration(read: () => number): void {
    roomLoadGeneration = read;
  }

  function markLoaded(hasMore: boolean, hasNewer: boolean): void {
    hasMoreMessages.value = hasMore;
    options.hasNewerMessages.value = hasNewer;
  }

  function incrementNewBelow(): void {
    newBelowCount.value += 1;
  }

  function resetForRoom(): void {
    if (cursorTimer) clearTimeout(cursorTimer);
    if (readReceiptTimer) clearTimeout(readReceiptTimer);
    cursorTimer = null;
    readReceiptTimer = null;
    hasMoreMessages.value = false;
    loadingOlder.value = false;
    stickToBottom.value = true;
    jumpingToBottom.value = false;
    newBelowCount.value = 0;
  }

  function onVisibilityChange(): void {
    if (
      document.visibilityState === 'visible' &&
      options.activeRoomId.value &&
      stickToBottom.value
    ) {
      scheduleReadReceipt();
    }
  }

  watch([messagesBox, messagesContent], observeTimeline, { flush: 'post' });

  onMounted(() => {
    document.addEventListener('visibilitychange', onVisibilityChange);
  });

  onBeforeUnmount(() => {
    timelineObserver?.disconnect();
    timelineObserver = null;
    document.removeEventListener('visibilitychange', onVisibilityChange);
    if (cursorTimer) clearTimeout(cursorTimer);
    if (readReceiptTimer) clearTimeout(readReceiptTimer);
    if (highlightTimer) clearTimeout(highlightTimer);
    if (anchorCaptureFrame !== null && typeof cancelAnimationFrame !== 'undefined') {
      cancelAnimationFrame(anchorCaptureFrame);
    }
    anchorCaptureFrame = null;
  });

  return {
    messagesBox,
    messagesContent,
    hasMoreMessages,
    loadingOlder,
    stickToBottom,
    jumpingToBottom,
    newBelowCount,
    highlightedMessageId,
    loadOlderMessages,
    scrollToMessage,
    scrollToBottom,
    updateStickToBottom,
    onMessagesScroll,
    cancelJumpToBottom,
    scheduleCursor,
    scheduleReadReceipt,
    markLoaded,
    incrementNewBelow,
    resetForRoom,
    rememberScroll,
    restoreRoomScroll,
    bindRoomLoadGeneration,
  };
}
