<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaController } from '@/shared/media/mediaController';
import { useVideoPresentation } from '@/shared/media/useVideoPresentation';
import { useControlledMediaElement } from '@/shared/media/useControlledMediaElement';
import type { MediaSessionPolicy, ResolveMediaSource } from '@/shared/media/types';
import type { MediaAsset } from './types';

const props = withDefaults(
  defineProps<{
    src?: string;
    trackKey?: string;
    resolveSource?: ResolveMediaSource;
    title?: string;
    asset?: MediaAsset | null;
    size?: number;
    autoplay?: boolean;
    muted?: boolean;
    durationHint?: number;
    policy?: MediaSessionPolicy;
    showFullscreen?: boolean;
  }>(),
  {
    src: undefined,
    asset: null,
    size: 240,
    autoplay: false,
    muted: true,
    policy: 'exclusive',
    showFullscreen: true,
  },
);

const emit = defineEmits<{
  (e: 'start'): void;
  (e: 'play'): void;
  (e: 'pause'): void;
  (e: 'ended'): void;
  (e: 'error', message: string): void;
}>();

const { t } = useI18n();

const videoRef = ref<HTMLVideoElement | null>(null);
const videoSlot = ref<HTMLElement | null>(null);

const effectiveSrc = computed(() => props.src || props.asset?.playbackUrl || '');

const hasSource = computed(() => Boolean(effectiveSrc.value || props.resolveSource));

const {
  hosted,
  isHostedMatch,
  isPlaying,
  isLoading,
  isBuffering,
  retry,
  currentTime,
  duration,
  playbackRate,
  errorMessage,
  togglePlay: controlledTogglePlay,
  cycleSpeed: controlledCycleSpeed,
  mediaEvents,
} = useControlledMediaElement({
  elementRef: videoRef,
  videoSlot,
  policy: props.policy,
  durationHint: () => props.durationHint ?? props.asset?.durationSeconds ?? null,
  getTrack: () => ({
    kind: 'video_note',
    trackKey: props.trackKey ?? (props.asset?.id ? 'asset:' + props.asset.id : undefined),
    resolveSource: props.resolveSource,
    src: effectiveSrc.value,
    title: props.title || props.asset?.originalName || t('media.videoNote'),
    durationHint: props.durationHint ?? props.asset?.durationSeconds ?? undefined,
    asset: props.asset,
  }),
  beforePlay: () => emit('start'),
  onPlay: () => emit('play'),
  onPause: () => emit('pause'),
  onEnded: () => emit('ended'),
  onError: (msg) => emit('error', msg),
});

function cycleSpeed(e: MouseEvent): void {
  e.stopPropagation();
  controlledCycleSpeed([1, 1.5, 2]);
}

// SVG Circular Progress calculation
const radius = computed(() => props.size / 2 - 4);
const circumference = computed(() => 2 * Math.PI * radius.value);
const strokeDashoffset = computed(() => {
  if (!duration.value || duration.value <= 0) return circumference.value;
  const ratio = Math.min(1, Math.max(0, currentTime.value / duration.value));
  return circumference.value * (1 - ratio);
});

const { canFullscreen, canPictureInPicture, toggleFullscreen, togglePip } = useVideoPresentation(
  () =>
    isHostedMatch.value && mediaController.inlineVideoTarget.value === videoSlot.value
      ? mediaController.activeVideo.value
      : videoRef.value,
  () => videoSlot.value,
);

onMounted(() => {
  if (props.autoplay && hosted.value && hasSource.value && !isPlaying.value) controlledTogglePlay();
});
</script>

<template>
  <div
    class="app-video-note-player"
    :style="{ width: `min(100%, ${size}px)` }"
  >
    <!-- SVG Circular Progress Ring -->
    <svg
      class="app-video-note-player__ring"
      :viewBox="`0 0 ${size} ${size}`"
    >
      <circle
        class="app-video-note-player__ring-bg"
        :cx="size / 2"
        :cy="size / 2"
        :r="radius"
        stroke-width="3"
      />
      <circle
        class="app-video-note-player__ring-progress"
        :cx="size / 2"
        :cy="size / 2"
        :r="radius"
        stroke-width="3"
        :stroke-dasharray="circumference"
        :stroke-dashoffset="strokeDashoffset"
      />
    </svg>

    <!-- Circular Cropped Video -->
    <div
      ref="videoSlot"
      class="app-video-note-player__media"
    >
      <video
        v-if="effectiveSrc && !hosted"
        ref="videoRef"
        :src="effectiveSrc"
        playsinline
        :muted="muted"
        :autoplay="autoplay"
        preload="none"
        class="app-video-note-player__video"
        v-on="mediaEvents"
      />
    </div>

    <button
      v-tooltip="true"
      type="button"
      class="app-video-note-player__overlay"
      :aria-label="
        errorMessage ? t('common.retry') : isPlaying ? t('media.pause') : t('media.play')
      "
      :disabled="!hasSource"
      @click="errorMessage ? void retry() : controlledTogglePlay()"
    >
      <span v-if="errorMessage">{{ t('common.retry') }}</span>
      <span v-else-if="isBuffering || isLoading">
        {{ t(isBuffering ? 'media.buffering' : 'media.loading') }}
      </span>
      <span
        v-else-if="!isPlaying"
        class="app-video-note-player__play-badge"
        aria-hidden="true"
      >
        <AppIcon
          name="play"
          size="var(--icon-l)"
        />
      </span>
    </button>
    <div
      v-if="isPlaying"
      class="app-video-note-player__actions"
    >
      <button
        v-tooltip="true"
        type="button"
        class="app-video-note-player__speed"
        @click="cycleSpeed"
        :aria-label="t('media.speed')"
      >
        {{ playbackRate }}x
      </button>
      <button
        v-tooltip="true"
        v-if="canPictureInPicture"
        type="button"
        class="app-video-note-player__speed"
        :aria-label="t('media.pictureInPicture')"
        @click="togglePip"
      >
        <AppIcon
          name="picture-in-picture"
          size="var(--icon-control)"
        />
      </button>
      <button
        v-tooltip="true"
        v-if="canFullscreen && showFullscreen"
        type="button"
        class="app-video-note-player__speed"
        :aria-label="t('media.fullscreen')"
        @click="toggleFullscreen"
      >
        <AppIcon
          name="fullscreen"
          size="var(--icon-control)"
        />
      </button>
    </div>
  </div>
</template>

<style scoped>
.app-video-note-player {
  position: relative;
  aspect-ratio: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-circle);
  cursor: pointer;
  user-select: none;
  background-color: var(--card);
  box-shadow: var(--shadow-soft);
  transition:
    transform var(--motion-control-duration) var(--motion-linear),
    var(--theme-transition);
}

.app-video-note-player:hover {
  transform: scale(1.02);
}

.app-video-note-player:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--space-4);
}

.app-video-note-player__ring {
  position: absolute;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  transform: rotate(-90deg);
  pointer-events: none;
  z-index: 2;
}

.app-video-note-player__ring-bg {
  fill: none;
  stroke: var(--border-strong);
}

.app-video-note-player__ring-progress {
  fill: none;
  stroke: var(--accent);
  stroke-linecap: round;
  transition:
    stroke-dashoffset var(--motion-fast-duration) var(--motion-linear),
    stroke var(--motion-color-duration) var(--motion-ease),
    var(--theme-transition);
}

.app-video-note-player__media {
  width: calc(100% - var(--space-10));
  height: calc(100% - var(--space-10));
  border-radius: var(--radius-circle);
  overflow: hidden;
  display: flex;
  align-items: center;
  justify-content: center;
  background: var(--media-stage);
}

.app-video-note-player__video,
.app-video-note-player__media :deep(.app-global-media-video) {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.app-video-note-player__overlay {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-circle);
  z-index: 3;
  background: transparent;
  color: var(--media-control-text);
  border: none;
  border-radius: var(--radius-circle);
  cursor: pointer;
}

.app-video-note-player__media:fullscreen {
  border-radius: 0;
  width: 100%;
  height: 100%;
}

.app-video-note-player__media:fullscreen :deep(video) {
  object-fit: contain;
}

.app-video-note-player__play-badge {
  display: flex;
  align-items: center;
  justify-content: center;
  width: var(--control-size-l);
  height: var(--control-size-l);
  border-radius: var(--radius-circle);
  background: var(--media-control-scrim);
  color: var(--media-control-text);
  border: var(--control-stroke) solid var(--media-control-border);
}

.app-video-note-player__actions {
  position: absolute;
  bottom: 8%;
  display: flex;
  gap: var(--space-4);
  z-index: 4;
}

.app-video-note-player__speed {
  border: none;
  border-radius: var(--radius-card-s);
  padding: var(--space-2) var(--space-6);
  background: var(--media-control-scrim);
  color: var(--media-control-text);
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  cursor: pointer;
  transition:
    var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-linear);
}

.app-video-note-player__speed:hover {
  background: var(--media-control-scrim-strong);
  transform: scale(1.08);
}
</style>
