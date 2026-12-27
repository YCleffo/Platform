import { computed, onBeforeUnmount, onMounted, ref, useId, watch, type Ref } from 'vue';
import type { MediaAsset } from '@/shared/ui/media/types';
import { readMediaPosition } from './mediaElement';
import { mediaController } from './mediaController';
import {
  mediaTrackKey,
  type MediaControllerTrack,
  type MediaSessionPolicy,
  type ResolveMediaSource,
} from './types';

export interface MediaPlayerProps {
  src?: string;
  trackKey?: string;
  resolveSource?: ResolveMediaSource;
  title?: string;
  asset?: MediaAsset | null;
  durationHint?: number;
  policy?: MediaSessionPolicy;
  autoplay?: boolean;
}

export interface MediaPlayerEmit {
  (e: 'start'): void;
  (e: 'play'): void;
  (e: 'pause'): void;
  (e: 'ended'): void;
  (e: 'error', message: string): void;
}

interface UseControlledMediaOptions {
  props: MediaPlayerProps & { poster?: string };
  emit: MediaPlayerEmit;
  kind: () => MediaControllerTrack['kind'];
  fallbackTitle: () => string;
  elementRef: Ref<HTMLMediaElement | null>;
  videoSlot?: Ref<HTMLElement | null>;
  onTimeUpdate?: (currentTime: number) => void;
  showSeekFeedback?: (label: string) => void;
  toggleFullscreen?: () => void;
}

export function useControlledMediaElement(options: UseControlledMediaOptions) {
  const { props, emit } = options;
  const instanceId = `media_${useId()}`;
  const exclusive = props.policy !== 'independent';
  const state = mediaController.state;
  const effectiveSrc = computed(() => props.src || props.asset?.playbackUrl || '');
  const hasSource = computed(() => Boolean(effectiveSrc.value || props.resolveSource));
  const displayTitle = computed(
    () => props.title || props.asset?.originalName || options.fallbackTitle(),
  );
  const durationHint = () => props.durationHint ?? props.asset?.durationSeconds ?? undefined;
  const getTrack = (): MediaControllerTrack => ({
    id: instanceId,
    trackKey:
      props.trackKey ??
      (props.asset?.id
        ? `asset:${props.asset.id}`
        : options.videoSlot
          ? undefined
          : effectiveSrc.value),
    kind: options.kind(),
    src: effectiveSrc.value,
    resolveSource: props.resolveSource,
    title: displayTitle.value,
    artwork: props.poster,
    durationHint: durationHint(),
    asset: props.asset,
  });
  const hosted = computed(() => exclusive && mediaController.hostReady.value);
  const isHostedMatch = computed(
    () => state.hostedGlobally && hosted.value && mediaController.isTrackMatchingActive(getTrack()),
  );
  const localPlaying = ref(false);
  const localLoading = ref(false);
  const localBuffering = ref(false);
  const localTime = ref(0);
  const localDuration = ref(durationHint() ?? 0);
  const localBuffered = ref(0);
  const localError = ref<string | null>(null);
  const localVolume = ref(state.volume);
  const localMuted = ref(state.muted);
  const localRate = ref(state.playbackRate);
  const isPlaying = computed(() => (isHostedMatch.value ? state.playing : localPlaying.value));
  const isLoading = computed(() => (isHostedMatch.value ? state.loading : localLoading.value));
  const isBuffering = computed(() =>
    isHostedMatch.value ? state.buffering : localBuffering.value,
  );
  const currentTime = computed(() => (isHostedMatch.value ? state.currentTime : localTime.value));
  const duration = computed(() => (isHostedMatch.value && state.duration) || localDuration.value);
  const bufferedRatio = computed(() =>
    isHostedMatch.value ? state.buffered : localBuffered.value,
  );
  const errorMessage = computed(() => (isHostedMatch.value ? state.error : localError.value));
  const volume = computed(() => (exclusive ? state.volume : localVolume.value));
  const muted = computed(() => (exclusive ? state.muted : localMuted.value));
  const playbackRate = computed(() => (exclusive ? state.playbackRate : localRate.value));
  const progressRatio = computed(() =>
    duration.value > 0 ? Math.min(1, currentTime.value / duration.value) : 0,
  );

  function getVideo(): HTMLVideoElement | null | undefined {
    if (
      isHostedMatch.value &&
      mediaController.inlineVideoTarget.value === options.videoSlot?.value
    ) {
      return mediaController.activeVideo.value;
    }
    const video = options.elementRef.value;
    return video instanceof HTMLVideoElement ? video : null;
  }

  function applyPreferences(): void {
    const element = options.elementRef.value;
    if (!element) return;
    element.volume = volume.value;
    element.muted = muted.value;
    element.playbackRate = playbackRate.value;
  }

  async function playLocal(): Promise<void> {
    localError.value = null;
    applyPreferences();
    const element = options.elementRef.value;
    if (!element) return;
    await element.play();
    if (options.elementRef.value === element && !element.paused) localPlaying.value = true;
  }

  function pauseLocal(): void {
    options.elementRef.value?.pause();
    localPlaying.value = localBuffering.value = false;
  }

  function seekLocal(seconds: number): void {
    const element = options.elementRef.value;
    if (element) element.currentTime = seconds;
    localTime.value = seconds;
    mediaController.reportState(instanceId, { currentTime: seconds });
  }

  const unregister = mediaController.registerInstance({
    id: instanceId,
    policy: exclusive ? 'exclusive' : 'independent',
    getTrack,
    play: playLocal,
    pause: pauseLocal,
    stop: () => {
      pauseLocal();
      seekLocal(0);
    },
    seek: seekLocal,
  });

  if (options.videoSlot) {
    watch(options.videoSlot, (element) => mediaController.setVideoSlot(instanceId, element), {
      flush: 'post',
    });
  }

  watch([volume, muted, playbackRate, options.elementRef], applyPreferences, { flush: 'post' });
  watch(
    () => mediaTrackKey(getTrack()),
    () => {
      if (!state.hostedGlobally && state.activeId === instanceId) mediaController.stop();
      localPlaying.value = localLoading.value = localBuffering.value = false;
      localTime.value = localBuffered.value = 0;
      localError.value = null;
      localDuration.value = durationHint() ?? 0;
    },
  );
  watch(durationHint, (hint) => {
    if (hint && localDuration.value <= 0) localDuration.value = hint;
  });
  watch(
    () => isHostedMatch.value && state.playing,
    (playing, wasPlaying) => {
      if (playing) emit('play');
      else if (wasPlaying) emit('pause');
    },
  );
  watch(
    () => isHostedMatch.value && state.ended,
    (ended) => {
      if (ended) emit('ended');
    },
    { flush: 'sync' },
  );
  watch(
    () => (isHostedMatch.value ? state.currentTime : null),
    (time) => {
      if (time !== null) options.onTimeUpdate?.(time);
    },
  );
  watch(
    () => (isHostedMatch.value ? state.error : null),
    (error) => {
      if (error) emit('error', error);
    },
  );

  function togglePlay(): void {
    if (isHostedMatch.value) {
      mediaController.toggle();
    } else if (exclusive) {
      if (!getTrack().src && !getTrack().resolveSource) return;
      if (state.activeId !== instanceId) emit('start');
      mediaController.toggle(instanceId);
    } else if (localPlaying.value) {
      pauseLocal();
    } else {
      void playLocal().catch(handleError);
    }
  }

  function seek(seconds: number): void {
    if (!Number.isFinite(seconds)) return;
    const target = Math.max(0, duration.value > 0 ? Math.min(duration.value, seconds) : seconds);
    if (isHostedMatch.value) mediaController.seek(target);
    else seekLocal(target);
  }

  function seekBy(delta: number): void {
    seek(currentTime.value + delta);
  }

  function handleKeydown(event: KeyboardEvent): void {
    if (event.target !== event.currentTarget) return;
    const key = event.key.toLowerCase();
    if (key === ' ' || (key === 'k' && options.videoSlot)) {
      togglePlay();
    } else if (key === 'arrowleft' || key === 'arrowright') {
      const backwards = key === 'arrowleft';
      seekBy(backwards ? -5 : 5);
      options.showSeekFeedback?.(backwards ? '-5s' : '+5s');
    } else if (key === 'm') {
      toggleMute();
    } else if (key === 'f' && options.toggleFullscreen) {
      options.toggleFullscreen();
    } else return;
    event.preventDefault();
  }

  async function retry(): Promise<void> {
    if (isHostedMatch.value) await mediaController.retry();
    else if (exclusive) await mediaController.play(instanceId);
    else {
      try {
        options.elementRef.value?.load();
        await playLocal();
      } catch {
        handleError();
      }
    }
  }

  function setVolume(value: number): void {
    if (exclusive) mediaController.setVolume(value);
    else if (Number.isFinite(value)) localVolume.value = Math.max(0, Math.min(1, value));
  }

  function toggleMute(): void {
    if (exclusive) mediaController.toggleMute();
    else localMuted.value = !localMuted.value;
  }

  function cycleSpeed(rates: readonly number[] = [1, 1.5, 2]): number {
    if (exclusive) return mediaController.cyclePlaybackRate(rates);
    localRate.value = rates[(rates.indexOf(localRate.value) + 1) % rates.length] ?? 1;
    return localRate.value;
  }

  function handleError(): void {
    localPlaying.value = localLoading.value = localBuffering.value = false;
    const code = options.elementRef.value?.error?.code;
    const message = code ? `Media error (${code})` : 'Playback failed';
    localError.value = message;
    mediaController.reportState(instanceId, {
      playing: false,
      loading: false,
      buffering: false,
      error: message,
    });
    emit('error', message);
  }

  function readPosition(): void {
    const element = options.elementRef.value;
    if (!element) return;
    const position = readMediaPosition(element, localDuration.value);
    localTime.value = position.currentTime;
    localDuration.value = position.duration;
    localBuffered.value = position.buffered;
    mediaController.reportState(instanceId, position);
  }

  onMounted(() => {
    if (props.autoplay && hosted.value && hasSource.value && !isPlaying.value) togglePlay();
  });

  onBeforeUnmount(() => {
    unregister();
    const element = options.elementRef.value;
    if (!element) return;
    element.pause();
    element.removeAttribute('src');
    element.load();
  });

  return {
    effectiveSrc,
    hasSource,
    displayTitle,
    getVideo,
    handleKeydown,
    hosted,
    isHostedMatch,
    isPlaying,
    isLoading,
    isBuffering,
    currentTime,
    duration,
    bufferedRatio,
    progressRatio,
    volume,
    muted,
    playbackRate,
    errorMessage,
    togglePlay,
    seekToRatio: (ratio: number) => {
      if (duration.value > 0) seek(ratio * duration.value);
    },
    seekBy,
    setVolume,
    toggleMute,
    cycleSpeed,
    retry,
    mediaEvents: {
      loadstart: () => {
        localLoading.value = true;
        localError.value = null;
      },
      canplay: () => {
        localLoading.value = localBuffering.value = false;
      },
      waiting: () => {
        localBuffering.value = true;
      },
      playing: () => {
        localPlaying.value = true;
        localLoading.value = localBuffering.value = false;
        mediaController.reportState(instanceId, {
          playing: true,
          loading: false,
          buffering: false,
        });
      },
      play: () => {
        localPlaying.value = true;
        emit('play');
      },
      pause: () => {
        localPlaying.value = false;
        mediaController.reportState(instanceId, { playing: false });
        emit('pause');
      },
      timeupdate: () => {
        readPosition();
        options.onTimeUpdate?.(localTime.value);
      },
      progress: readPosition,
      loadedmetadata: () => {
        applyPreferences();
        readPosition();
        localLoading.value = false;
      },
      ended: () => {
        localPlaying.value = false;
        mediaController.reportState(instanceId, { ended: true });
        emit('ended');
      },
      error: handleError,
    },
  };
}
