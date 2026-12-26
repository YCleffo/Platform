import {
  ConnectionState,
  LocalTrack,
  RemoteTrack,
  Room,
  RoomEvent,
  Track,
  VideoPresets,
  setLogLevel,
} from 'livekit-client';
import type { CallKind } from './callApi';
import type {
  CallSource,
  CallTrack,
  MediaDevice,
  MediaGrant,
  MediaIssue,
  MediaProvider,
  MediaStatus,
  MediaView,
  TrackStats,
} from './MediaProvider';
import { TrackSampler } from './trackStats';

function mediaIssue(error: unknown): MediaIssue {
  if (error instanceof Error) {
    if (error.name === 'NotAllowedError' || error.name === 'SecurityError') return 'permission';
    if (error.name === 'NotReadableError' || error.name === 'AbortError') return 'busy';
    if (error.name === 'NotSupportedError') return 'unsupported';
  }
  return 'unavailable';
}

function endpoint(path: string) {
  const url = new URL(path, window.location.origin);
  if (
    url.origin !== window.location.origin ||
    url.pathname !== '/livekit' ||
    url.search ||
    url.hash
  ) {
    throw new Error('Invalid media endpoint');
  }
  if (url.protocol !== 'https:' && !['localhost', '127.0.0.1', '[::1]'].includes(url.hostname)) {
    throw new Error('Secure media origin required');
  }
  url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:';
  return url.href;
}

function status(state: ConnectionState): MediaStatus {
  if (state === ConnectionState.SignalReconnecting || state === ConnectionState.Reconnecting) {
    return 'reconnecting';
  }
  return state;
}

export class LiveKitMediaProvider implements MediaProvider {
  private readonly room = new Room({
    adaptiveStream: true,
    dynacast: true,
    disconnectOnPageLeave: true,
    stopLocalTrackOnUnpublish: true,
    videoCaptureDefaults: {
      resolution: VideoPresets.h720.resolution,
      frameRate: 30,
      facingMode: 'user',
    },
    audioCaptureDefaults: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
    publishDefaults: {
      simulcast: true,
      videoEncoding: VideoPresets.h720.encoding,
      videoSimulcastLayers: [VideoPresets.h180, VideoPresets.h360],
      stopMicTrackOnMute: true,
    },
  });
  private readonly tracks = new Map<
    string,
    { track: Track; view: CallTrack; sampler: TrackSampler }
  >();
  private devices: MediaDevice[] = [];
  private deviceRevision = 0;
  private onChange?: (view: MediaView) => void;
  private issue?: MediaIssue;

  async connect(grant: MediaGrant, kind: CallKind, onChange: (view: MediaView) => void) {
    setLogLevel('silent');
    this.onChange = onChange;
    const room = this.room;
    room
      .on(RoomEvent.ConnectionStateChanged, this.update)
      .on(RoomEvent.TrackSubscribed, this.update)
      .on(RoomEvent.TrackUnsubscribed, () => queueMicrotask(this.update))
      .on(RoomEvent.TrackUnpublished, this.update)
      .on(RoomEvent.TrackMuted, this.update)
      .on(RoomEvent.TrackUnmuted, this.update)
      .on(RoomEvent.LocalTrackPublished, this.update)
      .on(RoomEvent.LocalTrackUnpublished, this.update)
      .on(RoomEvent.ParticipantConnected, this.update)
      .on(RoomEvent.ParticipantDisconnected, this.update)
      .on(RoomEvent.ActiveSpeakersChanged, this.update)
      .on(RoomEvent.AudioPlaybackStatusChanged, this.update)
      .on(RoomEvent.VideoPlaybackStatusChanged, this.update)
      .on(RoomEvent.MediaDevicesChanged, this.refreshDevices)
      .on(RoomEvent.ActiveDeviceChanged, this.refreshDevices)
      .on(RoomEvent.MediaDevicesError, this.deviceError)
      .on(RoomEvent.TrackSubscriptionFailed, this.subscriptionFailed);
    await room.connect(endpoint(grant.endpoint), grant.token, { autoSubscribe: true });
    if (!this.onChange) return;
    await this.setEnabled('microphone', true);
    if (kind === 'video') await this.setEnabled('camera', true);
    await this.refreshDevices();
  }

  private update = () => {
    if (!this.onChange) return;
    const seen = new Set<string>();
    for (const participant of [
      this.room.localParticipant,
      ...this.room.remoteParticipants.values(),
    ]) {
      const local = participant === this.room.localParticipant;
      for (const publication of participant.trackPublications.values()) {
        const { track, trackSid: id, source } = publication;
        if (!track || source === Track.Source.Unknown) continue;
        seen.add(id);
        const existing = this.tracks.get(id);
        if (existing?.track === track) {
          if (existing.view.muted !== publication.isMuted) {
            existing.view = { ...existing.view, muted: publication.isMuted };
          }
          continue;
        }
        const view: CallTrack = {
          id,
          local,
          source,
          participant: participant.identity,
          muted: publication.isMuted,
          attach: (element) => {
            track.attach(element);
          },
          detach: (element) => {
            track.detach(element);
          },
        };
        this.tracks.set(id, { track, view, sampler: new TrackSampler() });
      }
    }
    for (const id of this.tracks.keys()) {
      if (!seen.has(id)) this.tracks.delete(id);
    }
    this.onChange({
      status: status(this.room.state),
      tracks: Array.from(this.tracks.values(), (entry) => entry.view),
      speakers: this.room.activeSpeakers.map((speaker) => speaker.identity),
      devices: this.devices,
      screenSupported: typeof navigator.mediaDevices?.getDisplayMedia === 'function',
      playbackBlocked: !this.room.canPlaybackAudio || !this.room.canPlaybackVideo,
      issue: this.issue,
    });
  };

  private refreshDevices = async () => {
    const revision = ++this.deviceRevision;
    try {
      const devices = await Room.getLocalDevices(undefined, false);
      if (revision !== this.deviceRevision || !this.onChange) return;
      this.devices = devices
        .filter(
          (device) =>
            device.deviceId &&
            (device.kind !== 'audiooutput' || 'setSinkId' in HTMLMediaElement.prototype),
        )
        .map((device) => ({
          kind: device.kind,
          id: device.deviceId,
          label: device.label,
          selected: this.room.getActiveDevice(device.kind) === device.deviceId,
        }));
      this.update();
    } catch (error) {
      this.deviceError(error);
    }
  };

  private deviceError = (error: unknown) => {
    this.issue = mediaIssue(error);
    this.update();
  };

  private subscriptionFailed = () => {
    this.issue = 'connection';
    this.update();
  };

  async setEnabled(source: CallSource, enabled: boolean) {
    if (!this.onChange) return;
    this.issue = undefined;
    const participant = this.room.localParticipant;
    try {
      if (source === 'microphone') await participant.setMicrophoneEnabled(enabled);
      if (source === 'camera') await participant.setCameraEnabled(enabled);
      if (source === 'screen_share') {
        await participant.setScreenShareEnabled(enabled, {
          audio: true,
          selfBrowserSurface: 'exclude',
        });
      }
      this.update();
      await this.refreshDevices();
    } catch (error) {
      this.deviceError(error);
    }
  }

  async switchDevice(kind: MediaDeviceKind, id: string) {
    try {
      this.issue = undefined;
      if (!(await this.room.switchActiveDevice(kind, id))) this.issue = 'unavailable';
      await this.refreshDevices();
    } catch (error) {
      this.deviceError(error);
    }
  }

  async startAudio() {
    this.issue = undefined;
    try {
      await Promise.all([this.room.startAudio(), this.room.startVideo()]);
    } catch {
      this.issue = 'permission';
    }
    this.update();
  }

  async stats(): Promise<TrackStats[]> {
    const results = await Promise.allSettled(
      Array.from(this.tracks.values(), async ({ track, view, sampler }) => {
        const report = await track.getRTCStatsReport();
        if (!report) return undefined;
        const transport =
          track instanceof LocalTrack
            ? track.sender?.transport
            : track instanceof RemoteTrack
              ? track.receiver?.transport
              : undefined;
        return sampler.read(view, report, transport?.iceTransport.state);
      }),
    );
    return results.flatMap((result) =>
      result.status === 'fulfilled' && result.value ? [result.value] : [],
    );
  }

  async disconnect() {
    this.onChange = undefined;
    this.deviceRevision++;
    this.room.removeAllListeners();
    this.tracks.clear();
    this.devices = [];
    await this.room.disconnect(true);
  }
}
