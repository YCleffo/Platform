import { ref } from 'vue';
import type { ChatMessage } from './chatApi';

export type MessageMergeResult = 'added' | 'replaced' | 'pending';

export function useChatMessages() {
  const messages = ref<ChatMessage[]>([]);
  const hasNewerMessages = ref(false);

  function placePersistedMessage(message: ChatMessage): void {
    const sequence = typeof message.seq === 'number' ? message.seq : null;
    if (sequence !== null) {
      const insertAt = messages.value.findIndex(
        (item) => typeof item.seq === 'number' && item.seq > sequence,
      );
      if (insertAt >= 0) {
        messages.value.splice(insertAt, 0, message);
        return;
      }
    }
    messages.value.push(message);
  }

  function upsertMessage(message: ChatMessage): MessageMergeResult {
    const existingIndex = messages.value.findIndex((item) => item.id === message.id);
    if (existingIndex >= 0) {
      messages.value[existingIndex] = message;
      return 'replaced';
    }
    const optimisticIndex = message.clientKey
      ? messages.value.findIndex(
          (item) => item.optimisticPending && item.clientKey === message.clientKey,
        )
      : -1;
    if (optimisticIndex >= 0) {
      messages.value.splice(optimisticIndex, 1);
      placePersistedMessage(message);
      return 'replaced';
    }
    if (hasNewerMessages.value) {
      return 'pending';
    }
    placePersistedMessage(message);
    return 'added';
  }

  function replaceMessage(message: ChatMessage): void {
    const index = messages.value.findIndex((item) => item.id === message.id);
    if (index >= 0) messages.value[index] = message;
  }

  function removeMessage(messageId: string): void {
    messages.value = messages.value.filter((message) => message.id !== messageId);
  }

  function resetMessages(): void {
    messages.value = [];
    hasNewerMessages.value = false;
  }

  return {
    messages,
    hasNewerMessages,
    placePersistedMessage,
    upsertMessage,
    replaceMessage,
    removeMessage,
    resetMessages,
  };
}
