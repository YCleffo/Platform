import { computed, onBeforeUnmount, onMounted, ref, type Ref } from 'vue';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { chatApi, type ChatMessage } from './chatApi';
import { chatT } from './chatI18n';

export function useChatComposer(options: {
  organizationId: Ref<string>;
  currentPersonId: Ref<string>;
  activeRoomId: Ref<string>;
}) {
  const composerText = ref('');
  const editingMessage = ref<ChatMessage | null>(null);
  const replyingTo = ref<ChatMessage | null>(null);
  const typingUsers = ref<Record<string, { displayName: string; expiresAt: number }>>({});

  let draftTimer: ReturnType<typeof setTimeout> | null = null;
  let typingStopTimer: ReturnType<typeof setTimeout> | null = null;
  let typingGcTimer: ReturnType<typeof setInterval> | null = null;
  let typingSentAt = 0;
  let typingActive = false;
  /** Text that came from another session of this person and was not changed here. */
  let remoteDraft = '';

  const activeTypingText = computed(() => {
    const now = Date.now();
    const names = Object.entries(typingUsers.value)
      .filter(
        ([personId, entry]) => personId !== options.currentPersonId.value && entry.expiresAt > now,
      )
      .map(([, entry]) => entry.displayName);
    if (names.length === 0) return '';
    return `${names.join(', ')} ${chatT('typing')}`;
  });

  function stopTypingPulse(roomId = options.activeRoomId.value): void {
    if (typingStopTimer) {
      clearTimeout(typingStopTimer);
      typingStopTimer = null;
    }
    if (!typingActive) return;
    typingActive = false;
    if (roomId) realtimeClient.sendTyping(roomId, false);
  }

  function onComposerInput(value?: string): void {
    const roomId = options.activeRoomId.value;
    if (!roomId) return;
    if (typeof value === 'string' && composerText.value !== value) {
      composerText.value = value;
    }
    const organizationId = options.organizationId.value;
    const draft = composerText.value;
    const replyToId = replyingTo.value?.id ?? null;
    if (draft.length === 0) {
      stopTypingPulse(roomId);
    } else {
      const now = Date.now();
      if (!typingActive || now - typingSentAt >= 2000) {
        realtimeClient.sendTyping(roomId, true);
        typingActive = true;
        typingSentAt = now;
      }
      if (typingStopTimer) clearTimeout(typingStopTimer);
      typingStopTimer = setTimeout(() => stopTypingPulse(roomId), 3000);
    }

    if (draftTimer) clearTimeout(draftTimer);
    draftTimer = setTimeout(() => {
      if (editingMessage.value) return;
      void Promise.resolve(
        chatApi.saveDraft(organizationId, roomId, draft || null, replyToId),
      ).catch(() => undefined);
    }, 600);
  }

  function cancelComposerContext(): void {
    editingMessage.value = null;
    replyingTo.value = null;
    composerText.value = '';
    stopTypingPulse();
    if (draftTimer) {
      clearTimeout(draftTimer);
      draftTimer = null;
    }
    if (options.activeRoomId.value) {
      void Promise.resolve(
        chatApi.saveDraft(options.organizationId.value, options.activeRoomId.value, null, null),
      ).catch(() => undefined);
    }
  }

  function cancelDraftTimer(): void {
    if (draftTimer) {
      clearTimeout(draftTimer);
      draftTimer = null;
    }
  }

  function saveCurrentDraft(clearWhenEmpty = false): void {
    const roomId = options.activeRoomId.value;
    if (!roomId || editingMessage.value) return;
    if (!composerText.value && !clearWhenEmpty) return;
    void Promise.resolve(
      chatApi.saveDraft(
        options.organizationId.value,
        roomId,
        composerText.value || null,
        replyingTo.value?.id ?? null,
      ),
    ).catch(() => undefined);
  }

  function resetForRoom(): void {
    if (draftTimer) {
      clearTimeout(draftTimer);
      draftTimer = null;
    }
    stopTypingPulse();
    composerText.value = '';
    remoteDraft = '';
    editingMessage.value = null;
    replyingTo.value = null;
    typingUsers.value = {};
  }

  function loadDraft(text: string | null, replyToId: string | null, messages: ChatMessage[]): void {
    if (!text || composerText.value) return;
    composerText.value = text;
    remoteDraft = text;
    replyingTo.value = messages.find((message) => message.id === replyToId) ?? null;
  }

  function followDraft(text: string): void {
    if (editingMessage.value || (composerText.value && composerText.value !== remoteDraft)) return;
    composerText.value = text;
    remoteDraft = text;
  }

  function setUserTyping(personId: string, displayName: string): void {
    if (!personId || personId === options.currentPersonId.value) return;
    typingUsers.value = {
      ...typingUsers.value,
      [personId]: { displayName, expiresAt: Date.now() + 5500 },
    };
  }

  function clearUserTyping(personId: string): void {
    if (!typingUsers.value[personId]) return;
    const next = { ...typingUsers.value };
    delete next[personId];
    typingUsers.value = next;
  }

  function resetTypingUsers(): void {
    typingUsers.value = {};
  }

  onMounted(() => {
    typingGcTimer = setInterval(() => {
      const now = Date.now();
      const next = { ...typingUsers.value };
      let changed = false;
      for (const [personId, entry] of Object.entries(next)) {
        if (entry.expiresAt <= now) {
          delete next[personId];
          changed = true;
        }
      }
      if (changed) typingUsers.value = next;
    }, 1500);
  });

  onBeforeUnmount(() => {
    typingActive = false;
    if (draftTimer) clearTimeout(draftTimer);
    if (typingStopTimer) clearTimeout(typingStopTimer);
    if (typingGcTimer) clearInterval(typingGcTimer);
    draftTimer = null;
    typingStopTimer = null;
    typingGcTimer = null;
  });

  return {
    composerText,
    editingMessage,
    replyingTo,
    typingUsers,
    activeTypingText,
    onComposerInput,
    cancelComposerContext,
    saveCurrentDraft,
    cancelDraftTimer,
    resetForRoom,
    loadDraft,
    followDraft,
    setUserTyping,
    clearUserTyping,
    resetTypingUsers,
    stopTypingPulse,
  };
}
