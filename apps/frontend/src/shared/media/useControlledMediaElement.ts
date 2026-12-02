import { computed, onBeforeUnmount, ref, useId, watch, type Ref } from 'vue';
import { mediaController } from './mediaController';
import type { MediaControllerTrack, MediaSessionPolicy } from './types';

export interface UseControlledMediaOptions {
  elementRef: Ref<HTMLMediaElement | null>;
  getTrack: () => Omit<MediaControllerTrack, 'id'>;
  policy?: MediaSessionPolicy;
  durationHint?: () => number | null | undefined;
  onPlay?: () => void;
  onPause?: () => void;
  onEnded?: () => void;
  onTimeUpdate?: (currentTime: number) => void;
  onError?: (message: string) => void;
}

export function useControlledMediaElement(options: UseControlledMediaOptions) {
  const instanceId = `media_${useId()}`;
  const policy: MediaSessionPolicy = options.policy ?? 'exclusive';

  const isPlaying = ref(false);
  const isLoading = ref(false);
  const isBuffering = ref(false);
  const currentTime = ref(0);
  const duration = ref(options.durationHint?.() ?? 0);
  const bufferedRatio = ref(0);
  const volume = ref(mediaController.state.volume);
  const muted = ref(mediaController.state.muted);
  const playbackRate = ref(mediaController.state.playbackRate);
  const errorMessage = ref<string | null>(null);

  const isHostedMatch = computed(() => {
    if (policy !== 'exclusive' || !mediaController.state.hostedGlobally) return false;
    const track = options.getTrack();
    return Boolean(
      (track.trackKey && mediaController.isTrackMatchingActive(track.trackKey)) ||
        (track.src && mediaController.isTrackMatchingActive(track.src)),
    );
  });

  const isActive = computed(() => mediaController.state.activeId === instanceId || isHostedMatch.value);

  const effectivePlaying = computed(() => (isHostedMatch.value ? mediaController.state.playing : isPlaying.value));
  const effectiveLoading = computed(() => (isHostedMatch.value ? mediaController.state.loading : isLoading.value));
  const effectiveBuffering = computed(() => (isHostedMatch.value ? mediaController.state.buffering : isBuffering.value));
  const effectiveCurrentTime = computed(() => (isHostedMatch.value ? mediaController.state.currentTime : currentTime.value));
  const effectiveDuration = computed(() =>
    isHostedMatch.value && mediaController.state.duration > 0 ? mediaController.state.duration : duration.value,
  );
  const effectiveBufferedRatio = computed(() => (isHostedMatch.value ? mediaController.state.buffered : bufferedRatio.value));
  const effectiveErrorMessage = computed(() => (isHostedMatch.value ? mediaController.state.error : errorMessage.value));

  const progressRatio = computed(() => {
    if (!effectiveDuration.value || effectiveDuration.value <= 0) return 0;
    return Math.min(1, Math.max(0, effectiveCurrentTime.value / effectiveDuration.value));
  });

  const unregister = mediaController.registerInstance({
    id: instanceId,
    policy,
    getTrack: () => ({ id: instanceId, ...options.getTrack() }),
    play: async () => {
      const el = options.elementRef.value;
      if (!el) return;
      errorMessage.value = null;
      el.volume = volume.value;
      el.muted = muted.value;
      el.playbackRate = playbackRate.value;
      await el.play();
    },
    pause: () => {
      const el = options.elementRef.value;
      if (el && !el.paused) {
        el.pause();
      }
      isPlaying.value = false;
    },
    stop: () => {
      const el = options.elementRef.value;
      if (el) {
        el.pause();
        el.currentTime = 0;
      }
      isPlaying.value = false;
      currentTime.value = 0;
    },
    seek: (seconds: number) => {
      const el = options.elementRef.value;
      if (!el) return;
      const target = duration.value > 0 ? Math.min(duration.value, Math.max(0, seconds)) : Math.max(0, seconds);
      el.currentTime = target;
      currentTime.value = target;
    },
    setVolume: (v: number) => {
      volume.value = v;
      if (options.elementRef.value) {
        options.elementRef.value.volume = v;
      }
    },
    setMuted: (m: boolean) => {
      muted.value = m;
      if (options.elementRef.value) {
        options.elementRef.value.muted = m;
      }
    },
    setPlaybackRate: (rate: number) => {
      playbackRate.value = rate;
      if (options.elementRef.value) {
        options.elementRef.value.playbackRate = rate;
      }
    },
    retry: async () => {
      const el = options.elementRef.value;
      if (!el) return;
      errorMessage.value = null;
      el.load();
      el.volume = volume.value;
      el.muted = muted.value;
      el.playbackRate = playbackRate.value;
      await el.play();
    },
  });

  function togglePlay(): void {
    if (isHostedMatch.value && mediaController.state.activeId) {
      mediaController.toggle(mediaController.state.activeId);
      return;
    }
    if (policy === 'exclusive') {
      mediaController.toggle(instanceId);
    } else {
      const el = options.elementRef.value;
      if (!el) return;
      if (isPlaying.value) {
        el.pause();
      } else {
        void el.play();
      }
    }
  }

  function seekToRatio(ratio: number): void {
    const clamped = Math.min(1, Math.max(0, ratio));
    if (isHostedMatch.value) {
      mediaController.seekRatio(clamped);
      return;
    }
    if (!duration.value || duration.value <= 0) return;
    const target = clamped * duration.value;
    if (options.elementRef.value) {
      options.elementRef.value.currentTime = target;
    }
    currentTime.value = target;
    if (policy === 'exclusive' && isActive.value) {
      mediaController.reportState(instanceId, { currentTime: target });
    }
  }

  function seekBy(deltaSeconds: number): void {
    if (isHostedMatch.value) {
      mediaController.seek(mediaController.state.currentTime + deltaSeconds);
      return;
    }
    const target = Math.max(
      0,
      duration.value > 0 ? Math.min(duration.value, currentTime.value + deltaSeconds) : currentTime.value + deltaSeconds,
    );
    if (options.elementRef.value) {
      options.elementRef.value.currentTime = target;
    }
    currentTime.value = target;
    if (policy === 'exclusive' && isActive.value) {
      mediaController.reportState(instanceId, { currentTime: target });
    }
  }

  async function retry(): Promise<void> {
    if (isHostedMatch.value) {
      await mediaController.retry();
      return;
    }
    if (policy === 'exclusive') {
      if (mediaController.state.activeId !== instanceId) {
        await mediaController.play(instanceId);
      } else {
        await mediaController.retry();
      }
      return;
    }
    const el = options.elementRef.value;
    if (!el) return;
    errorMessage.value = null;
    el.load();
    await el.play();
  }

  function setVolume(v: number): void {
    if (policy === 'exclusive') {
      mediaController.setVolume(v);
    } else {
      volume.value = Math.min(1, Math.max(0, v));
      if (options.elementRef.value) options.elementRef.value.volume = volume.value;
    }
  }

  function toggleMute(): void {
    if (policy === 'exclusive') {
      mediaController.toggleMute();
    } else {
      muted.value = !muted.value;
      if (options.elementRef.value) options.elementRef.value.muted = muted.value;
    }
  }

  function cycleSpeed(rates: readonly number[] = [1, 1.5, 2]): number {
    if (policy === 'exclusive') {
      return mediaController.cyclePlaybackRate(rates);
    }
    const idx = rates.indexOf(playbackRate.value);
    const next = rates[(idx + 1) % rates.length] ?? 1;
    playbackRate.value = next;
    if (options.elementRef.value) options.elementRef.value.playbackRate = next;
    return next;
  }

  function handleLoadStart(): void {
    isLoading.value = true;
    errorMessage.value = null;
    mediaController.reportState(instanceId, { loading: true, error: null });
  }

  function handleCanPlay(): void {
    isLoading.value = false;
    isBuffering.value = false;
    mediaController.reportState(instanceId, { loading: false, buffering: false });
  }

  function handleWaiting(): void {
    isBuffering.value = true;
    mediaController.reportState(instanceId, { buffering: true });
  }

  function handlePlaying(): void {
    isPlaying.value = true;
    isLoading.value = false;
    isBuffering.value = false;
    mediaController.reportState(instanceId, {
      playing: true,
      loading: false,
      buffering: false,
    });
  }

  function handlePlay(): void {
    isPlaying.value = true;
    errorMessage.value = null;
    mediaController.reportState(instanceId, { playing: true, error: null });
    options.onPlay?.();
  }

  function handlePause(): void {
    isPlaying.value = false;
    mediaController.reportState(instanceId, { playing: false });
    options.onPause?.();
  }

  function handleTimeUpdate(): void {
    const el = options.elementRef.value;
    if (!el) return;
    currentTime.value = el.currentTime;
    if (el.buffered && el.buffered.length > 0 && duration.value > 0) {
      const end = el.buffered.end(el.buffered.length - 1);
      bufferedRatio.value = Math.min(1, Math.max(0, end / duration.value));
    }
    mediaController.reportState(instanceId, {
      currentTime: el.currentTime,
      buffered: bufferedRatio.value,
    });
    options.onTimeUpdate?.(el.currentTime);
  }

  function handleLoadedMetadata(): void {
    const el = options.elementRef.value;
    if (!el) return;
    el.volume = volume.value;
    el.muted = muted.value;
    el.playbackRate = playbackRate.value;
    if (Number.isFinite(el.duration) && el.duration > 0) {
      duration.value = el.duration;
      mediaController.reportState(instanceId, { duration: el.duration });
    }
    isLoading.value = false;
    mediaController.reportState(instanceId, { loading: false });
  }

  function handleEnded(): void {
    isPlaying.value = false;
    currentTime.value = 0;
    mediaController.reportState(instanceId, { ended: true });
    options.onEnded?.();
  }

  function handleError(): void {
    isPlaying.value = false;
    isLoading.value = false;
    isBuffering.value = false;
    const el = options.elementRef.value;
    const code = el?.error?.code;
    const msg = code ? `Media error (${code})` : 'Failed to play media file';
    errorMessage.value = msg;
    mediaController.reportState(instanceId, {
      playing: false,
      loading: false,
      buffering: false,
      error: msg,
    });
    options.onError?.(msg);
  }

  watch(
    () => options.durationHint?.(),
    (hint) => {
      if (hint && Number.isFinite(hint) && hint > 0 && duration.value <= 0) {
        duration.value = hint;
      }
    },
  );

  onBeforeUnmount(() => {
    unregister();
    const el = options.elementRef.value;
    if (el) {
      el.pause();
      el.removeAttribute('src');
      el.load();
    }
  });

  return {
    instanceId,
    isActive,
    isPlaying: effectivePlaying,
    isLoading: effectiveLoading,
    isBuffering: effectiveBuffering,
    currentTime: effectiveCurrentTime,
    duration: effectiveDuration,
    bufferedRatio: effectiveBufferedRatio,
    progressRatio,
    volume,
    muted,
    playbackRate,
    errorMessage: effectiveErrorMessage,
    togglePlay,
    seekToRatio,
    seekBy,
    setVolume,
    toggleMute,
    cycleSpeed,
    retry,
    mediaEvents: {
      loadstart: handleLoadStart,
      canplay: handleCanPlay,
      waiting: handleWaiting,
      playing: handlePlaying,
      play: handlePlay,
      pause: handlePause,
      timeupdate: handleTimeUpdate,
      loadedmetadata: handleLoadedMetadata,
      ended: handleEnded,
      error: handleError,
    },
  };
}
