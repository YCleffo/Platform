import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
import type { PresenceEntry } from '@/shared/realtime/presence';
import type { ChatContext } from './chatTypes';

export interface ChatRoomSummary {
  id: string;
  roomType: 'direct' | 'group' | 'organization' | 'support' | 'context';
  title: string;
  description: string;
  contextType: string | null;
  contextId: string | null;
  pinnedMessageId: string | null;
  lastActivityAt: string;
  myRole: string;
  canWrite: boolean;
  mutedUntil: string | null;
  archivedAt: string | null;
  pinnedOrder: number | null;
  draftText: string | null;
  draftReplyToId: string | null;
  memberCount: number;
  peerPersonId: string | null;
  peerName: string | null;
  peerPresence: PresenceEntry | null;
  lastMessageBody: string | null;
  lastMessageKind: string | null;
  lastMessageAt: string | null;
  lastMessageSenderId: string | null;
  unreadCount: number;
}

export interface ChatMember {
  personId: string;
  name: string;
  role: string;
  canWrite: boolean;
  lastReadAt: string | null;
  joinedAt: string;
  presence?: PresenceEntry;
}

export interface ChatMessage {
  id: string;
  roomId: string;
  seq?: number;
  senderPersonId: string | null;
  senderName?: string;
  body: string | null;
  kind: string;
  mediaAssetId: string | null;
  replyToId: string | null;
  forwardedFromMessageId: string | null;
  forwardedFromRoomId: string | null;
  metadata: Record<string, unknown>;
  editedAt: string | null;
  deletedAt: string | null;
  deletedForAll: boolean;
  pinnedAt: string | null;
  createdAt: string;
  media: {
    id: string;
    kind: string;
    name: string;
    mime: string;
    size: number;
    duration: number | null;
    status: string;
    mediaState?: string;
  } | null;
  replyTo: {
    id: string;
    body: string | null;
    senderPersonId: string;
  } | null;
  isReadByPeer: boolean;
  isDeliveredToPeer?: boolean;
  reactions: Array<{ emoji: string; count: number; reacted: boolean }>;
  optimisticPending?: boolean;
  optimisticFailed?: boolean;
  clientKey?: string | null;
}

export interface ChatContact {
  id: string;
  personId: string;
  name: string;
  role: string;
  contextType?: string | null;
  contextId?: string | null;
  contextName?: string | null;
}

export type ChatMessageSearchHit = {
  id: string;
  roomId: string;
  roomTitle: string;
  senderName: string;
  body: string;
  createdAt: string;
};

export const chatApi = {
  listOrganizations(
    roomId = '',
    signal?: AbortSignal,
  ): Promise<{ items: Array<{ id: string; name: string }>; personId: string }> {
    const query = roomId ? '?' + new URLSearchParams({ roomId }) : '';
    return coreAdminHttp.request('/chat/organizations' + query, { method: 'GET', signal });
  },

  async listRooms(
    organizationId: string,
    params?: {
      offset?: number;
      limit?: number;
      tab?: string;
      q?: string;
      contextType?: string;
      contextId?: string;
      signal?: AbortSignal;
    },
  ): Promise<{ items: ChatRoomSummary[]; hasMore: boolean; offset: number }> {
    const q = new URLSearchParams();
    if (params?.offset) q.set('offset', String(params.offset));
    if (params?.limit) q.set('limit', String(params.limit));
    if (params?.tab) q.set('tab', params.tab);
    if (params?.q) q.set('q', params.q);
    if (params?.contextType) q.set('contextType', params.contextType);
    if (params?.contextId) q.set('contextId', params.contextId);
    const qs = q.toString();
    return coreAdminHttp.request(`/chat/rooms${qs ? '?' + qs : ''}`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal: params?.signal,
    });
  },

  async getRoom(
    organizationId: string,
    roomId: string,
    context?: ChatContext,
    signal?: AbortSignal,
  ): Promise<
    ChatRoomSummary & {
      members: ChatMember[];
      pinnedMessage: Record<string, unknown> | null;
      ownershipRecoveryVersion?: string;
    }
  > {
    const query = context
      ? '?' + new URLSearchParams({ contextType: context.type, contextId: context.id })
      : '';
    return coreAdminHttp.request(`/chat/rooms/${encodeURIComponent(roomId)}${query}`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal,
    });
  },

  async createRoom(
    organizationId: string,
    payload: {
      roomType?: 'direct' | 'group' | 'organization' | 'support' | 'context';
      title?: string;
      description?: string;
      recipientPersonId?: string;
      memberPersonIds?: string[];
      includeAllOrgMembers?: boolean;
      contextType?: string;
      contextId?: string;
      body?: string;
      clientKey?: string;
    },
    options: { signal?: AbortSignal } = {},
  ): Promise<ChatRoomSummary & { members: ChatMember[] }> {
    return coreAdminHttp.request('/chat/rooms', {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: payload,
      signal: options.signal,
    });
  },

  async listMessages(
    organizationId: string,
    roomId: string,
    params?: {
      offset?: number;
      limit?: number;
      beforeSeq?: number;
      afterSeq?: number;
      aroundMessageId?: string;
      context?: ChatContext;
      signal?: AbortSignal;
    },
  ): Promise<{ items: ChatMessage[]; hasMore: boolean; hasNewer: boolean; offset: number }> {
    const q = new URLSearchParams();
    if (params?.offset) q.set('offset', String(params.offset));
    if (params?.limit) q.set('limit', String(params.limit));
    if (params?.beforeSeq) q.set('beforeSeq', String(params.beforeSeq));
    if (params?.afterSeq) q.set('afterSeq', String(params.afterSeq));
    if (params?.aroundMessageId) q.set('aroundMessageId', params.aroundMessageId);
    if (params?.context) {
      q.set('contextType', params.context.type);
      q.set('contextId', params.context.id);
    }
    const qs = q.toString();
    return coreAdminHttp.request(
      `/chat/rooms/${encodeURIComponent(roomId)}/messages${qs ? '?' + qs : ''}`,
      {
        method: 'GET',
        headers: organizationHeaders(organizationId),
        signal: params?.signal,
      },
    );
  },

  async sendMessage(
    organizationId: string,
    roomId: string,
    payload: {
      body?: string;
      kind?: string;
      mediaAssetId?: string;
      replyToId?: string;
      forwardedFromMessageId?: string;
      clientKey?: string;
      metadata?: Record<string, unknown>;
    },
  ): Promise<ChatMessage> {
    return coreAdminHttp.request(`/chat/rooms/${encodeURIComponent(roomId)}/messages`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: payload,
    });
  },

  async editMessage(
    organizationId: string,
    roomId: string,
    messageId: string,
    body: string,
  ): Promise<ChatMessage> {
    return coreAdminHttp.request(
      `/chat/rooms/${encodeURIComponent(roomId)}/messages/${encodeURIComponent(messageId)}`,
      {
        method: 'PUT',
        headers: organizationHeaders(organizationId),
        body: { body },
      },
    );
  },

  async deleteMessage(
    organizationId: string,
    roomId: string,
    messageId: string,
    mode: 'for_me' | 'for_all' = 'for_me',
  ): Promise<{ deleted: boolean; mode: string }> {
    return coreAdminHttp.request(
      `/chat/rooms/${encodeURIComponent(roomId)}/messages/${encodeURIComponent(messageId)}?mode=${mode}`,
      {
        method: 'DELETE',
        headers: organizationHeaders(organizationId),
      },
    );
  },

  async toggleReaction(
    organizationId: string,
    roomId: string,
    messageId: string,
    emoji: string,
  ): Promise<{
    reacted: boolean;
    reactions: Array<{ emoji: string; count: number; reacted: boolean }>;
  }> {
    return coreAdminHttp.request(`/chat/rooms/${encodeURIComponent(roomId)}/reactions`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: { messageId, emoji },
    });
  },

  async markRead(
    organizationId: string,
    roomId: string,
    lastSeenMessageId?: string,
  ): Promise<{ read: boolean }> {
    return coreAdminHttp.request(`/chat/rooms/${encodeURIComponent(roomId)}/read`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: lastSeenMessageId ? { lastSeenMessageId } : {},
    });
  },

  acknowledgeDelivery(
    organizationId: string,
    roomId: string,
    messageId: string,
  ): Promise<{ acknowledged: boolean }> {
    return coreAdminHttp.request(`/chat/rooms/${encodeURIComponent(roomId)}/delivery`, {
      method: 'PUT',
      headers: organizationHeaders(organizationId),
      body: { messageId },
    });
  },

  async pinMessage(
    organizationId: string,
    roomId: string,
    messageId: string | null,
  ): Promise<{ pinnedMessageId: string | null }> {
    return coreAdminHttp.request(`/chat/rooms/${encodeURIComponent(roomId)}/pin`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: { messageId },
    });
  },

  async saveDraft(
    organizationId: string,
    roomId: string,
    draftText: string | null,
    replyToId: string | null = null,
  ): Promise<{ saved: boolean }> {
    return coreAdminHttp.request(`/chat/rooms/${encodeURIComponent(roomId)}/draft`, {
      method: 'PUT',
      headers: organizationHeaders(organizationId),
      body: { draftText, replyToId },
    });
  },

  async updatePreferences(
    organizationId: string,
    roomId: string,
    prefs: { archived?: boolean; mutedMinutes?: number; pinnedOrder?: number | null },
  ): Promise<ChatRoomSummary> {
    return coreAdminHttp.request(`/chat/rooms/${encodeURIComponent(roomId)}/preferences`, {
      method: 'PUT',
      headers: organizationHeaders(organizationId),
      body: prefs,
    });
  },

  async searchMessages(
    organizationId: string,
    q: string,
    roomId?: string,
    context?: ChatContext,
    options: { limit?: number; offset?: number; signal?: AbortSignal } = {},
  ): Promise<{ items: ChatMessageSearchHit[]; hasMore: boolean; offset: number }> {
    const params = new URLSearchParams({ q });
    if (roomId) params.set('roomId', roomId);
    if (context) {
      params.set('contextType', context.type);
      params.set('contextId', context.id);
    }
    if (options.limit !== undefined) params.set('limit', String(options.limit));
    if (options.offset !== undefined && options.offset > 0)
      params.set('offset', String(options.offset));
    return coreAdminHttp.request(`/chat/search?${params.toString()}`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal: options.signal,
    });
  },

  async listContacts(
    organizationId: string,
    q?: string,
    context?: { type: string; id: string },
    options: { limit?: number; offset?: number; signal?: AbortSignal } = {},
  ): Promise<{ items: ChatContact[]; hasMore: boolean; offset: number }> {
    const params = new URLSearchParams();
    if (q) params.set('q', q);
    if (context) {
      params.set('contextType', context.type);
      params.set('contextId', context.id);
    }
    if (options.limit !== undefined) params.set('limit', String(options.limit));
    if (options.offset !== undefined && options.offset > 0)
      params.set('offset', String(options.offset));
    const qs = params.toString();
    return coreAdminHttp.request(`/chat/contacts${qs ? '?' + qs : ''}`, {
      method: 'GET',
      headers: organizationHeaders(organizationId),
      signal: options.signal,
    });
  },

  async addMember(
    organizationId: string,
    roomId: string,
    personId: string,
  ): Promise<{ added: boolean; roomId: string; personId: string }> {
    return coreAdminHttp.request(`/chat/rooms/${encodeURIComponent(roomId)}/members`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: { personId },
    });
  },

  updateMember(
    organizationId: string,
    roomId: string,
    personId: string,
    role: 'member' | 'moderator' | 'readonly',
  ): Promise<{ personId: string; role: string; canWrite: boolean }> {
    return coreAdminHttp.request(
      `/chat/rooms/${encodeURIComponent(roomId)}/members/${encodeURIComponent(personId)}`,
      {
        method: 'PUT',
        headers: organizationHeaders(organizationId),
        body: { role },
      },
    );
  },

  async removeMember(
    organizationId: string,
    roomId: string,
    personId: string,
  ): Promise<{ removed: boolean; roomId: string; personId: string }> {
    return coreAdminHttp.request(
      `/chat/rooms/${encodeURIComponent(roomId)}/members/${encodeURIComponent(personId)}`,
      {
        method: 'DELETE',
        headers: organizationHeaders(organizationId),
      },
    );
  },

  transferOwnership(
    organizationId: string,
    roomId: string,
    personId: string,
    ownershipRecoveryVersion?: string,
  ) {
    return coreAdminHttp.request<{ roomId: string; ownerPersonId: string }>(
      `/chat/rooms/${encodeURIComponent(roomId)}/transfer-ownership`,
      {
        method: 'POST',
        headers: organizationHeaders(organizationId),
        body: ownershipRecoveryVersion ? { personId, ownershipRecoveryVersion } : { personId },
      },
    );
  },

  recoveryVersion(organizationId: string, roomId: string, signal: AbortSignal) {
    return coreAdminHttp.request<{ ownershipRecoveryVersion: string }>(
      `/chat/rooms/${encodeURIComponent(roomId)}/ownership-recovery`,
      { method: 'GET', headers: organizationHeaders(organizationId), signal },
    );
  },

  recoverOwnership(
    organizationId: string,
    roomId: string,
    personId: string,
    ownershipRecoveryVersion: string,
    signal: AbortSignal,
  ) {
    return coreAdminHttp.request<{ roomId: string; ownerPersonId: string }>(
      `/chat/rooms/${encodeURIComponent(roomId)}/ownership-recovery`,
      {
        method: 'POST',
        headers: organizationHeaders(organizationId),
        body: { personId, ownershipRecoveryVersion },
        signal,
      },
    );
  },

  deleteRoom(organizationId: string, roomId: string) {
    return coreAdminHttp.request<{ roomId: string; deleted: boolean }>(
      `/chat/rooms/${encodeURIComponent(roomId)}/delete`,
      { method: 'POST', headers: organizationHeaders(organizationId), body: { confirmed: true } },
    );
  },

  async leaveRoom(
    organizationId: string,
    roomId: string,
  ): Promise<{ left: boolean; roomId: string; personId: string }> {
    return coreAdminHttp.request(`/chat/rooms/${encodeURIComponent(roomId)}/leave`, {
      method: 'POST',
      headers: organizationHeaders(organizationId),
      body: {},
    });
  },
};
