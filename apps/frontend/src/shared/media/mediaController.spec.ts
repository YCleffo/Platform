import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/errors';
import { mediaController } from './mediaController';
import type { GlobalMediaHostControls, MediaControllerTrack, MediaSource } from './types';

const audio: MediaControllerTrack = {
  id: 'a',
  trackKey: 'voice-a',
  kind: 'voice',
  src: '/a.ogg',
  durationHint: 90,
};
const video: MediaControllerTrack = { id: 'b', trackKey: 'video-b', kind: 'video', src: '/b.webm' };
const note: MediaControllerTrack = { id: 'c', kind: 'video_note', src: '/c.webm' };

function makeHost() {
  return {
    video: document.createElement('video'),
    load: vi.fn(),
    play: vi.fn<() => Promise<void>>().mockResolvedValue(undefined),
    pause: vi.fn(),
    stop: vi.fn(),
    seek: vi.fn(),
    setVolume: vi.fn(),
    setMuted: vi.fn(),
    setPlaybackRate: vi.fn(),
  } satisfies GlobalMediaHostControls;
}

describe('mediaController', () => {
  let host: ReturnType<typeof makeHost>;
  let unregister: () => void;

  beforeEach(() => {
    mediaController.reset();
    host = makeHost();
    unregister = mediaController.registerHost(host);
  });

  afterEach(() => {
    mediaController.reset();
    unregister();
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it('keeps already hosted playback and position when the originating player unmounts', async () => {
    const play = vi.fn();
    const remove = mediaController.registerInstance({
      id: 'inline',
      policy: 'exclusive',
      getTrack: () => ({ ...audio, id: 'inline' }),
      play,
      pause: vi.fn(),
    });
    await mediaController.play('inline');
    mediaController.reportGlobalHostState({ currentTime: 31 });
    remove();
    expect(play).not.toHaveBeenCalled();
    expect(host.load).toHaveBeenCalledExactlyOnceWith(
      expect.objectContaining({ id: 'inline' }),
      '/a.ogg',
      0,
    );
    expect(host.stop).not.toHaveBeenCalled();
    expect(mediaController.state).toMatchObject({
      playing: true,
      currentTime: 31,
      hostedGlobally: true,
    });
    expect(mediaController.isTrackMatchingActive(audio)).toBe(true);
  });

  it('ignores a stale source when a second track starts and releases late blobs', async () => {
    let finish!: (source: MediaSource) => void;
    const resolveSource = vi.fn(
      (_: AbortSignal) =>
        new Promise<MediaSource>((resolve) => {
          finish = resolve;
        }),
    );
    const first = mediaController.playTrack({ ...audio, resolveSource });
    await mediaController.playTrack(video);
    expect(resolveSource.mock.calls[0]?.[0].aborted).toBe(true);
    const release = vi.fn();
    finish({ url: 'blob:stale', release });
    await first;
    expect(release).toHaveBeenCalledOnce();
    expect(host.load).toHaveBeenCalledExactlyOnceWith(
      expect.objectContaining({ id: video.id }),
      video.src,
      0,
    );
    expect(mediaController.state.activeId).toBe(video.id);
  });

  it('aborts pending start on pause or reset and never reinstalls state after the boundary', async () => {
    let complete!: () => void;
    host.play.mockImplementationOnce(
      () =>
        new Promise<void>((resolve) => {
          complete = resolve;
        }),
    );
    const pending = mediaController.playTrack(video);
    mediaController.pause();
    complete();
    await pending;
    expect(mediaController.state).toMatchObject({ playing: false, loading: false });
    mediaController.setQueue([video, audio]);
    mediaController.reset();
    expect(host.stop).toHaveBeenCalledOnce();
    expect(mediaController.state).toMatchObject({ activeId: null, queue: [], currentTime: 0 });
  });

  it('refreshes an expired URL when resuming and restores position after a network error', async () => {
    const resolveSource = vi
      .fn()
      .mockResolvedValueOnce({ url: '/old', expiresAt: new Date(0).toISOString() })
      .mockResolvedValueOnce({ url: '/fresh' })
      .mockResolvedValueOnce({ url: '/recovered' });
    await mediaController.playTrack({ ...audio, resolveSource });
    mediaController.seek(43);
    mediaController.pause();
    await mediaController.play();
    expect(host.load).toHaveBeenLastCalledWith(
      expect.objectContaining({ id: audio.id }),
      '/fresh',
      43,
    );
    mediaController.recover(new Error('Network failed'));
    await vi.waitFor(() => expect(mediaController.state.playing).toBe(true));
    expect(host.load).toHaveBeenLastCalledWith(
      expect.objectContaining({ id: audio.id }),
      '/recovered',
      43,
    );
    mediaController.recover(new Error('Network failed again'));
    expect(mediaController.state).toMatchObject({ playing: false, error: 'Network failed again' });
    expect(resolveSource).toHaveBeenCalledTimes(3);
  });

  it('releases the old source and stops retrying after ACL revocation', async () => {
    const release = vi.fn();
    const resolveSource = vi
      .fn()
      .mockResolvedValueOnce({ url: '/old', release })
      .mockRejectedValue(new ApiError(403, 'access_denied', 'Access denied'));
    await mediaController.playTrack({ ...audio, resolveSource });
    mediaController.recover(new Error('Network failed'));
    await vi.waitFor(() => expect(mediaController.state.error).toBe('Access denied'));
    expect(resolveSource).toHaveBeenCalledTimes(2);
    expect(host.stop).toHaveBeenCalledOnce();
    expect(release).toHaveBeenCalledOnce();
    expect(mediaController.state).toMatchObject({ playing: false, loading: false, buffered: 0 });
  });

  it('runs one bounded recovery for a stalled element', async () => {
    vi.useFakeTimers();
    await mediaController.playTrack(audio);
    mediaController.reportGlobalHostState({ buffering: true });
    await vi.advanceTimersByTimeAsync(10000);
    expect(host.load).toHaveBeenCalledTimes(2);
    mediaController.reportGlobalHostState({ buffering: true });
    await vi.advanceTimersByTimeAsync(10000);
    expect(host.load).toHaveBeenCalledTimes(2);
    expect(mediaController.state.error).toBeTruthy();
  });

  it('advances voice and video in order, wraps repeat-all and repeats a track in place', async () => {
    await mediaController.playTrack(audio, { queue: [audio, video, note] });
    mediaController.reportGlobalHostState({ ended: true });
    expect(mediaController.state.activeId).toBe(video.id);
    await vi.waitFor(() => expect(mediaController.state.playing).toBe(true));
    mediaController.cycleRepeat();
    await mediaController.playPrevious();
    await mediaController.playPrevious();
    expect(mediaController.state.activeId).toBe(note.id);
    mediaController.cycleRepeat();
    mediaController.reportGlobalHostState({ ended: true });
    expect(host.seek).toHaveBeenLastCalledWith(0);
    expect(mediaController.state.activeId).toBe(note.id);
  });

  it('uses a stable shuffle order without repeating a track before completing the queue', async () => {
    await mediaController.playTrack(audio, { queue: [audio, video, note] });
    mediaController.toggleShuffle();
    expect(mediaController.canPrevious.value).toBe(false);
    await mediaController.playNext();
    const second = mediaController.state.activeId;
    await mediaController.playNext();
    expect(new Set([audio.id, second, mediaController.state.activeId]).size).toBe(3);
    expect(mediaController.canNext.value).toBe(false);
    await mediaController.playPrevious();
    expect(mediaController.state.activeId).toBe(second);
  });

  it('keeps Media Session actions, metadata and position in sync with playback', async () => {
    const actions = new Map<MediaSessionAction, MediaSessionActionHandler | null>();
    const setPositionState = vi.fn();
    const session = {
      metadata: null as MediaMetadata | null,
      playbackState: 'none',
      setActionHandler: (action: MediaSessionAction, handler: MediaSessionActionHandler | null) =>
        actions.set(action, handler),
      setPositionState,
    };
    vi.stubGlobal('navigator', { mediaSession: session });
    vi.stubGlobal(
      'MediaMetadata',
      class {
        constructor(data: MediaMetadataInit) {
          Object.assign(this, data);
        }
      },
    );

    await mediaController.playTrack(
      { ...audio, title: 'Voice fixture' },
      { queue: [audio, video] },
    );
    expect(session.metadata?.title).toBe('Voice fixture');
    expect(session.playbackState).toBe('playing');
    actions.get('seekto')?.({ action: 'seekto', seekTime: 20 });
    expect(setPositionState).toHaveBeenLastCalledWith(
      expect.objectContaining({ position: 20, duration: 90 }),
    );
    actions.get('pause')?.({ action: 'pause' });
    expect(session.playbackState).toBe('paused');
    actions.get('nexttrack')?.({ action: 'nexttrack' });
    await vi.waitFor(() => expect(mediaController.state.activeId).toBe(video.id));
    expect(actions.get('nexttrack')).toBeNull();

    mediaController.reset();
    expect(session.metadata).toBeNull();
    expect(session.playbackState).toBe('none');
    expect(setPositionState).toHaveBeenLastCalledWith();
    expect([...actions.values()].every((handler) => handler === null)).toBe(true);
  });

  it('propagates playback preferences and releases the active Blob on scope reset', async () => {
    const release = vi.fn();
    await mediaController.playTrack({
      ...audio,
      resolveSource: async () => ({ url: 'blob:test', release }),
    });
    mediaController.setVolume(0.6);
    mediaController.toggleMute();
    mediaController.setPlaybackRate(1.5);
    expect(host.setVolume).toHaveBeenLastCalledWith(0.6);
    expect(host.setMuted).toHaveBeenLastCalledWith(true);
    expect(host.setPlaybackRate).toHaveBeenLastCalledWith(1.5);
    mediaController.notifyRecordingStart();
    expect(host.pause).toHaveBeenCalled();
    mediaController.reset();
    expect(release).toHaveBeenCalledOnce();
  });
});
