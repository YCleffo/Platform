import type { MediaAsset, MediaKind } from '@/shared/ui/media/types';

export type MediaSessionPolicy = 'exclusive' | 'independent';
export type MediaRepeat = 'off' | 'all' | 'one';

export interface MediaSource {
  url: string;
  headers?: Record<string, string>;
  allowCrossOrigin?: boolean;
  expiresAt?: string;
  release?: () => void;
  durationSeconds?: number | null;
}

export type ResolveMediaSource = (signal: AbortSignal) => Promise<MediaSource>;

export interface MediaControllerTrack {
  id: string;
  trackKey?: string;
  kind: MediaKind;
  src: string;
  resolveSource?: ResolveMediaSource;
  title?: string;
  artist?: string;
  artwork?: string;
  durationHint?: number;
  asset?: MediaAsset | null;
}

export type MediaQueueItem = MediaControllerTrack;

export interface MediaElementControls {
  play: () => Promise<void> | void;
  pause: () => void;
  stop: () => void;
  seek: (seconds: number) => void;
  setVolume: (volume: number) => void;
  setMuted: (muted: boolean) => void;
  setPlaybackRate: (rate: number) => void;
}

export interface MediaInstanceControls {
  id: string;
  policy: MediaSessionPolicy;
  getTrack: () => MediaControllerTrack;
  play: MediaElementControls['play'];
  pause: MediaElementControls['pause'];
  stop?: MediaElementControls['stop'];
  seek?: MediaElementControls['seek'];
  setVolume?: MediaElementControls['setVolume'];
  setMuted?: MediaElementControls['setMuted'];
  setPlaybackRate?: MediaElementControls['setPlaybackRate'];
}

export interface GlobalMediaHostControls extends MediaElementControls {
  load: (track: MediaControllerTrack, url: string, startTime: number) => void;
  video: HTMLVideoElement;
}

export interface MediaControllerState {
  activeId: string | null;
  activeTrack: MediaControllerTrack | null;
  hostedGlobally: boolean;
  playing: boolean;
  loading: boolean;
  buffering: boolean;
  currentTime: number;
  duration: number;
  buffered: number;
  volume: number;
  muted: boolean;
  playbackRate: number;
  error: string | null;
  ended: boolean;
  queue: MediaQueueItem[];
  queueIndex: number;
  repeat: MediaRepeat;
  shuffle: boolean;
}

export function isVideoKind(kind: MediaKind | undefined): boolean {
  return kind === 'video' || kind === 'video_note';
}

export function mediaTrackKey(track: MediaControllerTrack): string {
  return track.trackKey || track.src || track.id;
}
