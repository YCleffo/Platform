import { mediaApi } from '@/shared/api/mediaApi';
import type { ResolveMediaSource } from './types';

export function isPlayableMedia(kind: string): kind is 'audio' | 'voice' | 'video' | 'video_note' {
  return kind === 'audio' || kind === 'voice' || kind === 'video' || kind === 'video_note';
}

export function assetPlayback(organizationId: string, assetId: string, occurrence?: string) {
  const resolveSource: ResolveMediaSource = (signal) => mediaApi.getPlaybackUrl(organizationId, assetId, undefined, signal);
  return {
    trackKey: JSON.stringify([organizationId, assetId, occurrence]),
    resolveSource,
  };
}

export function blobPlayback(download: (signal: AbortSignal) => Promise<Blob>): ResolveMediaSource {
  return async (signal) => {
    const blob = await download(signal);
    signal.throwIfAborted();
    const url = URL.createObjectURL(blob);
    return { url, release: () => URL.revokeObjectURL(url) };
  };
}
