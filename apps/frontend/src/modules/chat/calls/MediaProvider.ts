import type { CallKind } from './callApi';

export interface MediaGrant {
  provider: string;
  endpoint: string;
  token: string;
}

export type CallSource = 'microphone' | 'camera' | 'screen_share';
export type MediaSource = CallSource | 'screen_share_audio';
export type MediaIssue = 'permission' | 'unavailable' | 'busy' | 'unsupported' | 'connection';
export type MediaStatus = 'connecting' | 'connected' | 'reconnecting' | 'disconnected';

export interface CallTrack {
  id: string;
  participant: string;
  source: MediaSource;
  local: boolean;
  muted: boolean;
  attach(element: HTMLMediaElement): void;
  detach(element: HTMLMediaElement): void;
}

export interface MediaDevice {
  kind: MediaDeviceKind;
  id: string;
  label: string;
  selected: boolean;
}

export interface MediaView {
  status: MediaStatus;
  tracks: CallTrack[];
  speakers: string[];
  devices: MediaDevice[];
  screenSupported: boolean;
  playbackBlocked: boolean;
  issue?: MediaIssue;
}

export interface TrackStats {
  id: string;
  participant: string;
  source: MediaSource;
  local: boolean;
  codec?: string;
  width?: number;
  height?: number;
  bitrate?: number;
  fps?: number;
  rtt?: number;
  jitter?: number;
  loss?: number;
  ice?: string;
  candidateType?: string;
  protocol?: string;
  relayProtocol?: string;
}

export interface MediaProvider {
  connect(grant: MediaGrant, kind: CallKind, onChange: (view: MediaView) => void): Promise<void>;
  setEnabled(source: CallSource, enabled: boolean): Promise<void>;
  switchDevice(kind: MediaDeviceKind, id: string): Promise<void>;
  startAudio(): Promise<void>;
  stats(): Promise<TrackStats[]>;
  disconnect(): Promise<void>;
}

export async function loadMediaProvider(name: string): Promise<MediaProvider> {
  if (name !== 'livekit') throw new Error('Unsupported media provider');
  const { LiveKitMediaProvider } = await import('./LiveKitMediaProvider');
  return new LiveKitMediaProvider();
}
