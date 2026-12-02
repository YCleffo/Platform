<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { mediaController } from './mediaController';
import type { MediaControllerTrack } from './types';

const audioRef = ref<HTMLAudioElement | null>(null);
let pendingSeekTime: number | null = null;
let currentSrc = '';
let unregisterHost: (() => void) | null = null;

function applyPrefs(el: HTMLAudioElement): void {
  el.volume = mediaController.state.volume;
  el.muted = mediaController.state.muted;
  el.playbackRate = mediaController.state.playbackRate;
}

onMounted(() => {
  unregisterHost = mediaController.registerGlobalAudioHost({
    loadAndPlay: async (track: MediaControllerTrack, startTime = 0, shouldPlay = true) => {
      const el = audioRef.value;
      if (!el) return;
      pendingSeekTime = startTime > 0 ? startTime : null;
      if (currentSrc !== track.src) {
        currentSrc = track.src;
        el.src = track.src;
        el.load();
      }
      applyPrefs(el);
      if (pendingSeekTime !== null && el.readyState >= 1) {
        el.currentTime = pendingSeekTime;
        pendingSeekTime = null;
      }
      if (shouldPlay) {
        await el.play();
      }
    },
    play: async () => {
      const el = audioRef.value;
      if (!el) return;
      applyPrefs(el);
      await el.play();
    },
    pause: () => {
      const el = audioRef.value;
      if (el && !el.paused) {
        el.pause();
      }
    },
    stop: () => {
      const el = audioRef.value;
      pendingSeekTime = null;
      currentSrc = '';
      if (el) {
        el.pause();
        el.removeAttribute('src');
        el.load();
      }
    },
    seek: (seconds: number) => {
      const el = audioRef.value;
      if (!el) return;
      if (el.readyState >= 1) {
        el.currentTime = seconds;
        pendingSeekTime = null;
      } else {
        pendingSeekTime = seconds;
      }
    },
    setVolume: (volume: number) => {
      if (audioRef.value) audioRef.value.volume = volume;
    },
    setMuted: (muted: boolean) => {
      if (audioRef.value) audioRef.value.muted = muted;
    },
    setPlaybackRate: (rate: number) => {
      if (audioRef.value) audioRef.value.playbackRate = rate;
    },
    retry: async () => {
      const el = audioRef.value;
      if (!el) return;
      el.load();
      applyPrefs(el);
      await el.play();
    },
  });
});

onBeforeUnmount(() => {
  unregisterHost?.();
  unregisterHost = null;
  const el = audioRef.value;
  if (el) {
    el.pause();
    el.removeAttribute('src');
    el.load();
  }
});

function handleLoadStart(): void {
  mediaController.reportGlobalHostState({ loading: true, error: null });
}

function handleCanPlay(): void {
  mediaController.reportGlobalHostState({ loading: false, buffering: false });
}

function handleWaiting(): void {
  mediaController.reportGlobalHostState({ buffering: true });
}

function handlePlaying(): void {
  mediaController.reportGlobalHostState({
    playing: true,
    loading: false,
    buffering: false,
    error: null,
  });
}

function handlePlay(): void {
  mediaController.reportGlobalHostState({ playing: true, error: null });
}

function handlePause(): void {
  mediaController.reportGlobalHostState({ playing: false });
}

function handleLoadedMetadata(): void {
  const el = audioRef.value;
  if (!el) return;
  applyPrefs(el);
  if (pendingSeekTime !== null) {
    el.currentTime = pendingSeekTime;
    pendingSeekTime = null;
  }
  const patch: { loading: boolean; duration?: number } = { loading: false };
  if (Number.isFinite(el.duration) && el.duration > 0) {
    patch.duration = el.duration;
  }
  mediaController.reportGlobalHostState(patch);
}

function handleTimeUpdate(): void {
  const el = audioRef.value;
  if (!el) return;
  let buffered = 0;
  if (el.buffered && el.buffered.length > 0 && Number.isFinite(el.duration) && el.duration > 0) {
    buffered = Math.min(1, Math.max(0, el.buffered.end(el.buffered.length - 1) / el.duration));
  }
  mediaController.reportGlobalHostState({
    currentTime: el.currentTime,
    buffered,
  });
}

function handleEnded(): void {
  mediaController.reportGlobalHostState({ ended: true });
}

function handleError(): void {
  const el = audioRef.value;
  const code = el?.error?.code;
  const msg = code ? `Media error (${code})` : 'Failed to play media file';
  mediaController.reportGlobalHostState({
    playing: false,
    loading: false,
    buffering: false,
    error: msg,
  });
}
</script>

<template>
  <audio
    ref="audioRef"
    preload="metadata"
    class="app-global-media-host"
    aria-hidden="true"
    @loadstart="handleLoadStart"
    @canplay="handleCanPlay"
    @waiting="handleWaiting"
    @playing="handlePlaying"
    @play="handlePlay"
    @pause="handlePause"
    @loadedmetadata="handleLoadedMetadata"
    @timeupdate="handleTimeUpdate"
    @ended="handleEnded"
    @error="handleError"
  />
</template>

<style scoped>
.app-global-media-host {
  display: none;
}
</style>
