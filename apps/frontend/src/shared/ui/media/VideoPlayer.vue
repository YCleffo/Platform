<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaController } from '@/shared/media/mediaController';
import { useVideoPresentation } from '@/shared/media/useVideoPresentation';
import { formatClockDuration } from '@/shared/formatting/duration';
import { useControlledMediaElement } from '@/shared/media/useControlledMediaElement';
import type { MediaSessionPolicy, ResolveMediaSource } from '@/shared/media/types';
import type { MediaAsset } from './types';

const props = withDefaults(
  defineProps<{
    src?: string;
    trackKey?: string;
    resolveSource?: ResolveMediaSource;
    asset?: MediaAsset | null;
    poster?: string;
    title?: string;
    autoplay?: boolean;
    muted?: boolean;
    durationHint?: number;
    policy?: MediaSessionPolicy;
    contained?: boolean;
    showFullscreen?: boolean;
  }>(),
  {
    src: undefined,
    asset: null,
    poster: undefined,
    title: undefined,
    autoplay: false,
    muted: false,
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

const containerRef = ref<HTMLElement | null>(null);
const videoRef = ref<HTMLVideoElement | null>(null);
const videoSlot = ref<HTMLElement | null>(null);
const seekHintText = ref<string | null>(null);
let seekHintTimer: number | null = null;
let lastTapTime = 0;
let lastTapSide: 'left' | 'right' | null = null;

const effectiveSrc = computed(() => props.src || props.asset?.playbackUrl || '');
const displayTitle = computed(() => props.title || props.asset?.originalName || t('media.video'));

const hasSource = computed(() => Boolean(effectiveSrc.value || props.resolveSource));

const {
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
  seekToRatio,
  seekBy,
  setVolume,
  toggleMute,
  cycleSpeed,
  retry,
  mediaEvents,
} = useControlledMediaElement({
  elementRef: videoRef,
  videoSlot,
  policy: props.policy,
  durationHint: () => props.durationHint ?? props.asset?.durationSeconds ?? null,
  getTrack: () => ({
    kind: 'video',
    trackKey: props.trackKey ?? (props.asset?.id ? 'asset:' + props.asset.id : undefined),
    resolveSource: props.resolveSource,
    src: effectiveSrc.value,
    title: displayTitle.value,
    artwork: props.poster,
    durationHint: props.durationHint ?? props.asset?.durationSeconds ?? undefined,
    asset: props.asset,
  }),
  beforePlay: () => emit('start'),
  onPlay: () => emit('play'),
  onPause: () => emit('pause'),
  onEnded: () => emit('ended'),
  onError: (msg) => emit('error', msg),
});

const {
  canFullscreen,
  canPictureInPicture,
  isFullscreen,
  isPipActive,
  toggleFullscreen,
  togglePip,
} = useVideoPresentation(
  () =>
    isHostedMatch.value && mediaController.inlineVideoTarget.value === videoSlot.value
      ? mediaController.activeVideo.value
      : videoRef.value,
  () => containerRef.value,
);

function showSeekFeedback(label: string): void {
  seekHintText.value = label;
  if (seekHintTimer) window.clearTimeout(seekHintTimer);
  seekHintTimer = window.setTimeout(() => {
    seekHintText.value = null;
  }, 700);
}

function handleSeekInput(event: Event): void {
  const val = Number((event.target as HTMLInputElement).value);
  if (Number.isFinite(val)) {
    seekToRatio(val);
  }
}

function handleVolumeInput(event: Event): void {
  const val = Number((event.target as HTMLInputElement).value);
  if (Number.isFinite(val)) {
    setVolume(val);
  }
}

function handleVideoTap(event: MouseEvent): void {
  const now = Date.now();
  const rect = (event.currentTarget as HTMLElement).getBoundingClientRect();
  const side: 'left' | 'right' = event.clientX - rect.left < rect.width / 2 ? 'left' : 'right';

  if (now - lastTapTime < 280 && lastTapSide === side) {
    const delta = side === 'left' ? -10 : 10;
    seekBy(delta);
    showSeekFeedback(delta < 0 ? '-10s' : '+10s');
    lastTapTime = 0;
    lastTapSide = null;
    return;
  }

  lastTapTime = now;
  lastTapSide = side;
  togglePlay();
}

function handleKeydown(event: KeyboardEvent): void {
  if (event.target !== event.currentTarget) return;
  switch (event.key.toLowerCase()) {
    case ' ':
    case 'k':
      event.preventDefault();
      togglePlay();
      break;
    case 'arrowleft':
      event.preventDefault();
      seekBy(-5);
      showSeekFeedback('-5s');
      break;
    case 'arrowright':
      event.preventDefault();
      seekBy(5);
      showSeekFeedback('+5s');
      break;
    case 'm':
      event.preventDefault();
      toggleMute();
      break;
    case 'f':
      event.preventDefault();
      void toggleFullscreen();
      break;
  }
}

onMounted(() => {
  if (props.autoplay && hosted.value && hasSource.value && !isPlaying.value) togglePlay();
});

onBeforeUnmount(() => {
  if (seekHintTimer) window.clearTimeout(seekHintTimer);
});
</script>

<template>
  <div
    ref="containerRef"
    class="app-video-player"
    :class="{
      'app-video-player--fullscreen': isFullscreen,
      'app-video-player--contained': contained,
    }"
    tabindex="0"
    :aria-label="displayTitle"
    @keydown="handleKeydown"
  >
    <div
      ref="videoSlot"
      class="app-video-player__stage"
      @click="handleVideoTap"
    >
      <img
        v-if="hosted && !isHostedMatch && poster"
        :src="poster"
        alt=""
        class="app-video-player__video"
      />
      <video
        v-if="effectiveSrc && !hosted"
        ref="videoRef"
        :src="effectiveSrc"
        :poster="poster"
        :autoplay="autoplay"
        :muted="muted"
        playsinline
        preload="none"
        class="app-video-player__video"
        v-on="mediaEvents"
      />

      <div
        v-if="!hasSource || errorMessage"
        class="app-video-player__state"
        role="alert"
      >
        <span>{{ errorMessage ? t('media.playbackError') : t('media.unavailable') }}</span>
        <button
          v-if="errorMessage && hasSource"
          type="button"
          class="app-video-player__btn"
          @click.stop="void retry()"
        >
          {{ t('common.retry') }}
        </button>
      </div>

      <div
        v-else-if="isLoading || isBuffering"
        class="app-video-player__state"
        aria-live="polite"
      >
        <span>{{ isBuffering ? t('media.buffering') : t('media.loading') }}</span>
      </div>

      <div
        v-if="seekHintText"
        class="app-video-player__seek-badge"
      >
        {{ seekHintText }}
      </div>
    </div>

    <div class="app-video-player__controls">
      <button
        v-tooltip="true"
        type="button"
        class="app-video-player__btn"
        :aria-label="isPlaying ? t('media.pause') : t('media.play')"
        :disabled="!hasSource || Boolean(errorMessage)"
        @click="togglePlay"
      >
        <AppIcon
          :name="isPlaying ? 'pause' : 'play'"
          :size="18"
        />
      </button>

      <span class="app-video-player__time">
        {{ formatClockDuration(currentTime) }} / {{ formatClockDuration(duration) }}
      </span>

      <div class="app-video-player__progress-wrap">
        <div
          class="app-video-player__buffered"
          :style="{ width: `${Math.round(bufferedRatio * 100)}%` }"
        />
        <input
          type="range"
          min="0"
          max="1"
          step="0.005"
          :value="progressRatio"
          class="app-video-player__scrubber"
          :aria-label="t('media.duration')"
          :disabled="!duration"
          @input="handleSeekInput"
        />
      </div>

      <button
        v-tooltip="true"
        type="button"
        class="app-video-player__btn"
        :aria-label="muted ? t('media.unmute') : t('media.mute')"
        @click="toggleMute"
      >
        <AppIcon
          :name="muted || volume === 0 ? 'volume-off' : 'volume'"
          :size="18"
        />
      </button>

      <input
        type="range"
        min="0"
        max="1"
        step="0.05"
        :value="muted ? 0 : volume"
        class="app-video-player__volume"
        :aria-label="t('media.volume')"
        @input="handleVolumeInput"
      />

      <button
        v-tooltip="true"
        type="button"
        class="app-video-player__btn app-video-player__speed"
        :aria-label="`${t('media.speed')}: ${playbackRate}x`"
        @click="cycleSpeed([0.5, 1, 1.25, 1.5, 2])"
      >
        {{ playbackRate }}x
      </button>

      <button
        v-tooltip="true"
        v-if="canPictureInPicture"
        type="button"
        class="app-video-player__btn"
        :aria-label="t('media.pictureInPicture')"
        :aria-pressed="isPipActive"
        @click="togglePip"
      >
        <AppIcon
          name="picture-in-picture"
          :size="18"
        />
      </button>

      <button
        v-tooltip="true"
        v-if="canFullscreen && showFullscreen"
        type="button"
        class="app-video-player__btn"
        :aria-label="isFullscreen ? t('media.exitFullscreen') : t('media.fullscreen')"
        @click="toggleFullscreen"
      >
        <AppIcon
          :name="isFullscreen ? 'exit-fullscreen' : 'fullscreen'"
          :size="18"
        />
      </button>
    </div>
  </div>
</template>

<style scoped>
.app-video-player {
  display: flex;
  flex-direction: column;
  background: var(--media-stage);
  border-radius: var(--radius-card-m);
  overflow: hidden;
  border: 1px solid var(--border);
  max-width: 100%;
  outline: none;
}

.app-video-player:focus-visible {
  outline: 2px solid var(--focus-border);
}

.app-video-player--fullscreen {
  border-radius: 0;
  width: 100%;
  height: 100%;
}

.app-video-player__stage {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 180px;
  cursor: pointer;
  background: var(--media-stage);
}

.app-video-player__video,
.app-video-player__stage :deep(.app-global-media-video) {
  width: 100%;
  block-size: var(--app-video-block-size, auto);
  max-block-size: var(--app-video-max-block-size, 460px);
  object-fit: contain;
  display: block;
}

.app-video-player--contained {
  --app-video-block-size: 100%;
  --app-video-max-block-size: 100%;
  block-size: 100%;
  min-block-size: 0;
}

.app-video-player--contained .app-video-player__stage {
  flex: 1;
  min-block-size: 0;
  overflow: clip;
}

.app-video-player--contained .app-video-player__controls {
  flex: none;
}

.app-video-player--fullscreen .app-video-player__video,
.app-video-player--fullscreen .app-video-player__stage :deep(.app-global-media-video) {
  max-height: calc(100vh - 52px);
  max-height: calc(100dvh - 52px);
}

.app-video-player__state {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  background: var(--media-control-scrim);
  color: var(--media-control-text);
  padding: var(--space-16);
  text-align: center;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
}

.app-video-player__seek-badge {
  position: absolute;
  top: 50%;
  left: 50%;
  transform: translate(-50%, -50%);
  padding: var(--space-6) var(--space-12);
  border-radius: var(--radius-badge-pill);
  background: var(--media-control-scrim);
  color: var(--media-control-text);
  font-size: var(--type-body-large-emphasis-size);
  line-height: var(--type-body-large-emphasis-line);
  font-weight: var(--type-body-large-emphasis-weight);
  pointer-events: none;
}

.app-video-player__controls {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-8) var(--space-10);
  background: var(--surface);
  color: var(--text-1);
  flex-wrap: wrap;
}

.app-video-player__btn {
  background: var(--surface-2);
  color: var(--text-1);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-xs);
  padding: var(--space-4) var(--space-8);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  cursor: pointer;
  min-height: 28px;
}

.app-video-player__btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.app-video-player__time {
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  font-variant-numeric: tabular-nums;
  color: var(--text-2);
  white-space: nowrap;
}

.app-video-player__progress-wrap {
  position: relative;
  flex: 1;
  min-width: 90px;
  display: flex;
  align-items: center;
}

.app-video-player__buffered {
  position: absolute;
  left: 0;
  height: 4px;
  background: var(--media-buffer-track);
  border-radius: var(--radius-detail-s);
  pointer-events: none;
}

.app-video-player__scrubber {
  width: 100%;
  accent-color: var(--accent);
  cursor: pointer;
  margin: 0;
}

.app-video-player__volume {
  width: 64px;
  accent-color: var(--accent);
  cursor: pointer;
}

.app-video-player__speed {
  font-weight: var(--type-h3-weight);
  font-variant-numeric: tabular-nums;
}

@media (max-width: 560px) {
  .app-video-player__volume {
    width: 52px;
  }
}
</style>
