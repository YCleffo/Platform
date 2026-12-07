import { assetPlayback } from '@/shared/media/assetPlayback';
import type { ChatMessage } from './chatApi';

export function chatMessageAssetId(message: ChatMessage): string | undefined {
  return message.media?.id || message.mediaAssetId || undefined;
}

export function chatMessagePlayback(organizationId: string, message: ChatMessage) {
  return assetPlayback(
    organizationId,
    chatMessageAssetId(message)!,
    `${message.id}:${message.media?.mediaState ?? ''}`,
  );
}
