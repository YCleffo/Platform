export type MessageMeta = { showSender: boolean; dayLabel: string; timeLabel: string };

export type NewChatType = 'direct' | 'group' | 'organization' | 'support';

export function availableChatTypes(
  can: (permission: string) => boolean,
  contextual: boolean,
): NewChatType[] {
  const direct = can('chat.rooms.direct');
  if (contextual) return direct ? ['direct'] : [];
  const types: NewChatType[] = [];
  if (direct) types.push('direct');
  if (can('chat.rooms.group')) types.push('group');
  if (can('chat.rooms.organization')) types.push('organization');
  if (direct) types.push('support');
  return types;
}

export type ChatContext = { type: string; id: string };

export type PendingAttachment = {
  kind: 'voice' | 'video_note' | 'audio' | 'video' | 'image' | 'document';
  blob: Blob;
  filename: string;
  durationSec?: number;
};

export type OutboundQueueItem = {
  roomId: string;
  body?: string;
  kind?: string;
  mediaAssetId?: string;
  clientKey: string;
  replyToId?: string;
};
