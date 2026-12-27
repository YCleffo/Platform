<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch, type Component } from 'vue';
import { useI18n } from 'vue-i18n';
import { useToast } from '@/shared/composables/useToast';
import { closeFileViewer, fileViewerSession } from './fileViewer';
import { readMediaPosition } from './mediaElement';
import { mediaController } from './mediaController';
import { isVideoKind } from './types';

const { t } = useI18n();
const toast = useToast();
const previewDialog = shallowRef<Component>();
watch(
  fileViewerSession,
  async (session) => {
    if (!session || previewDialog.value) return;
    try {
      previewDialog.value = (await import('@/shared/ui/media/MediaPreviewDialog.vue')).default;
    } catch {
      if (fileViewerSession.value !== session) return;
      closeFileViewer();
      toast.error(t('media.unavailable'));
    }
  },
  { immediate: true },
);

const audio = ref<HTMLAudioElement | null>(null);
const video = ref<HTMLVideoElement | null>(null);
const videoTarget = mediaController.videoTarget;
const artwork = computed(() => mediaController.state.activeTrack?.artwork);
let active: HTMLMediaElement | null = null;
let pendingSeek: number | null = null;
let unregister: (() => void) | undefined;

function seek(seconds: number): void {
  if (active && active.readyState >= HTMLMediaElement.HAVE_METADATA) {
    active.currentTime = Number.isFinite(active.duration)
      ? Math.min(seconds, active.duration)
      : seconds;
    pendingSeek = null;
  } else {
    pendingSeek = seconds;
  }
}

function stop(): void {
  const previous = active;
  active = null;
  pendingSeek = null;
  if (!previous) return;
  if (document.pictureInPictureElement === previous)
    void document.exitPictureInPicture().catch(() => undefined);
  if (document.fullscreenElement?.contains(previous))
    void document.exitFullscreen().catch(() => undefined);
  previous.pause();
  previous.removeAttribute('src');
  previous.load();
}

onMounted(() => {
  const audioElement = audio.value!;
  const videoElement = video.value!;
  unregister = mediaController.registerHost({
    video: videoElement,
    load(track, url, startTime) {
      const element = isVideoKind(track.kind) ? videoElement : audioElement;
      if (active && active !== element) stop();
      active = element;
      pendingSeek = startTime;
      element.src = url;
      // load() also restarts a failed request for an unchanged URL.
      element.load();
    },
    play: async () => {
      if (active) await active.play();
    },
    pause: () => active?.pause(),
    stop,
    seek,
    setVolume: (volume) => {
      audioElement.volume = videoElement.volume = volume;
    },
    setMuted: (muted) => {
      audioElement.muted = videoElement.muted = muted;
    },
    setPlaybackRate: (rate) => {
      // The media load algorithm resets playbackRate to defaultPlaybackRate.
      for (const element of [audioElement, videoElement]) {
        element.defaultPlaybackRate = rate;
        element.playbackRate = rate;
      }
    },
  });
});

onBeforeUnmount(() => {
  unregister?.();
  stop();
});

function position(element: HTMLMediaElement): void {
  const position = readMediaPosition(element, mediaController.state.duration);
  mediaController.reportGlobalHostState({
    ...position,
    currentTime: pendingSeek ?? position.currentTime,
  });
}

function mediaEvent(event: Event): void {
  const element = active;
  if (!element || event.currentTarget !== element) return;

  switch (event.type) {
    case 'loadedmetadata':
      if (element.readyState < HTMLMediaElement.HAVE_METADATA) return;
      if (pendingSeek !== null) seek(pendingSeek);
      position(element);
      break;
    case 'durationchange':
    case 'timeupdate':
    case 'progress':
      if (element.readyState >= HTMLMediaElement.HAVE_METADATA) position(element);
      break;
    case 'waiting':
    case 'stalled':
      if (!element.paused && element.readyState < HTMLMediaElement.HAVE_FUTURE_DATA) {
        mediaController.reportGlobalHostState({ buffering: true });
      }
      break;
    case 'canplay':
      if (element.readyState >= HTMLMediaElement.HAVE_FUTURE_DATA) {
        mediaController.reportGlobalHostState({ buffering: false });
      }
      break;
    case 'playing':
      if (!element.paused && element.readyState >= HTMLMediaElement.HAVE_FUTURE_DATA) {
        mediaController.reportGlobalHostState({
          playing: true,
          loading: false,
          buffering: false,
          error: null,
        });
      }
      break;
    case 'pause':
      if (element.paused && element.readyState >= HTMLMediaElement.HAVE_METADATA) {
        mediaController.reportGlobalHostState({ playing: false, buffering: false });
      }
      break;
    case 'ended':
      if (element.ended) mediaController.reportGlobalHostState({ ended: true });
      break;
    case 'error':
      if (element.error) mediaController.recover(new Error(`Media error (${element.error.code})`));
      break;
  }
}

const listeners = Object.fromEntries(
  [
    'loadedmetadata',
    'durationchange',
    'progress',
    'timeupdate',
    'waiting',
    'stalled',
    'canplay',
    'playing',
    'pause',
    'ended',
    'error',
  ].map((name) => [name, mediaEvent]),
);
</script>

<template>
  <component
    :is="previewDialog"
    v-if="previewDialog"
  />
  <audio
    ref="audio"
    preload="none"
    hidden
    v-on="listeners"
  />
  <Teleport
    :to="videoTarget ?? 'body'"
    :disabled="!videoTarget"
  >
    <video
      ref="video"
      class="app-global-media-video"
      :hidden="!videoTarget"
      :poster="artwork"
      playsinline
      preload="none"
      v-on="listeners"
    />
  </Teleport>
</template>

<style>
.app-global-media-video {
  width: 100%;
  block-size: var(--app-video-block-size, 100%);
  max-block-size: var(--app-video-max-block-size, 100%);
  display: block;
  object-fit: var(--app-video-fit, contain);
}

.app-global-media-video[hidden] {
  display: none;
}
</style>
