import { computed, reactive, readonly, shallowRef } from 'vue';
import { ApiError } from '@/shared/api/errors';
import { closeFileViewer } from './fileViewer';
import {
  clearMediaSessionHandlers,
  registerMediaSessionHandlers,
  updateMediaSessionMetadata,
  updateMediaSessionPlaybackState,
  updateMediaSessionPosition,
} from './mediaSession';
import {
  isVideoKind,
  mediaTrackKey,
  type GlobalMediaHostControls,
  type MediaControllerState,
  type MediaControllerTrack,
  type MediaInstanceControls,
  type MediaQueueItem,
  type MediaSource,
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
  ...loadPrefs(),
  error: null,
  ended: false,
  queue: [],
  queueIndex: -1,
  repeat: 'off',
  shuffle: false,
});

const instances = new Map<string, MediaInstanceControls>();
const objectUrls = new Set<string>();
const host = shallowRef<GlobalMediaHostControls | null>(null);
const hostReady = computed(() => host.value !== null);
const videoSlots = shallowRef(new Map<string, HTMLElement>());
const dock = shallowRef<HTMLElement | null>(null);
const inlineVideoTarget = computed(() => {
  if (!state.hostedGlobally || !state.activeTrack || !isVideoKind(state.activeTrack.kind))
    return null;
  const key = mediaTrackKey(state.activeTrack);
  const preferred = instances.get(state.activeId ?? '');
  if (
    preferred &&
    videoSlots.value.has(preferred.id) &&
    mediaTrackKey(preferred.getTrack()) === key
  ) {
    return videoSlots.value.get(preferred.id) ?? null;
  }
  for (const [id, slot] of videoSlots.value) {
    const instance = instances.get(id);
    if (instance && mediaTrackKey(instance.getTrack()) === key) return slot;
  }
  return null;
});
const videoTarget = computed(() => inlineVideoTarget.value ?? dock.value);

let source: MediaSource | null = null;
let request: AbortController | null = null;
let generation = 0;
let wantsPlayback = false;
let resolvingSource = false;
let autoRecoveryUsed = false;
let stallTimer: ReturnType<typeof setTimeout> | undefined;
const order = shallowRef<number[]>([]);

function clearStall(): void {
  clearTimeout(stallTimer);
  stallTimer = undefined;
}

function invalidate(): void {
  generation++;
  resolvingSource = false;
  request?.abort();
  request = null;
  clearStall();
}

function syncPosition(): void {
  updateMediaSessionPosition(state.duration, state.currentTime, state.playbackRate);
}

function syncPlayback(): void {
  updateMediaSessionPlaybackState(state.playing ? 'playing' : state.activeId ? 'paused' : 'none');
}

function applyPreferences(target: MediaInstanceControls | GlobalMediaHostControls): void {
  target.setVolume?.(state.volume);
  target.setMuted?.(state.muted);
  target.setPlaybackRate?.(state.playbackRate);
}

function registerHost(controls: GlobalMediaHostControls): () => void {
  if (host.value) stop();
  host.value = controls;
  applyPreferences(controls);
  return () => {
    if (host.value !== controls) return;
    if (state.hostedGlobally) stop();
    host.value = null;
  };
}

function registerInstance(controls: MediaInstanceControls): () => void {
  instances.set(controls.id, controls);
  applyPreferences(controls);
  return () => {
    if (instances.get(controls.id) !== controls) return;
    if (!state.hostedGlobally && state.activeId === controls.id) stop();
    setVideoSlot(controls.id, null);
    instances.delete(controls.id);
  };
}

function setVideoSlot(id: string, element: HTMLElement | null): void {
  if (videoSlots.value.get(id) === (element ?? undefined)) return;
  const slots = new Map(videoSlots.value);
  if (element) slots.set(id, element);
  else slots.delete(id);
  videoSlots.value = slots;
}

function setVideoDock(element: HTMLElement | null): void {
  dock.value = element;
}

function activeControls() {
  return state.hostedGlobally ? host.value : instances.get(state.activeId ?? '');
}

function isTrackMatchingActive(track: MediaControllerTrack): boolean {
  return Boolean(state.activeTrack && mediaTrackKey(state.activeTrack) === mediaTrackKey(track));
}

function syncQueueIndex(track: MediaControllerTrack): void {
  const key = mediaTrackKey(track);
  state.queueIndex = state.queue.findIndex((item) => mediaTrackKey(item) === key);
}

function activate(track: MediaControllerTrack, hosted: boolean, startTime: number): void {
  deactivate();
  Object.assign(state, {
    activeId: track.id,
    activeTrack: track,
    hostedGlobally: hosted,
    currentTime: startTime,
    duration: track.durationHint ?? 0,
  });
  syncQueueIndex(track);
  updateMediaSessionMetadata(track);
  syncPosition();
  syncPlayback();
  syncSessionActions();
}

function syncSessionActions(): void {
  if (!state.activeId) return;
  registerMediaSessionHandlers({
    onPlay: () => void play(),
    onPause: () => pause(),
    onStop: () => stop(),
    onSeekBackward: (offset = 10) => seek(state.currentTime - offset),
    onSeekForward: (offset = 10) => seek(state.currentTime + offset),
    onSeekTo: seek,
    onPreviousTrack: canPrevious.value ? () => void playPrevious() : undefined,
    onNextTrack: canNext.value ? () => void playNext() : undefined,
  });
}

function fail(error: unknown): void {
  invalidate();
  wantsPlayback = false;
  if (
    state.hostedGlobally &&
    error instanceof ApiError &&
    [401, 403, 404, 410].includes(error.status)
  ) {
    host.value?.stop();
    source?.release?.();
    source = null;
    state.buffered = 0;
  } else {
    activeControls()?.pause();
  }
  state.playing = state.loading = state.buffering = false;
  state.error = error instanceof Error ? error.message : 'Playback failed';
  syncPlayback();
}

function expiresWithin(value: MediaSource, ms: number): boolean {
  return Boolean(value.expiresAt && Date.parse(value.expiresAt) <= Date.now() + ms);
}

async function start(reload = false, recovering = false): Promise<void> {
  const track = state.activeTrack;
  const controls = activeControls();
  if (!track || !controls) return;
  invalidate();
  const operation = generation;
  const abort = new AbortController();
  request = abort;
  wantsPlayback = true;
  state.loading = true;
  state.ended = false;
  state.error = null;
  try {
    if (state.hostedGlobally && host.value && (reload || !source || expiresWithin(source, 5000))) {
      // Events from the previous element cannot cancel an in-flight renewal or rewind it.
      resolvingSource = true;
      let next = track.resolveSource ? await track.resolveSource(abort.signal) : { url: track.src };
      if (
        operation === generation &&
        track.resolveSource &&
        expiresWithin(next, 0) &&
        !autoRecoveryUsed
      ) {
        next.release?.();
        autoRecoveryUsed = true;
        next = await track.resolveSource(abort.signal);
      }
      if (operation !== generation) {
        next.release?.();
        return;
      }
      resolvingSource = false;
      if (expiresWithin(next, 0)) {
        next.release?.();
        throw new ApiError(410, 'media_source_expired', 'Expired media source');
      }
      if (!next.url) {
        next.release?.();
        throw new Error('Missing media source');
      }
      const previous = source;
      source = next;
      if (next.durationSeconds && !state.duration) state.duration = next.durationSeconds;
      state.buffered = 0;
      try {
        host.value.load(track, next.url, state.currentTime);
      } finally {
        previous?.release?.();
      }
    }
    await controls.play();
    if (operation !== generation) return;
    state.playing = true;
    state.loading = state.buffering = false;
    syncPlayback();
    syncPosition();
  } catch (error) {
    if (operation !== generation) return;
    if (
      !recovering &&
      !resolvingSource &&
      source &&
      state.hostedGlobally &&
      error instanceof DOMException &&
      error.name === 'NotSupportedError' &&
      track.resolveSource
    ) {
      recover(error);
    } else {
      fail(error);
    }
  } finally {
    if (operation === generation) request = null;
  }
}

async function play(id = state.activeId): Promise<void> {
  if (!id) return;
  if (id === state.activeId && state.hostedGlobally) {
    if (wantsPlayback && state.loading) return;
    autoRecoveryUsed = false;
    await start(Boolean(state.error));
    return;
  }
  const instance = instances.get(id);
  if (instance?.policy === 'independent') {
    await instance.play();
    return;
  }
  const track = instance?.getTrack() ?? state.queue.find((item) => item.id === id);
  if (track) await playTrack(track);
}

async function playTrack(
  track: MediaControllerTrack,
  options?: { startTime?: number; queue?: MediaQueueItem[]; queueIndex?: number },
): Promise<void> {
  if (options?.queue) setQueue(options.queue, options.queueIndex ?? 0);
  const hosted = hostReady.value && Boolean(track.src || track.resolveSource);
  if (!hosted && !instances.has(track.id)) return;
  if (!isTrackMatchingActive(track) || hosted !== state.hostedGlobally) {
    if (!state.queue.some((item) => mediaTrackKey(item) === mediaTrackKey(track))) setQueue([]);
    activate(track, hosted, options?.startTime ?? 0);
  } else if (options?.startTime !== undefined) {
    seek(options.startTime);
  }
  autoRecoveryUsed = false;
  await start(Boolean(state.error));
}

function pause(): void {
  if (!state.activeId) return;
  invalidate();
  wantsPlayback = false;
  activeControls()?.pause();
  state.playing = state.loading = state.buffering = false;
  syncPlayback();
}

function toggle(id = state.activeId): void {
  if (id === state.activeId && (wantsPlayback || state.playing)) pause();
  else void play(id);
}

function deactivate(): void {
  invalidate();
  wantsPlayback = false;
  const previous = source;
  source = null;
  const controls = activeControls();
  Object.assign(state, {
    activeId: null,
    activeTrack: null,
    hostedGlobally: false,
    playing: false,
    loading: false,
    buffering: false,
    currentTime: 0,
    duration: 0,
    buffered: 0,
    error: null,
    ended: false,
    queueIndex: -1,
  });
  if (controls?.stop) controls.stop();
  else controls?.pause();
  previous?.release?.();
  clearMediaSessionHandlers();
}

function stop(): void {
  deactivate();
  setQueue([]);
}

async function retry(): Promise<void> {
  if (!state.activeId) return;
  autoRecoveryUsed = false;
  await start(true);
}

function seek(seconds: number): void {
  if (!state.activeId || !Number.isFinite(seconds)) return;
  state.currentTime = Math.max(0, state.duration > 0 ? Math.min(state.duration, seconds) : seconds);
  activeControls()?.seek?.(state.currentTime);
  syncPosition();
}

function seekRatio(ratio: number): void {
  if (state.duration > 0) seek(ratio * state.duration);
}

function updatePreferences(): void {
  if (host.value) applyPreferences(host.value);
  for (const instance of instances.values()) {
    if (instance.policy === 'exclusive') applyPreferences(instance);
  }
  savePrefs({ volume: state.volume, muted: state.muted, playbackRate: state.playbackRate });
}

function setVolume(value: number): void {
  if (!Number.isFinite(value)) return;
  state.volume = Math.min(1, Math.max(0, value));
  if (state.volume > 0) state.muted = false;
  updatePreferences();
}

function toggleMute(): void {
  state.muted = !state.muted;
  updatePreferences();
}

function setPlaybackRate(rate: number): void {
  state.playbackRate = (ALLOWED_RATES as readonly number[]).includes(rate) ? rate : 1;
  updatePreferences();
  syncPosition();
}

function cyclePlaybackRate(rates: readonly number[] = ALLOWED_RATES): number {
  setPlaybackRate(rates[(rates.indexOf(state.playbackRate) + 1) % rates.length] ?? 1);
  return state.playbackRate;
}

type StatePatch = Partial<
  Pick<
    MediaControllerState,
    | 'playing'
    | 'loading'
    | 'buffering'
    | 'currentTime'
    | 'duration'
    | 'buffered'
    | 'error'
    | 'ended'
  >
>;

function applyPatch(patch: StatePatch): void {
  if (patch.ended) {
    wantsPlayback = false;
    clearStall();
    state.playing = state.loading = state.buffering = false;
    state.ended = true;
    syncPlayback();
    if (state.repeat === 'one' || (state.repeat === 'all' && state.queue.length <= 1)) {
      seek(0);
      void play();
    } else if (canNext.value) {
      void playNext();
    } else {
      seek(0);
    }
    return;
  }

  Object.assign(state, patch);
  if (patch.playing !== undefined) syncPlayback();
  if (patch.currentTime !== undefined || patch.duration !== undefined) syncPosition();
  if (patch.buffering === false) clearStall();
  if (patch.buffering && wantsPlayback && stallTimer === undefined) {
    stallTimer = setTimeout(() => recover(new Error('Media buffering timed out')), 10000);
  }
}

function reportState(id: string, patch: StatePatch): void {
  const instance = instances.get(id);
  if (!instance || instance.policy !== 'exclusive' || state.hostedGlobally) return;
  if (patch.playing && !state.activeId)
    activate(instance.getTrack(), false, patch.currentTime ?? 0);
  if (state.activeId === id) applyPatch(patch);
}

function reportGlobalHostState(patch: StatePatch): void {
  if (
    !state.hostedGlobally ||
    resolvingSource ||
    (!wantsPlayback && (patch.playing || patch.ended))
  )
    return;
  applyPatch(patch);
}

function recover(error: Error): void {
  if (!state.hostedGlobally || resolvingSource || !source || !wantsPlayback) return;
  if (autoRecoveryUsed) {
    fail(error);
    return;
  }
  autoRecoveryUsed = true;
  activeControls()?.pause();
  state.playing = false;
  syncPlayback();
  void start(true, true);
}

function rebuildOrder(): void {
  const indexes = state.queue.map((_, index) => index);
  if (!state.shuffle) {
    order.value = indexes;
    return;
  }
  const current = state.queueIndex;
  const shuffled = indexes.filter((index) => index !== current);
  for (let i = shuffled.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1));
    [shuffled[i], shuffled[j]] = [shuffled[j]!, shuffled[i]!];
  }
  if (current >= 0) shuffled.unshift(current);
  order.value = shuffled;
}

function setQueue(items: MediaQueueItem[], startIndex = 0): void {
  state.queue = [...items];
  state.queueIndex = items.length ? Math.max(0, Math.min(items.length - 1, startIndex)) : -1;
  rebuildOrder();
  syncSessionActions();
}

function adjacent(direction: -1 | 1): number {
  const current = order.value.indexOf(state.queueIndex);
  if (current < 0 || state.queue.length <= 1) return -1;
  return (
    order.value[current + direction] ??
    (state.repeat === 'all' ? order.value[direction === 1 ? 0 : order.value.length - 1]! : -1)
  );
}

const canNext = computed(() => adjacent(1) >= 0);
const canPrevious = computed(() => adjacent(-1) >= 0);

async function playQueueIndex(index: number): Promise<void> {
  const track = state.queue[index];
  if (!track) return;
  if (index === state.queueIndex && isTrackMatchingActive(track)) {
    await play();
    return;
  }
  await playTrack(track);
}

function playNext(): Promise<void> {
  return playQueueIndex(adjacent(1));
}

function playPrevious(): Promise<void> {
  return playQueueIndex(adjacent(-1));
}

function cycleRepeat(): void {
  state.repeat = state.repeat === 'off' ? 'all' : state.repeat === 'all' ? 'one' : 'off';
  syncSessionActions();
}

function toggleShuffle(): void {
  state.shuffle = !state.shuffle;
  rebuildOrder();
  syncSessionActions();
}

function notifyRecordingStart(): void {
  pause();
  for (const instance of instances.values()) instance.pause();
}

function trackObjectUrl(url: string): string {
  if (url.startsWith('blob:')) objectUrls.add(url);
  return url;
}

function revokeObjectUrl(url: string | null | undefined): void {
  if (!url || !objectUrls.delete(url)) return;
  URL.revokeObjectURL?.(url);
}

function revokeAllObjectUrls(): void {
  for (const url of objectUrls) revokeObjectUrl(url);
}

function reset(): void {
  closeFileViewer();
  stop();
  for (const instance of instances.values()) {
    if (instance.stop) instance.stop();
    else instance.pause();
  }
  state.repeat = 'off';
  state.shuffle = false;
  revokeAllObjectUrls();
}

export const mediaController = {
  state: readonly(state),
  hostReady,
  activeVideo: computed(() =>
    state.hostedGlobally && isVideoKind(state.activeTrack?.kind) ? host.value?.video : undefined,
  ),
  videoTarget,
  inlineVideoTarget,
  registerHost,
  registerInstance,
  setVideoSlot,
  setVideoDock,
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
  recover,
  setQueue,
  playNext,
  playPrevious,
  playQueueIndex,
  canNext,
  canPrevious,
  cycleRepeat,
  toggleShuffle,
  isTrackMatchingActive,
  notifyRecordingStart,
  trackObjectUrl,
  revokeObjectUrl,
  revokeAllObjectUrls,
  reset,
};
