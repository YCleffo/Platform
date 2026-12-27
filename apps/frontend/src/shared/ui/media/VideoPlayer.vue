<script setup lang="ts">
import AppRange from '@/shared/ui/fields/AppRange.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import { onBeforeUnmount, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useVideoPresentation } from '@/shared/media/useVideoPresentation';
import { formatClockDuration } from '@/shared/formatting/duration';
import { useControlledMediaElement } from '@/shared/media/useControlledMediaElement';
import type { MediaPlayerProps, MediaPlayerEmit } from '@/shared/media/useControlledMediaElement';

const props = withDefaults(
  defineProps<
    MediaPlayerProps & {
      poster?: string;
      muted?: boolean;
      contained?: boolean;
      showFullscreen?: boolean;
    }
  >(),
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

const emit = defineEmits<MediaPlayerEmit>();

const { t } = useI18n();

const containerRef = ref<HTMLElement | null>(null);
const videoRef = ref<HTMLVideoElement | null>(null);
const videoSlot = ref<HTMLElement | null>(null);
const seekHintText = ref<string | null>(null);
let seekHintTimer: number | null = null;
let lastTapTime = 0;
let lastTapSide: 'left' | 'right' | null = null;

const {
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
  seekToRatio,
  seekBy,
  setVolume,
  toggleMute,
  cycleSpeed,
  retry,
  mediaEvents,
} = useControlledMediaElement({
  props,
  emit,
  elementRef: videoRef,
  videoSlot,
  kind: () => 'video',
  fallbackTitle: () => t('media.video'),
  showSeekFeedback,
  toggleFullscreen: () => void toggleFullscreen(),
});

const {
  canFullscreen,
  canPictureInPicture,
  isFullscreen,
  isPipActive,
  toggleFullscreen,
  togglePip,
} = useVideoPresentation(getVideo, () => containerRef.value);

function showSeekFeedback(label: string): void {
  seekHintText.value = label;
  if (seekHintTimer) window.clearTimeout(seekHintTimer);
  seekHintTimer = window.setTimeout(() => {
    seekHintText.value = null;
  }, 700);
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
          size="var(--icon-control)"
        />
      </button>

      <span class="app-video-player__time">
        {{ formatClockDuration(currentTime) }} / {{ formatClockDuration(duration) }}
      </span>

      <div class="app-video-player__progress-wrap">
        <AppRange
          compact
          class="app-video-player__scrubber"
          :label="t('media.seek')"
          :value-text="formatClockDuration(currentTime)"
          :min="0"
          :max="1"
          :step="0.005"
          :model-value="progressRatio"
          :disabled="!duration"
          :buffered-ratio="bufferedRatio"
          @update:model-value="seekToRatio($event)"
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
          size="var(--icon-control)"
        />
      </button>

      <AppRange
        compact
        class="app-video-player__volume"
        :label="t('media.volume')"
        :multiplier="100"
        suffix="%"
        :min="0"
        :max="1"
        :step="0.05"
        :model-value="muted ? 0 : volume"
        @update:model-value="setVolume($event)"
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
          size="var(--icon-control)"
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
          size="var(--icon-control)"
        />
      </button>
    </div>
  </div>
</template>

<style scoped>
.app-video-player {
  --app-video-block-size: auto;
  --app-video-max-block-size: 460px;
  display: flex;
  flex-direction: column;
  background: var(--media-stage);
  border-radius: var(--radius-card-m);
  overflow: hidden;
  border: var(--control-stroke) solid var(--border);
  max-width: 100%;
  outline: none;
}

.app-video-player:focus-visible {
  outline: var(--focus-outline);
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

.app-video-player__video {
  width: 100%;
  block-size: var(--app-video-block-size);
  max-block-size: var(--app-video-max-block-size);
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

.app-video-player--fullscreen .app-video-player__stage {
  --app-video-max-block-size: calc(100dvh - var(--control-size-l) - var(--space-4));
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
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-xs);
  padding: var(--space-4) var(--space-8);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  cursor: pointer;
  min-height: var(--control-size-s);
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

.app-video-player__scrubber {
  width: 100%;

  cursor: pointer;
  margin: 0;
}

.app-video-player__volume {
  width: var(--space-64);

  cursor: pointer;
}

.app-video-player__speed {
  font-weight: var(--type-h3-weight);
  font-variant-numeric: tabular-nums;
}

@media (max-width: 560px) {
  .app-video-player__volume {
    width: var(--control-size-l);
  }
}
</style>
