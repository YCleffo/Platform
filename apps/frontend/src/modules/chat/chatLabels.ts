import type { ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';

export function roomLabel(room: ChatRoomSummary): string {
  return room.roomType === 'direct' ? room.peerName || room.title : room.title;
}

export function wsStatusLabel(status: 'disconnected' | 'connecting' | 'connected'): string {
  if (status === 'connected') return chatT('wsConnected');
  if (status === 'connecting') return chatT('wsConnecting');
  return chatT('wsDisconnected');
}

export function isRoomMuted(room: Pick<ChatRoomSummary, 'mutedUntil'>): boolean {
  return Boolean(room.mutedUntil && Date.parse(room.mutedUntil) > Date.now());
}

export function kindLabel(kind: string | null | undefined): string {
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

export function roomTypeLabel(type: ChatRoomSummary['roomType']): string {
  if (type === 'direct') return chatT('roomTypeDirect');
  if (type === 'group') return chatT('roomTypeGroup');
  if (type === 'organization') return chatT('roomTypeOrg');
  if (type === 'support') return chatT('roomTypeSupport');
  return chatT('roomTypeContext');
}
