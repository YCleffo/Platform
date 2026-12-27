import { computed, nextTick, ref, type ComputedRef, type Ref } from 'vue';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { mediaController } from '@/shared/media/mediaController';
import { presenceEntry, type PresenceEntry } from '@/shared/realtime/presence';
import { realtimeClient, type RealtimeEventEnvelope } from '@/shared/realtime/realtimeClient';
import { subscribeUserEvents } from '@/shared/realtime/userChannel';
import { chatApi, type ChatMember, type ChatMessage, type ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';
import type { ChatContext } from './chatTypes';
import type { useChatComposer } from './useChatComposer';
import type { useChatTimeline } from './useChatTimeline';

export type ChatRoomDetails = ChatRoomSummary & {
  members: ChatMember[];
  pinnedMessage: Record<string, unknown> | null;
};

export function useChatSession(options: {
  organizationId: Ref<string>;
  currentPersonId: Ref<string>;
  activeRoomId: Ref<string>;
  roomDetails: Ref<ChatRoomDetails | null>;
  messages: Ref<ChatMessage[]>;
  hasNewerMessages: Ref<boolean>;
  rooms: Ref<ChatRoomSummary[]>;
  context: ComputedRef<ChatContext | undefined>;
  composer: Pick<
    ReturnType<typeof useChatComposer>,
    | 'composerText'
    | 'editingMessage'
    | 'replyingTo'
    | 'resetForRoom'
    | 'resetTypingUsers'
    | 'clearUserTyping'
    | 'setUserTyping'
    | 'loadDraft'
    | 'followDraft'
    | 'saveCurrentDraft'
    | 'stopTypingPulse'
  >;
  timeline: Pick<
    ReturnType<typeof useChatTimeline>,
    | 'hasMoreMessages'
    | 'resetForRoom'
    | 'markLoaded'
    | 'scrollToBottom'
    | 'scrollToMessage'
    | 'updateStickToBottom'
    | 'rememberScroll'
    | 'restoreRoomScroll'
    | 'scheduleCursor'
    | 'incrementNewBelow'
    | 'bindRoomLoadGeneration'
  >;
  attachmentsCancel: () => void;
  dropQueuedForRoom: (roomId: string) => void;
  upsertMessage: (message: ChatMessage) => 'added' | 'replaced' | 'pending';
  replaceMessage: (message: ChatMessage) => void;
  removeMessage: (messageId: string) => void;
  timelineScrollFollowing: () => boolean;
  loadRooms: () => Promise<void>;
  scheduleRoomListRefresh: () => void;
  onClearError: () => void;
  onError: (message: string) => void;
  onSelectRoom: (roomId: string) => void;
  onCloseRoom: () => void;
  onRoomOpened: () => void;
  onRoomMenuClose: () => void;
}) {
  const roomLoading = ref(false);
  const messagesError = ref('');
  let roomLoadGeneration = 0;
  let roomController: AbortController | null = null;
  let reconnect: AbortController | null = null;
  let unsubRoom: (() => void) | null = null;
  let unsubUser: (() => void) | null = null;
  let unsubOrg: (() => void) | null = null;
  const appliedSeq = new Map<string, number>();

  options.timeline.bindRoomLoadGeneration(() => roomLoadGeneration);

  const activeRoom = computed(() => {
    const summary = options.rooms.value.find((room) => room.id === options.activeRoomId.value);
    if (!options.roomDetails.value) return summary ?? null;
    return { ...summary, ...options.roomDetails.value };
  });

  async function refreshRoomDetails(): Promise<void> {
    const roomId = options.activeRoomId.value;
    const organization = options.organizationId.value;
    if (!roomId || !organization) return;
    const generation = roomLoadGeneration;
    try {
      const detail = options.context.value
        ? await chatApi.getRoom(organization, roomId, options.context.value)
        : await chatApi.getRoom(organization, roomId);
      if (
        generation === roomLoadGeneration &&
        roomId === options.activeRoomId.value &&
        organization === options.organizationId.value
      ) {
        options.roomDetails.value = detail;
      }
    } catch (error) {
      if (
        error instanceof ApiError &&
        generation === roomLoadGeneration &&
        [403, 404].includes(error.status) &&
        roomId === options.activeRoomId.value &&
        organization === options.organizationId.value
      ) {
        clearActiveRoom(true);
        void options.loadRooms();
      }
    }
  }

  function cancelReconnect(): void {
    reconnect?.abort();
    reconnect = null;
  }

  function clearActiveRoom(revoked = false): void {
    cancelReconnect();
    roomLoadGeneration++;
    roomController?.abort();
    roomController = null;
    messagesError.value = '';
    if (revoked) mediaController.reset();
    options.attachmentsCancel();
    if (revoked) options.dropQueuedForRoom(options.activeRoomId.value);
    unsubRoom?.();
    unsubRoom = null;
    options.activeRoomId.value = '';
    options.roomDetails.value = null;
    options.messages.value = [];
    options.hasNewerMessages.value = false;
    options.composer.resetForRoom();
    options.timeline.resetForRoom();
    roomLoading.value = false;
    options.onRoomMenuClose();
  }

  async function openRoom(roomId: string, aroundMessageId?: string): Promise<void> {
    const organizationId = options.organizationId.value;
    if (!roomId || !organizationId) return;
    options.onClearError();
    cancelReconnect();
    roomController?.abort();
    const controller = new AbortController();
    roomController = controller;
    const generation = ++roomLoadGeneration;
    messagesError.value = '';
    options.onRoomOpened();

    if (options.activeRoomId.value !== roomId) {
      if (options.activeRoomId.value) options.composer.stopTypingPulse(options.activeRoomId.value);
      if (options.activeRoomId.value) {
        options.composer.saveCurrentDraft();
        options.timeline.rememberScroll(options.activeRoomId.value);
      }
      options.attachmentsCancel();
      options.composer.resetForRoom();
      options.messages.value = [];
      options.hasNewerMessages.value = false;
      options.roomDetails.value = null;
      options.timeline.resetForRoom();
    }

    options.activeRoomId.value = roomId;
    options.composer.resetTypingUsers();
    options.onRoomMenuClose();
    roomLoading.value = true;

    unsubRoom?.();
    appliedSeq.clear();
    unsubRoom = realtimeClient.subscribe(`room:${roomId}`, handleRoomEvent);
    const previousIds = new Set(options.messages.value.map((message) => message.id));

    try {
      const roomRequest = options.context.value
        ? chatApi.getRoom(organizationId, roomId, options.context.value, controller.signal)
        : chatApi.getRoom(organizationId, roomId, undefined, controller.signal);
      const [detail, result] = await Promise.all([
        roomRequest.then((loadedRoom) => {
          if (
            controller.signal.aborted ||
            generation !== roomLoadGeneration ||
            organizationId !== options.organizationId.value
          ) {
            return loadedRoom;
          }
          if (
            options.context.value &&
            (loadedRoom.contextType !== options.context.value.type ||
              loadedRoom.contextId !== options.context.value.id)
          ) {
            throw new ApiError(404, 'room_not_found', chatT('roomUnavailable'));
          }
          options.roomDetails.value = loadedRoom;
          options.onSelectRoom(roomId);
          return loadedRoom;
        }),
        chatApi.listMessages(
          organizationId,
          roomId,
          aroundMessageId || options.context.value
            ? { aroundMessageId, context: options.context.value, signal: controller.signal }
            : { signal: controller.signal },
        ),
      ]);
      if (
        generation !== roomLoadGeneration ||
        organizationId !== options.organizationId.value ||
        roomId !== options.activeRoomId.value
      ) {
        return;
      }
      const ids = new Set(result.items.map((message) => message.id));
      const clientKeys = new Set(result.items.map((message) => message.clientKey));
      const pending = options.messages.value.filter(
        (message) =>
          (message.optimisticPending || !previousIds.has(message.id)) &&
          !ids.has(message.id) &&
          (!message.clientKey || !clientKeys.has(message.clientKey)),
      );
      options.messages.value = [...[...result.items].reverse(), ...pending];
      options.timeline.markLoaded(result.hasMore, Boolean(result.hasNewer));
      options.composer.loadDraft(
        detail.draftText ?? null,
        detail.draftReplyToId ?? null,
        options.messages.value,
      );
      const latest = options.messages.value[options.messages.value.length - 1];
      if (latest && !aroundMessageId) options.timeline.scheduleCursor(latest);

      await nextTick();
      if (generation !== roomLoadGeneration) return;
      roomLoading.value = false;
      if (aroundMessageId) {
        options.timeline.scrollToMessage(aroundMessageId);
        options.timeline.updateStickToBottom();
      } else if (!options.timeline.restoreRoomScroll(roomId)) {
        options.timeline.scrollToBottom();
      }
    } catch (error) {
      if (
        controller.signal.aborted ||
        generation !== roomLoadGeneration ||
        organizationId !== options.organizationId.value ||
        roomId !== options.activeRoomId.value
      ) {
        return;
      }
      messagesError.value = resolveErrorMessage(error, chatT('roomUnavailable'));
      options.onError(messagesError.value);
      const denied = error instanceof ApiError && [401, 403, 404].includes(error.status);
      if (denied || !aroundMessageId) clearActiveRoom(denied);
    } finally {
      if (
        generation === roomLoadGeneration &&
        organizationId === options.organizationId.value &&
        roomId === options.activeRoomId.value
      ) {
        roomLoading.value = false;
        if (roomController === controller) roomController = null;
      }
    }
  }

  /** A reconnect can repeat a change that preceded this page after newer ones were applied. */
  function outdated(event: RealtimeEventEnvelope): boolean {
    const key = `${event.eventType}:${event.aggregateId}`;
    if (event.seq < (appliedSeq.get(key) ?? 0)) return true;
    appliedSeq.set(key, event.seq);
    return false;
  }

  function alreadyLoaded(message: ChatMessage): boolean {
    const loaded = options.messages.value;
    if (loaded.some((item) => item.id === message.id && !item.optimisticPending)) return true;
    // The history page brings it with its neighbours; adding it alone would leave a gap.
    const oldest = loaded.find((item) => typeof item.seq === 'number')?.seq;
    return (
      options.timeline.hasMoreMessages.value &&
      typeof message.seq === 'number' &&
      typeof oldest === 'number' &&
      message.seq < oldest
    );
  }

  function handleRoomEvent(event: RealtimeEventEnvelope): void {
    const payload = event.payload;
    if (event.eventType === 'chat.message.created') {
      const message = payload.message as ChatMessage | undefined;
      if (!message || message.roomId !== options.activeRoomId.value) return;
      if (alreadyLoaded(message)) return;
      if (message.senderPersonId) options.composer.clearUserTyping(message.senderPersonId);
      const follow = !options.hasNewerMessages.value && options.timelineScrollFollowing();
      const result = options.upsertMessage(message);
      if (message.senderPersonId !== options.currentPersonId.value) {
        options.timeline.scheduleCursor(message);
      }
      if (follow) {
        void nextTick().then(() => options.timeline.scrollToBottom());
      } else if (result !== 'replaced') {
        options.timeline.incrementNewBelow();
        if (message.senderPersonId !== options.currentPersonId.value) {
          const summary = options.rooms.value.find((item) => item.id === message.roomId);
          if (summary) summary.unreadCount += 1;
        }
      }
    } else if (event.eventType === 'chat.message.updated') {
      const message = payload.message as ChatMessage | undefined;
      const current = options.messages.value.find(
        (item) => item.id === (message?.id ?? payload.messageId),
      );
      if (current?.deletedForAll || outdated(event)) return;
      if (message) options.replaceMessage(message);
      if (current && payload.bodyErased === true) current.body = null;
      if (current && payload.attachmentErased === true) {
        current.mediaAssetId = null;
        current.media = null;
        current.metadata = {};
        current.kind = 'text';
      }
    } else if (event.eventType === 'chat.message.deleted') {
      const messageId = String(payload.messageId ?? '');
      const mode = String(payload.mode ?? 'for_me');
      if (mode === 'for_all') {
        const message = options.messages.value.find((item) => item.id === messageId);
        if (message) {
          message.body = null;
          message.deletedAt = new Date().toISOString();
          message.deletedForAll = true;
          message.media = null;
          message.mediaAssetId = null;
          message.metadata = {};
          message.replyTo = null;
          if (payload.authorErased === true) {
            message.senderPersonId = null;
            message.senderName = '';
            message.clientKey = undefined;
            message.forwardedFromMessageId = message.forwardedFromRoomId = null;
          }
        }
        for (const reply of options.messages.value) {
          if (reply.replyTo?.id === messageId) reply.replyTo = null;
        }
      } else {
        options.removeMessage(messageId);
      }
    } else if (event.eventType === 'chat.reaction.updated') {
      if (outdated(event)) return;
      const messageId = String(payload.messageId ?? '');
      const reactions = payload.reactions as ChatMessage['reactions'] | undefined;
      const message = options.messages.value.find((item) => item.id === messageId);
      if (message && reactions) {
        message.reactions = reactions.map((reaction) => ({
          ...reaction,
          reacted:
            event.actorPersonId === options.currentPersonId.value
              ? reaction.reacted
              : message.reactions.some(
                  (previous) => previous.emoji === reaction.emoji && previous.reacted,
                ),
        }));
      }
    } else if (event.eventType === 'chat.read' || event.eventType === 'chat.delivered') {
      const reader = String(payload.personId ?? '');
      if (reader && reader !== options.currentPersonId.value) {
        const read = event.eventType === 'chat.read';
        const cursorAt = read ? payload.lastReadAt : payload.lastDeliveredAt;
        const at = typeof cursorAt === 'string' ? Date.parse(cursorAt) : NaN;
        const id = String(
          (read ? payload.lastReadMessageId : payload.lastDeliveredMessageId) ?? '',
        );
        for (const message of options.messages.value) {
          const created = Date.parse(message.createdAt);
          if (
            message.senderPersonId === options.currentPersonId.value &&
            !message.optimisticPending &&
            (created < at || (created === at && message.id <= id))
          ) {
            message.isDeliveredToPeer = true;
            if (read) message.isReadByPeer = true;
          }
        }
      }
    } else if (event.eventType === 'chat.room.pinned') {
      if (options.roomDetails.value && !outdated(event)) {
        options.roomDetails.value.pinnedMessageId =
          (payload.pinnedMessageId as string | null) ?? null;
      }
      void refreshRoomDetails();
    } else if (
      event.eventType === 'chat.member.added' ||
      event.eventType === 'chat.member.updated'
    ) {
      if (
        options.activeRoomId.value &&
        String(payload.roomId ?? '') === options.activeRoomId.value
      ) {
        void refreshRoomDetails();
      }
    } else if (event.eventType === 'chat.member.removed') {
      const removedPersonId = String(payload.personId ?? '');
      const removedRoomId = String(payload.roomId ?? '');
      if (
        removedPersonId === options.currentPersonId.value &&
        removedRoomId === options.activeRoomId.value
      ) {
        clearActiveRoom(true);
        void options.loadRooms();
      } else if (options.roomDetails.value && removedRoomId === options.activeRoomId.value) {
        options.roomDetails.value.members = options.roomDetails.value.members.filter(
          (member) => member.personId !== removedPersonId,
        );
      }
    } else if (event.eventType === 'chat.typing') {
      const personId = String(payload.personId ?? '');
      const typing = Boolean(payload.typing);
      const displayName = String(payload.displayName ?? 'User');
      if (!personId || personId === options.currentPersonId.value) return;
      if (typing) options.composer.setUserTyping(personId, displayName);
      else options.composer.clearUserTyping(personId);
    }
  }

  function handleUserOrOrgEvent(event: RealtimeEventEnvelope): void {
    if (event.eventType === 'chat.room.created' || event.eventType === 'chat.room.updated') {
      options.scheduleRoomListRefresh();
    } else if (event.eventType === 'chat.member.removed') {
      const removedPersonId = String(event.payload.personId ?? '');
      const removedRoomId = String(event.payload.roomId ?? '');
      if (removedPersonId === options.currentPersonId.value) {
        if (removedRoomId === options.activeRoomId.value) {
          clearActiveRoom(true);
          options.onCloseRoom();
        } else options.dropQueuedForRoom(removedRoomId);
        void options.loadRooms();
      }
    } else if (event.eventType === 'presence.changed') {
      const personId = String(event.payload.personId ?? '');
      if (personId && event.organizationId === options.organizationId.value) {
        const presence = presenceEntry(personId, event.payload.status, event.payload.lastSeenAt);
        for (const room of options.rooms.value) {
          if (room.peerPersonId === personId && room.peerPresence) room.peerPresence = presence;
        }
        const detail = options.roomDetails.value;
        if (detail) applyMemberPresence(detail, new Map([[personId, presence]]));
      }
    } else if (event.eventType === 'chat.draft.updated') {
      const { roomId, draftText } = event.payload;
      // Sending a message clears the draft without a separate event.
      const sent = options.messages.value.some(
        (message) =>
          message.senderPersonId === options.currentPersonId.value &&
          !message.optimisticPending &&
          Date.parse(message.createdAt) >= Date.parse(event.createdAt),
      );
      if (roomId === options.activeRoomId.value && !sent)
        options.composer.followDraft(typeof draftText === 'string' ? draftText : '');
    } else if (
      event.eventType === 'media.processing.completed' ||
      event.eventType === 'media.processing.failed'
    ) {
      const assetId = String(event.payload.assetId ?? '');
      if (!assetId) return;
      const state = event.eventType === 'media.processing.completed' ? 'READY' : 'FAILED';
      for (const message of options.messages.value) {
        if (message.media && (message.media.id === assetId || message.mediaAssetId === assetId)) {
          message.media.mediaState = state;
        }
      }
    }
  }

  function bindIdentitySubscriptions(): void {
    unsubUser?.();
    unsubOrg?.();
    const organization = options.organizationId.value;
    if (!organization) return;
    if (options.currentPersonId.value) {
      unsubUser = subscribeUserEvents(
        { organizationId: organization, personId: options.currentPersonId.value },
        handleUserOrOrgEvent,
      );
    }
    unsubOrg = realtimeClient.subscribe(`org:${organization}`, handleUserOrOrgEvent);
  }

  function applyMemberPresence(
    detail: ChatRoomDetails,
    entries: ReadonlyMap<string, PresenceEntry>,
    previous?: ReadonlyMap<string, PresenceEntry>,
  ): void {
    for (const member of detail.members) {
      const entry = entries.get(member.personId);
      if (!entry || !member.presence) continue;
      // A newer live event or a removed participant takes precedence over a snapshot.
      if (previous && member.presence !== previous.get(member.personId)) continue;
      member.presence = entry;
      if (detail.peerPersonId === member.personId && detail.peerPresence)
        detail.peerPresence = entry;
    }
  }

  async function refreshMemberPresence(
    organization: string,
    detail: ChatRoomDetails,
    freshSummaries: readonly ChatRoomSummary[],
    signal: AbortSignal,
  ) {
    // The room list already contains fresh direct-peer statuses. Only group members and
    // peers outside the current list can have missed ephemeral updates while disconnected.
    const refreshed = new Map<string, PresenceEntry>();
    for (const room of freshSummaries) {
      if (room.peerPresence && room.peerPersonId === room.peerPresence.personId) {
        refreshed.set(room.peerPersonId, room.peerPresence);
      }
    }
    applyMemberPresence(detail, refreshed);
    const pending = new Map<string, PresenceEntry>();
    for (const { personId, presence } of detail.members) {
      if (!presence || presence.personId !== personId || personId === options.currentPersonId.value)
        continue;
      if (!refreshed.has(personId)) pending.set(personId, presence);
    }
    if (!pending.size) return;
    try {
      const entries = await realtimeClient.fetchPresences(
        organization,
        [...pending.keys()],
        signal,
      );
      if (
        signal.aborted ||
        organization !== options.organizationId.value ||
        detail !== options.roomDetails.value
      )
        return;
      applyMemberPresence(
        detail,
        new Map(entries.map((entry) => [entry.personId, entry])),
        pending,
      );
    } catch {
      // Presence is ephemeral. Keep the last known statuses until the next live event.
    }
  }

  async function syncActiveRoomOnReconnect(): Promise<void> {
    cancelReconnect();
    const organization = options.organizationId.value;
    if (!organization || !options.currentPersonId.value) return;
    const controller = new AbortController();
    reconnect = controller;
    const { signal } = controller;
    try {
      const previousRooms = options.rooms.value;
      await options.loadRooms();
      const summaries = previousRooms === options.rooms.value ? [] : options.rooms.value;
      const detail = options.roomDetails.value;
      if (
        signal.aborted ||
        !detail ||
        detail.id !== options.activeRoomId.value ||
        organization !== options.organizationId.value
      )
        return;
      if (options.hasNewerMessages.value) {
        if (!summaries.some((room) => room.id === detail.id)) return;
      } else if (!(await syncLatestMessages(organization, detail.id, signal))) return;
      if (!signal.aborted && detail === options.roomDetails.value)
        await refreshMemberPresence(organization, detail, summaries, signal);
    } finally {
      if (reconnect === controller) reconnect = null;
    }
  }

  async function syncLatestMessages(
    organization: string,
    roomId: string,
    signal: AbortSignal,
  ): Promise<boolean> {
    try {
      const result = await chatApi.listMessages(organization, roomId, {
        context: options.context.value,
        signal,
      });
      if (
        signal.aborted ||
        organization !== options.organizationId.value ||
        roomId !== options.activeRoomId.value
      )
        return false;
      const latest = [...result.items].reverse();
      const cutoff = latest[0];
      const retained = options.messages.value.filter(
        (message) =>
          message.optimisticPending ||
          (result.hasMore &&
            cutoff &&
            Date.parse(message.createdAt) < Date.parse(cutoff.createdAt)),
      );
      const serverKeys = new Set(latest.map((message) => message.clientKey));
      const byId = new Map(
        retained
          .filter((message) => !message.clientKey || !serverKeys.has(message.clientKey))
          .map((message) => [message.id, message]),
      );
      for (const message of latest) byId.set(message.id, message);
      options.messages.value = Array.from(byId.values()).sort((a, b) => {
        const aSeq = typeof a.seq === 'number' ? a.seq : Number.MAX_SAFE_INTEGER;
        const bSeq = typeof b.seq === 'number' ? b.seq : Number.MAX_SAFE_INTEGER;
        return (
          aSeq - bSeq ||
          Date.parse(a.createdAt) - Date.parse(b.createdAt) ||
          a.id.localeCompare(b.id)
        );
      });
      options.timeline.markLoaded(result.hasMore, false);
      return true;
    } catch (error) {
      if (!signal.aborted && error instanceof ApiError && [403, 404].includes(error.status)) {
        clearActiveRoom(true);
        options.onCloseRoom();
      }
      return false;
    }
  }

  async function onReact(message: ChatMessage, emoji: string): Promise<void> {
    if (!options.activeRoomId.value || message.roomId !== options.activeRoomId.value) return;
    const generation = roomLoadGeneration;
    try {
      const result = await chatApi.toggleReaction(
        options.organizationId.value,
        options.activeRoomId.value,
        message.id,
        emoji,
      );
      if (generation === roomLoadGeneration) message.reactions = result.reactions;
    } catch {
      if (generation === roomLoadGeneration) options.onError(chatT('reactionFailed'));
    }
  }

  async function onDeleteMessage(message: ChatMessage, mode: 'for_me' | 'for_all'): Promise<void> {
    if (!options.activeRoomId.value || message.roomId !== options.activeRoomId.value) return;
    const generation = roomLoadGeneration;
    try {
      await chatApi.deleteMessage(
        options.organizationId.value,
        options.activeRoomId.value,
        message.id,
        mode,
      );
      if (generation !== roomLoadGeneration) return;
      if (mode === 'for_all') {
        message.body = null;
        message.deletedAt = new Date().toISOString();
        message.deletedForAll = true;
        message.media = null;
        message.mediaAssetId = null;
      } else {
        options.removeMessage(message.id);
      }
    } catch {
      if (generation === roomLoadGeneration) options.onError(chatT('roomUpdateFailed'));
    }
  }

  async function onPin(messageId: string | null): Promise<void> {
    const generation = roomLoadGeneration;
    const roomId = options.activeRoomId.value;
    const organization = options.organizationId.value;
    if (!roomId) return;
    try {
      const result = await chatApi.pinMessage(organization, roomId, messageId);
      if (
        generation !== roomLoadGeneration ||
        roomId !== options.activeRoomId.value ||
        organization !== options.organizationId.value
      )
        return;
      if (options.roomDetails.value)
        options.roomDetails.value.pinnedMessageId = result.pinnedMessageId;
      await refreshRoomDetails();
    } catch {
      if (generation === roomLoadGeneration) options.onError(chatT('roomUpdateFailed'));
    }
  }

  async function onForwardTo(targetRoomId: string, source: ChatMessage): Promise<void> {
    if (!options.activeRoomId.value || options.activeRoomId.value !== source.roomId) return;
    const generation = roomLoadGeneration;
    const organization = options.organizationId.value;
    try {
      await chatApi.sendMessage(organization, targetRoomId, {
        forwardedFromMessageId: source.id,
      });
      if (generation !== roomLoadGeneration || organization !== options.organizationId.value)
        return;
      await openRoom(targetRoomId);
    } catch {
      if (generation === roomLoadGeneration) options.onError(chatT('roomUpdateFailed'));
    }
  }

  function cleanup(): void {
    cancelReconnect();
    roomLoadGeneration++;
    roomController?.abort();
    roomController = null;
    unsubRoom?.();
    unsubUser?.();
    unsubOrg?.();
    unsubRoom = null;
    unsubUser = null;
    unsubOrg = null;
  }

  return {
    roomLoading,
    messagesError,
    activeRoom,
    openRoom,
    clearActiveRoom,
    refreshRoomDetails,
    handleRoomEvent,
    handleUserOrOrgEvent,
    bindIdentitySubscriptions,
    syncActiveRoomOnReconnect,
    cancelReconnect,
    onReact,
    onDeleteMessage,
    onPin,
    onForwardTo,
    cleanup,
  };
}
