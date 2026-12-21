import { mediaApi } from '@/shared/api/mediaApi';
import { ApiError } from '@/shared/api/errors';
import type { ResolveMediaSource } from './types';

export function isPlayableMedia(kind: string): kind is 'audio' | 'voice' | 'video' | 'video_note' {
  return kind === 'audio' || kind === 'voice' || kind === 'video' || kind === 'video_note';
}

export function assetPlayback(organizationId: string, assetId: string, occurrence?: string) {
  const resolveSource: ResolveMediaSource = (signal) =>
    mediaApi.getPlaybackUrl(organizationId, assetId, undefined, signal);
  const resolveWaveform = (signal: AbortSignal) =>
    mediaApi.getWaveform(organizationId, assetId, signal);
  return {
    trackKey: JSON.stringify([organizationId, assetId, occurrence]),
    resolveSource,
    resolveWaveform,
  };
}

/** Progressive image source: prefers the optimized preview and falls back to the original. */
export function assetImagePreview(organizationId: string, assetId: string): ResolveMediaSource {
  return async (signal) => {
    try {
      return await mediaApi.getPlaybackUrl(organizationId, assetId, 'preview', signal);
    } catch (error) {
      if (
        signal.aborted ||
        !(error instanceof ApiError) ||
        error.status !== 404 ||
        error.code !== 'not_found'
      )
        throw error;
      return mediaApi.getPlaybackUrl(organizationId, assetId, undefined, signal);
    }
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
