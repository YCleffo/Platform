export type MessageMeta = { showSender: boolean; dayLabel: string; timeLabel: string };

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
