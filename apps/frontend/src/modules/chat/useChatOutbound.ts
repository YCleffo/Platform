import { nextTick, ref, type Ref } from 'vue';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { chatApi, type ChatMessage } from './chatApi';
import { chatT } from './chatI18n';
import type { OutboundQueueItem } from './chatTypes';

export function useChatOutbound(options: {
  organizationId: Ref<string>;
  currentPersonId: Ref<string>;
  activeRoomId: Ref<string>;
  messages: Ref<ChatMessage[]>;
  canWrite: () => boolean;
  composerText: Ref<string>;
  editingMessage: Ref<ChatMessage | null>;
  replyingTo: Ref<ChatMessage | null>;
  stopTypingPulse: (roomId?: string) => void;
  cancelDraftTimer: () => void;
  upsertMessage: (message: ChatMessage) => 'added' | 'replaced' | 'pending';
  replaceMessage: (message: ChatMessage) => void;
  scrollToBottom: () => void;
  scheduleRoomListRefresh: () => void;
  onError: (message: string) => void;
}) {
  const offlineQueue = ref<OutboundQueueItem[]>([]);
  let retryingQueue = false;
  let disposed = false;

  async function sendTextMessage(): Promise<void> {
    const roomId = options.activeRoomId.value;
    const body = options.composerText.value.trim();
    if (!roomId || !body || !options.canWrite()) return;

    if (options.editingMessage.value) {
      const target = options.editingMessage.value;
      try {
        const updated = await chatApi.editMessage(
          options.organizationId.value,
          roomId,
          target.id,
          body,
        );
        if (roomId !== options.activeRoomId.value) return;
        options.editingMessage.value = null;
        options.composerText.value = '';
        options.replaceMessage(updated);
      } catch (error) {
        options.onError(resolveErrorMessage(error, chatT('roomUpdateFailed')));
      }
      return;
    }

    const clientKey = crypto.randomUUID();
    const replyToId = options.replyingTo.value?.id;
    options.cancelDraftTimer();
    options.replyingTo.value = null;
    options.composerText.value = '';
    options.stopTypingPulse(roomId);

    const optimistic: ChatMessage = {
      id: `temp-${clientKey}`,
      roomId,
      senderPersonId: options.currentPersonId.value,
      body,
      kind: 'text',
      mediaAssetId: null,
      replyToId: replyToId ?? null,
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
    options.messages.value.push(optimistic);
    await nextTick();
    options.scrollToBottom();

    const item: OutboundQueueItem = { roomId, body, clientKey, replyToId };
    if (navigator.onLine === false) {
      offlineQueue.value.push(item);
      return;
    }
    await transmit(item);
  }

  async function transmit(item: OutboundQueueItem): Promise<boolean> {
    const organization = options.organizationId.value;
    const person = options.currentPersonId.value;
    const roomId = item.roomId;
    const stillHere = () =>
      !disposed &&
      organization === options.organizationId.value &&
      person === options.currentPersonId.value;
    try {
      const saved = await chatApi.sendMessage(organization, roomId, {
        body: item.body,
        kind: item.kind,
        mediaAssetId: item.mediaAssetId,
        clientKey: item.clientKey,
        replyToId: item.replyToId,
      });
      if (!stillHere()) return false;
      offlineQueue.value = offlineQueue.value.filter(
        (pending) => pending.clientKey !== item.clientKey,
      );
      if (roomId === options.activeRoomId.value) {
        options.upsertMessage(saved);
      }
      options.scheduleRoomListRefresh();
      return true;
    } catch (error) {
      if (!stillHere()) return false;
      const retryable = !(error instanceof ApiError) || error.status === 429 || error.status >= 500;
      const pending = options.messages.value.find(
        (message) => message.clientKey === item.clientKey,
      );
      if (pending) pending.optimisticFailed = true;
      if (retryable && !offlineQueue.value.some((queued) => queued.clientKey === item.clientKey)) {
        offlineQueue.value.push(item);
      } else if (!retryable) {
        offlineQueue.value = offlineQueue.value.filter(
          (queued) => queued.clientKey !== item.clientKey,
        );
        const index = options.messages.value.findIndex(
          (message) => message.clientKey === item.clientKey && message.optimisticPending,
        );
        if (index >= 0) options.messages.value.splice(index, 1);
        if (roomId === options.activeRoomId.value && !options.composerText.value && item.body) {
          options.composerText.value = item.body;
        }
      }
      options.onError(resolveErrorMessage(error, chatT('roomUpdateFailed')));
      return false;
    }
  }

  async function flushOfflineQueue(): Promise<void> {
    if (retryingQueue || !options.organizationId.value || !offlineQueue.value.length) return;
    retryingQueue = true;
    try {
      const organization = options.organizationId.value;
      const pending = [...offlineQueue.value];
      for (const item of pending) {
        if (
          organization !== options.organizationId.value ||
          !offlineQueue.value.some((entry) => entry.clientKey === item.clientKey)
        ) {
          break;
        }
        await transmit(item);
      }
    } finally {
      retryingQueue = false;
    }
  }

  function isQueued(clientKey: string | null | undefined): boolean {
    return Boolean(clientKey) && offlineQueue.value.some((item) => item.clientKey === clientKey);
  }

  function resetQueue(): void {
    offlineQueue.value = [];
  }

  function dropQueuedForRoom(roomId: string): void {
    offlineQueue.value = offlineQueue.value.filter((item) => item.roomId !== roomId);
  }

  function dispose(): void {
    disposed = true;
    offlineQueue.value = [];
  }

  return {
    offlineQueue,
    sendTextMessage,
    transmit,
    flushOfflineQueue,
    isQueued,
    resetQueue,
    dropQueuedForRoom,
    dispose,
  };
}
