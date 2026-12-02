import { reactive, readonly } from 'vue';
import type { Router } from 'vue-router';
import {
  clearMediaSessionHandlers,
  registerMediaSessionHandlers,
  updateMediaSessionMetadata,
  updateMediaSessionPlaybackState,
  updateMediaSessionPosition,
} from './mediaSession';
import type {
  GlobalAudioHostControls,
  MediaControllerState,
  MediaControllerTrack,
  MediaInstanceControls,
  MediaQueueItem,
  MediaSessionPolicy,
} from './types';

const PREFS_STORAGE_KEY = 'platform.media.prefs.v1';
const ALLOWED_RATES = [0.5, 1, 1.25, 1.5, 2] as const;

interface StoredMediaPrefs {
  volume: number;
  muted: boolean;
  playbackRate: number;
}

function loadPrefs(): StoredMediaPrefs {
  const defaults: StoredMediaPrefs = { volume: 1, muted: false, playbackRate: 1 };
  if (typeof window === 'undefined') return defaults;
  try {
    const raw = window.localStorage.getItem(PREFS_STORAGE_KEY);
    if (!raw) return defaults;
    const parsed = JSON.parse(raw) as Partial<StoredMediaPrefs>;
    const volume =
      typeof parsed.volume === 'number' && Number.isFinite(parsed.volume)
        ? Math.min(1, Math.max(0, parsed.volume))
        : 1;
    const muted = typeof parsed.muted === 'boolean' ? parsed.muted : false;
    const playbackRate =
      typeof parsed.playbackRate === 'number' &&
      (ALLOWED_RATES as readonly number[]).includes(parsed.playbackRate)
        ? parsed.playbackRate
        : 1;
    return { volume, muted, playbackRate };
  } catch {
    return defaults;
  }
}

function savePrefs(prefs: StoredMediaPrefs): void {
  if (typeof window === 'undefined') return;
  try {
    window.localStorage.setItem(PREFS_STORAGE_KEY, JSON.stringify(prefs));
  } catch {
    // Ignore quota or private mode errors
  }
}

const initialPrefs = loadPrefs();

const state = reactive<MediaControllerState>({
  activeId: null,
  activeTrack: null,
  hostedGlobally: false,
  playing: false,
  loading: false,
  buffering: false,
  currentTime: 0,
  duration: 0,
  buffered: 0,
  volume: initialPrefs.volume,
  muted: initialPrefs.muted,
  playbackRate: initialPrefs.playbackRate,
  error: null,
  queue: [],
  queueIndex: -1,
});

const instances = new Map<string, MediaInstanceControls>();
const trackedObjectUrls = new Set<string>();
let globalHost: GlobalAudioHostControls | null = null;
let sessionHandlersBound = false;
let routerUnwatch: (() => void) | null = null;
let playRequestSeq = 0;

function isBackgroundAudioKind(kind: MediaControllerTrack['kind'] | undefined): boolean {
  return kind === 'audio' || kind === 'voice';
}

function ensureMediaSessionHandlers(): void {
  if (sessionHandlersBound) return;
  sessionHandlersBound = true;
  registerMediaSessionHandlers({
    onPlay: () => {
      if (state.activeId) void play(state.activeId);
    },
    onPause: () => pause(),
    onStop: () => stop(),
    onSeekBackward: (offset = 10) => seek(Math.max(0, state.currentTime - offset)),
    onSeekForward: (offset = 10) =>
      seek(state.duration > 0 ? Math.min(state.duration, state.currentTime + offset) : state.currentTime + offset),
    onSeekTo: (time) => seek(time),
    onPreviousTrack: () => {
      if (state.queue.length > 0 && state.queueIndex > 0) {
        void playPrevious();
      }
    },
    onNextTrack: () => {
      if (state.queue.length > 0 && state.queueIndex < state.queue.length - 1) {
        void playNext();
      }
    },
  });
}

function persistCurrentPrefs(): void {
  savePrefs({
    volume: state.volume,
    muted: state.muted,
    playbackRate: state.playbackRate,
  });
}

function registerGlobalAudioHost(host: GlobalAudioHostControls): () => void {
  globalHost = host;
  host.setVolume(state.volume);
  host.setMuted(state.muted);
  host.setPlaybackRate(state.playbackRate);
  return () => {
    if (globalHost === host) {
      globalHost = null;
    }
  };
}

function registerInstance(controls: MediaInstanceControls): () => void {
  instances.set(controls.id, controls);
  // Apply current global preferences to newly registered instance
  controls.setVolume?.(state.volume);
  controls.setMuted?.(state.muted);
  controls.setPlaybackRate?.(state.playbackRate);

  return () => {
    unregisterInstance(controls.id);
  };
}

function clearActiveState(): void {
  state.activeId = null;
  state.activeTrack = null;
  state.hostedGlobally = false;
  state.playing = false;
  state.loading = false;
  state.buffering = false;
  state.currentTime = 0;
  state.duration = 0;
  state.buffered = 0;
  state.error = null;
  updateMediaSessionMetadata(null);
  updateMediaSessionPlaybackState('none');
}

function unregisterInstance(id: string): void {
  instances.delete(id);
  if (state.activeId !== id || state.hostedGlobally) {
    return;
  }

  // Hand off audio/voice playback to the persistent global host when component unmounts
  const track = state.activeTrack;
  if (
    globalHost &&
    track &&
    track.src &&
    isBackgroundAudioKind(track.kind) &&
    (state.playing || state.currentTime > 0)
  ) {
    const reqId = ++playRequestSeq;
    const resumeTime = state.currentTime;
    const shouldPlay = state.playing;
    state.hostedGlobally = true;
    void globalHost.loadAndPlay(track, resumeTime, shouldPlay).catch((err) => {
      if (reqId !== playRequestSeq) return;
      state.playing = false;
      state.error = err instanceof Error ? err.message : 'Playback failed';
      updateMediaSessionPlaybackState('paused');
    });
    return;
  }

  clearActiveState();
}

function pauseAllExcept(exceptId: string | null, policy: MediaSessionPolicy = 'exclusive'): void {
  if (policy === 'independent') return;
  for (const [id, inst] of instances.entries()) {
    if (id !== exceptId && inst.policy === 'exclusive') {
      inst.pause();
    }
  }
  if (exceptId !== '__global_host__' && state.hostedGlobally) {
    globalHost?.pause();
  }
}

function syncQueueIndexForTrack(track: MediaControllerTrack): void {
  if (state.queue.length === 0) return;
  const idx = state.queue.findIndex(
    (item) =>
      item.id === track.id ||
      (track.trackKey && item.trackKey === track.trackKey) ||
      (track.src && item.src === track.src),
  );
  if (idx >= 0) {
    state.queueIndex = idx;
  }
}

function findTrackById(id: string): MediaControllerTrack | null {
  const inst = instances.get(id);
  if (inst) return inst.getTrack();
  if (state.activeTrack && (state.activeTrack.id === id || state.activeTrack.trackKey === id)) {
    return state.activeTrack;
  }
  const queued = state.queue.find((item) => item.id === id || item.trackKey === id);
  return queued ? { ...queued } : null;
}

async function play(id?: string): Promise<void> {
  const targetId = id ?? state.activeId;
  if (!targetId) return;

  const inst = instances.get(targetId);
  if (inst) {
    const reqId = ++playRequestSeq;
    if (inst.policy === 'exclusive') {
      pauseAllExcept(targetId, 'exclusive');
      globalHost?.stop();
      state.hostedGlobally = false;
      state.activeId = targetId;
      state.activeTrack = inst.getTrack();
      state.error = null;
      syncQueueIndexForTrack(state.activeTrack);
      ensureMediaSessionHandlers();
      updateMediaSessionMetadata(state.activeTrack);
      updateMediaSessionPlaybackState('playing');
    }

    try {
      await inst.play();
      if (reqId !== playRequestSeq) return;
      if (inst.policy === 'exclusive') {
        state.playing = true;
        updateMediaSessionPlaybackState('playing');
      }
    } catch (err) {
      if (reqId !== playRequestSeq) return;
      if (inst.policy === 'exclusive') {
        state.playing = false;
        state.error = err instanceof Error ? err.message : 'Playback failed';
        updateMediaSessionPlaybackState('paused');
      }
    }
    return;
  }

  // Fallback to persistent global audio host when component is unmounted
  const track = findTrackById(targetId);
  if (track && globalHost && isBackgroundAudioKind(track.kind) && track.src) {
    const isSameActive =
      state.hostedGlobally &&
      state.activeTrack &&
      (state.activeTrack.id === track.id ||
        (track.trackKey && state.activeTrack.trackKey === track.trackKey) ||
        state.activeTrack.src === track.src);
    if (isSameActive) {
      const reqId = ++playRequestSeq;
      state.error = null;
      try {
        await globalHost.play();
        if (reqId !== playRequestSeq) return;
        state.playing = true;
        updateMediaSessionPlaybackState('playing');
      } catch (err) {
        if (reqId !== playRequestSeq) return;
        state.playing = false;
        state.error = err instanceof Error ? err.message : 'Playback failed';
        updateMediaSessionPlaybackState('paused');
      }
    } else {
      await playTrack(track);
    }
  }
}

async function playTrack(
  track: MediaControllerTrack,
  options?: { startTime?: number; queue?: MediaQueueItem[]; queueIndex?: number },
): Promise<void> {
  if (options?.queue) {
    setQueue(options.queue, options.queueIndex ?? 0);
  }
  const inst = instances.get(track.id);
  if (inst) {
    await play(track.id);
    if (typeof options?.startTime === 'number' && options.startTime > 0) {
      seek(options.startTime);
    }
    return;
  }

  if (!globalHost || !isBackgroundAudioKind(track.kind) || !track.src) return;
  const reqId = ++playRequestSeq;
  pauseAllExcept('__global_host__', 'exclusive');
  state.hostedGlobally = true;
  state.activeId = track.id;
  state.activeTrack = track;
  state.error = null;
  state.currentTime = options?.startTime ?? 0;
  state.duration = track.durationHint ?? 0;
  syncQueueIndexForTrack(track);
  ensureMediaSessionHandlers();
  updateMediaSessionMetadata(track);
  updateMediaSessionPlaybackState('playing');

  try {
    await globalHost.loadAndPlay(track, options?.startTime ?? 0, true);
    if (reqId !== playRequestSeq) return;
    state.playing = true;
    updateMediaSessionPlaybackState('playing');
  } catch (err) {
    if (reqId !== playRequestSeq) return;
    state.playing = false;
    state.error = err instanceof Error ? err.message : 'Playback failed';
    updateMediaSessionPlaybackState('paused');
  }
}

function pause(id?: string): void {
  const targetId = id ?? state.activeId;
  if (!targetId) return;
  if (state.hostedGlobally && targetId === state.activeId) {
    globalHost?.pause();
    state.playing = false;
    updateMediaSessionPlaybackState('paused');
    return;
  }
  const inst = instances.get(targetId);
  inst?.pause();
  if (state.activeId === targetId) {
    state.playing = false;
    updateMediaSessionPlaybackState('paused');
  }
}

function toggle(id: string): void {
  if (state.activeId === id && state.playing) {
    pause(id);
  } else {
    void play(id);
  }
}

function stop(): void {
  playRequestSeq++;
  if (state.hostedGlobally) {
    globalHost?.stop();
  }
  if (state.activeId) {
    const inst = instances.get(state.activeId);
    if (inst?.stop) {
      inst.stop();
    } else {
      inst?.pause();
      inst?.seek?.(0);
    }
  }
  clearActiveState();
}

async function retry(): Promise<void> {
  if (!state.activeId || !state.activeTrack) return;
  const reqId = ++playRequestSeq;
  state.error = null;
  if (state.hostedGlobally && globalHost) {
    try {
      await globalHost.retry();
      if (reqId !== playRequestSeq) return;
      state.playing = true;
      updateMediaSessionPlaybackState('playing');
    } catch (err) {
      if (reqId !== playRequestSeq) return;
      state.playing = false;
      state.error = err instanceof Error ? err.message : 'Playback failed';
      updateMediaSessionPlaybackState('paused');
    }
    return;
  }
  const inst = instances.get(state.activeId);
  if (inst?.retry) {
    await inst.retry();
  } else {
    await play(state.activeId);
  }
}

function seek(seconds: number): void {
  if (!state.activeId || !Number.isFinite(seconds)) return;
  const clamped = Math.max(0, state.duration > 0 ? Math.min(state.duration, seconds) : seconds);
  if (state.hostedGlobally) {
    globalHost?.seek(clamped);
  } else {
    const inst = instances.get(state.activeId);
    inst?.seek?.(clamped);
  }
  state.currentTime = clamped;
  updateMediaSessionPosition(state.duration, state.currentTime, state.playbackRate);
}

function seekRatio(ratio: number): void {
  if (!state.duration || state.duration <= 0) return;
  const clamped = Math.min(1, Math.max(0, ratio));
  seek(clamped * state.duration);
}

function setVolume(volume: number): void {
  const clamped = Math.min(1, Math.max(0, Number.isFinite(volume) ? volume : 1));
  state.volume = clamped;
  if (clamped > 0 && state.muted) {
    state.muted = false;
  }
  for (const inst of instances.values()) {
    inst.setVolume?.(clamped);
    inst.setMuted?.(state.muted);
  }
  globalHost?.setVolume(clamped);
  globalHost?.setMuted(state.muted);
  persistCurrentPrefs();
}

function toggleMute(): void {
  state.muted = !state.muted;
  for (const inst of instances.values()) {
    inst.setMuted?.(state.muted);
  }
  globalHost?.setMuted(state.muted);
  persistCurrentPrefs();
}

function setPlaybackRate(rate: number): void {
  const validRate = (ALLOWED_RATES as readonly number[]).includes(rate) ? rate : 1;
  state.playbackRate = validRate;
  for (const inst of instances.values()) {
    inst.setPlaybackRate?.(validRate);
  }
  globalHost?.setPlaybackRate(validRate);
  updateMediaSessionPosition(state.duration, state.currentTime, state.playbackRate);
  persistCurrentPrefs();
}

function cyclePlaybackRate(rates: readonly number[] = [1, 1.5, 2]): number {
  const idx = rates.indexOf(state.playbackRate);
  const next = rates[(idx + 1) % rates.length] ?? 1;
  setPlaybackRate(next);
  return next;
}

type StatePatch = Partial<
  Pick<MediaControllerState, 'playing' | 'loading' | 'buffering' | 'currentTime' | 'duration' | 'buffered' | 'error'>
> & { ended?: boolean };

function applyActiveStatePatch(patch: StatePatch): void {
  if (patch.ended) {
    if (state.queue.length > 0 && state.queueIndex >= 0 && state.queueIndex < state.queue.length - 1) {
      void playNext();
      return;
    }
    state.playing = false;
    state.currentTime = 0;
    state.buffering = false;
    updateMediaSessionPlaybackState('none');
    return;
  }

  if (patch.playing !== undefined) {
    state.playing = patch.playing;
    updateMediaSessionPlaybackState(patch.playing ? 'playing' : 'paused');
  }
  if (patch.loading !== undefined) state.loading = patch.loading;
  if (patch.buffering !== undefined) state.buffering = patch.buffering;
  if (patch.currentTime !== undefined) state.currentTime = patch.currentTime;
  if (patch.duration !== undefined) state.duration = patch.duration;
  if (patch.buffered !== undefined) state.buffered = patch.buffered;
  if (patch.error !== undefined) state.error = patch.error;

  if (patch.currentTime !== undefined || patch.duration !== undefined) {
    updateMediaSessionPosition(state.duration, state.currentTime, state.playbackRate);
  }
}

function reportState(id: string, patch: StatePatch): void {
  const inst = instances.get(id);
  if (!inst || inst.policy === 'independent') return;

  if (patch.playing && state.activeId !== id) {
    pauseAllExcept(id, 'exclusive');
    globalHost?.stop();
    state.hostedGlobally = false;
    state.activeId = id;
    state.activeTrack = inst.getTrack();
    syncQueueIndexForTrack(state.activeTrack);
    ensureMediaSessionHandlers();
    updateMediaSessionMetadata(state.activeTrack);
  }

  if (state.activeId !== id || state.hostedGlobally) return;
  applyActiveStatePatch(patch);
}

function reportGlobalHostState(patch: StatePatch): void {
  if (!state.hostedGlobally) return;
  applyActiveStatePatch(patch);
}

function setQueue(items: MediaQueueItem[], startIndex = 0): void {
  state.queue = [...items];
  state.queueIndex = items.length > 0 ? Math.max(0, Math.min(items.length - 1, startIndex)) : -1;
}

async function playNext(): Promise<void> {
  if (state.queueIndex < 0 || state.queueIndex >= state.queue.length - 1) return;
  state.queueIndex += 1;
  const item = state.queue[state.queueIndex];
  if (!item) return;
  if (instances.has(item.id)) {
    await play(item.id);
  } else {
    await playTrack({ ...item });
  }
}

async function playPrevious(): Promise<void> {
  if (state.queueIndex <= 0) return;
  state.queueIndex -= 1;
  const item = state.queue[state.queueIndex];
  if (!item) return;
  if (instances.has(item.id)) {
    await play(item.id);
  } else {
    await playTrack({ ...item });
  }
}

function isTrackMatchingActive(trackKeyOrSrc: string | null | undefined): boolean {
  if (!trackKeyOrSrc || !state.activeTrack) return false;
  return (
    state.activeId === trackKeyOrSrc ||
    state.activeTrack.id === trackKeyOrSrc ||
    state.activeTrack.trackKey === trackKeyOrSrc ||
    state.activeTrack.src === trackKeyOrSrc
  );
}

function notifyRecordingStart(): void {
  pauseAllExcept(null, 'exclusive');
  if (state.hostedGlobally) {
    globalHost?.pause();
  }
  state.playing = false;
  updateMediaSessionPlaybackState('paused');
}

function trackObjectUrl(url: string): string {
  if (url.startsWith('blob:')) {
    trackedObjectUrls.add(url);
  }
  return url;
}

function revokeObjectUrl(url: string | null | undefined): void {
  if (!url) return;
  trackedObjectUrls.delete(url);
  if (url.startsWith('blob:') && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
    try {
      URL.revokeObjectURL(url);
    } catch {
      // Ignore
    }
  }
}

function revokeAllObjectUrls(): void {
  for (const url of trackedObjectUrls) {
    if (typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
      try {
        URL.revokeObjectURL(url);
      } catch {
        // Ignore
      }
    }
  }
  trackedObjectUrls.clear();
}

function bindRouter(_router: Router): () => void {
  if (routerUnwatch) {
    routerUnwatch();
  }
  // Normal navigation must not interrupt allowed global audio; cleanup happens on logout/context change.
  routerUnwatch = () => {
    routerUnwatch = null;
  };
  return routerUnwatch;
}

function reset(): void {
  playRequestSeq++;
  pauseAllExcept(null, 'exclusive');
  globalHost?.stop();
  clearActiveState();
  state.queue = [];
  state.queueIndex = -1;
  revokeAllObjectUrls();
  clearMediaSessionHandlers();
  sessionHandlersBound = false;
}

export const mediaController = {
  state: readonly(state),
  registerGlobalAudioHost,
  registerInstance,
  unregisterInstance,
  play,
  playTrack,
  pause,
  toggle,
  stop,
  retry,
  seek,
  seekRatio,
  setVolume,
  toggleMute,
  setPlaybackRate,
  cyclePlaybackRate,
  reportState,
  reportGlobalHostState,
  setQueue,
  playNext,
  playPrevious,
  isTrackMatchingActive,
  notifyRecordingStart,
  trackObjectUrl,
  revokeObjectUrl,
  revokeAllObjectUrls,
  bindRouter,
  reset,
};

export function useMediaController() {
  return mediaController;
}
