<script setup lang="ts">
import AppRange from '@/shared/ui/fields/AppRange.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatClockDuration } from '@/shared/formatting/duration';
import {
  canDownloadViewerFile,
  useViewerDownload,
  type ViewerFile,
} from '@/shared/media/fileViewer';
import { useControlledMediaElement } from '@/shared/media/useControlledMediaElement';
import type { MediaPlayerProps, MediaPlayerEmit } from '@/shared/media/useControlledMediaElement';
import AudioWaveform from './AudioWaveform.vue';

const props = withDefaults(
  defineProps<
    MediaPlayerProps & {
      resolveWaveform?: (signal: AbortSignal) => Promise<number[]>;
      waveformBars?: number[];
      waveformOnMount?: boolean;
      showDownload?: boolean;
      downloadFile?: ViewerFile['download'];
      showVolume?: boolean;
      compact?: boolean;
    }
  >(),
  {
    src: undefined,
    resolveWaveform: undefined,
    asset: null,
    waveformBars: undefined,
    waveformOnMount: false,
    autoplay: false,
    showDownload: false,
    showVolume: true,
    compact: false,
    durationHint: undefined,
    title: undefined,
    policy: 'exclusive',
  },
);

const emit = defineEmits<MediaPlayerEmit & { (e: 'timeupdate', currentTime: number): void }>();

const { t } = useI18n();

const audioRef = ref<HTMLAudioElement | null>(null);
const waveformData = ref<number[] | null>(null);
const waveformKey = ref('');
const waveformLoadingKey = ref('');
let waveformRequest: AbortController | null = null;

const displayBars = computed(() => {
  if (props.waveformBars && props.waveformBars.length > 0) return props.waveformBars;
  return waveformData.value && waveformData.value.length > 0 ? waveformData.value : undefined;
});

function loadWaveform(): void {
  const key = props.trackKey ?? props.asset?.id ?? '';
  if (
    props.waveformBars?.length ||
    !props.resolveWaveform ||
    waveformKey.value === key ||
    waveformLoadingKey.value === key
  )
    return;
  waveformLoadingKey.value = key;
  waveformRequest?.abort();
  const request = new AbortController();
  waveformRequest = request;
  void props
    .resolveWaveform(request.signal)
    .then((peaks) => {
      if (request.signal.aborted || peaks.length === 0) return;
      waveformData.value = peaks;
      waveformKey.value = key;
    })
    .catch(() => undefined)
    .finally(() => {
      if (waveformLoadingKey.value === key) waveformLoadingKey.value = '';
    });
}

watch(
  [() => props.resolveWaveform, () => props.waveformBars, () => props.trackKey],
  () => {
    waveformRequest?.abort();
    waveformData.value = null;
    waveformKey.value = '';
    waveformLoadingKey.value = '';
    if (props.waveformOnMount) loadWaveform();
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  waveformRequest?.abort();
});

const {
  effectiveSrc,
  hasSource,
  handleKeydown,
  hosted,
  isHostedMatch,
  isPlaying,
  isLoading,
  isBuffering,
  currentTime,
  duration,
  progressRatio,
  volume,
  muted,
  playbackRate,
  errorMessage,
  togglePlay,
  seekToRatio,
  setVolume,
  toggleMute,
  cycleSpeed,
  retry,
  mediaEvents,
} = useControlledMediaElement({
  props,
  emit,
  elementRef: audioRef,
  kind: () => (props.compact ? 'voice' : 'audio'),
  fallbackTitle: () => t(props.compact ? 'media.voiceMessage' : 'media.audio'),
  onTimeUpdate: (time) => emit('timeupdate', time),
});

const file = computed<ViewerFile>(() => ({
  id: props.asset?.id || effectiveSrc.value,
  trackKey: props.trackKey,
  name: props.title || props.asset?.originalName || t('media.audio'),
  src: effectiveSrc.value,
  resolveSource: props.resolveSource,
  downloadable: props.showDownload,
  download: props.downloadFile,
}));
const { downloading: downloadBusy, downloadError, download } = useViewerDownload(() => file.value);

const canPause = computed(() => isPlaying.value || (isHostedMatch.value && isLoading.value));
</script>

<template>
  <div
    class="app-audio-player"
    :class="{
      'app-audio-player--compact': compact,
      'app-audio-player--error': Boolean(errorMessage),
    }"
    tabindex="0"
    @keydown="handleKeydown"
  >
    <audio
      v-if="effectiveSrc && !hosted"
      ref="audioRef"
      :src="effectiveSrc"
      :autoplay="autoplay"
      preload="none"
      v-on="mediaEvents"
    />

    <button
      v-tooltip="true"
      type="button"
      class="app-audio-player__play-btn"
      :aria-label="t(canPause ? 'media.pause' : 'media.play')"
      :disabled="!hasSource || Boolean(errorMessage)"
      @click="togglePlay"
    >
      <AppIcon
        :name="canPause ? 'pause' : 'play'"
        size="var(--icon-control)"
      />
    </button>

    <div class="app-audio-player__content">
      <AudioWaveform
        :progress="progressRatio"
        :bars="displayBars"
        :label="t('media.waveform')"
        :interactive="duration > 0"
        @seek="seekToRatio"
      />
      <div class="app-audio-player__meta">
        <span class="app-audio-player__time">
          <template v-if="errorMessage">
            {{ t('media.playbackError') }}
            <button
              type="button"
              class="app-audio-player__speed-btn"
              @click="void retry()"
            >
              {{ t('common.retry') }}
            </button>
          </template>
          <template v-else-if="isBuffering">
            {{ t('media.buffering') }}
          </template>
          <template v-else-if="isLoading && duration === 0">
            {{ t('media.loading') }}
          </template>
          <template v-else>
            {{ formatClockDuration(currentTime) }} / {{ formatClockDuration(duration) }}
          </template>
        </span>
        <div class="app-audio-player__actions">
          <button
            v-tooltip="true"
            v-if="showVolume"
            type="button"
            class="app-audio-player__mute-btn"
            :aria-label="muted ? t('media.unmute') : t('media.mute')"
            @click="toggleMute"
          >
            <AppIcon
              :name="muted ? 'volume-off' : 'volume'"
              size="var(--icon-control)"
            />
          </button>
          <AppRange
            compact
            v-if="showVolume"
            class="app-audio-player__volume"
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
            class="app-audio-player__speed-btn"
            :aria-label="`${t('media.speed')}: ${playbackRate}x`"
            @click="cycleSpeed()"
          >
            {{ playbackRate }}x
          </button>
        </div>
      </div>
    </div>

    <button
      v-tooltip="true"
      v-if="canDownloadViewerFile(file)"
      type="button"
      class="app-audio-player__download-btn"
      :aria-label="t('media.download')"
      :disabled="downloadBusy"
      :aria-busy="downloadBusy || undefined"
      @click="void download()"
    >
      <AppIcon
        :name="downloadBusy ? 'spinner' : 'download'"
        size="var(--icon-control)"
      />
    </button>
    <span
      v-if="downloadError"
      role="alert"
    >
      {{ t('media.unavailable') }}
    </span>
  </div>
</template>

<style scoped>
.app-audio-player {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-10);
  background-color: var(--card);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-card-m);
  padding: var(--space-8) var(--space-12);
  inline-size: calc(9 * var(--control-size-l));
  min-inline-size: 0;
  max-inline-size: 100%;
  box-sizing: border-box;
  color: var(--text-1);
  box-shadow: var(--shadow-soft);
  outline: none;
}

.app-audio-player:focus-visible {
  box-shadow: 0 0 0 var(--control-stroke-strong) var(--accent);
}

.app-audio-player--error {
  border-color: var(--danger);
}

.app-audio-player__play-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  width: max(var(--action-touch-min), var(--control-size-m));
  height: max(var(--action-touch-min), var(--control-size-m));
  border-radius: var(--radius-circle);
  border: none;
  background-color: var(--accent);
  color: var(--on-accent);
  cursor: pointer;
  flex-shrink: 0;
  transition:
    var(--theme-transition),
    transform var(--motion-fast-duration) var(--motion-ease),
    opacity var(--motion-fast-duration) var(--motion-ease);
}

.app-audio-player__play-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.app-audio-player__play-btn:hover:not(:disabled) {
  opacity: 0.9;
  transform: scale(1.05);
}

.app-audio-player__content {
  display: flex;
  flex-direction: column;
  flex: 1 1 calc(2 * var(--control-size-m));
  min-width: 0;
  gap: var(--space-4);
}

.app-audio-player__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-6);
}

.app-audio-player__actions {
  display: flex;
  flex-wrap: wrap;
  max-inline-size: 100%;
  align-items: center;
  gap: var(--space-4);
}

.app-audio-player__volume {
  width: clamp(var(--control-size-m), 12vw, calc(1.5 * var(--control-size-l)));
}

.app-audio-player__time {
  overflow-wrap: anywhere;
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}

.app-audio-player__mute-btn,
.app-audio-player__speed-btn {
  background: var(--surface-2);
  border: none;
  border-radius: var(--radius-card-s);
  padding: var(--space-2) var(--space-6);
  font-size: var(--type-button-s-size);
  line-height: var(--type-button-s-line);
  font-weight: var(--type-button-s-weight);
  color: var(--text-2);
  cursor: pointer;
  transition: var(--theme-transition);
}

.app-audio-player__speed-btn:hover {
  color: var(--text-1);
  background: var(--surface-hover);
}

.app-audio-player__download-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--text-2);
  cursor: pointer;
  padding: var(--space-4);
  border-radius: var(--radius-card-s);
  transition: var(--theme-transition);
}

.app-audio-player__download-btn:hover {
  color: var(--text-1);
}

@media (max-width: 560px) {
  .app-audio-player:not(.app-audio-player--compact) .app-audio-player__volume {
    display: none;
  }
}

@media (pointer: coarse) {
  .app-audio-player__play-btn {
    width: var(--control-size-m);
    height: var(--control-size-m);
  }

  .app-audio-player__mute-btn,
  .app-audio-player__speed-btn,
  .app-audio-player__download-btn {
    min-width: var(--control-size-m);
    min-height: var(--control-size-m);
  }
}
</style>
