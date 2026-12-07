<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatMediaTime } from '@/shared/media/mediaElement';
import { useControlledMediaElement } from '@/shared/media/useControlledMediaElement';
import type { MediaSessionPolicy, ResolveMediaSource } from '@/shared/media/types';
import AudioWaveform from './AudioWaveform.vue';
import type { MediaAsset } from './types';

const props = withDefaults(
  defineProps<{
    src?: string;
    trackKey?: string;
    resolveSource?: ResolveMediaSource;
    resolveWaveform?: (signal: AbortSignal) => Promise<number[]>;
    asset?: MediaAsset | null;
    waveformBars?: number[];
    waveformOnMount?: boolean;
    autoplay?: boolean;
    showDownload?: boolean;
    showVolume?: boolean;
    compact?: boolean;
    durationHint?: number;
    title?: string;
    policy?: MediaSessionPolicy;
  }>(),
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

const emit = defineEmits<{
  (e: 'start'): void;
  (e: 'play'): void;
  (e: 'pause'): void;
  (e: 'ended'): void;
  (e: 'timeupdate', currentTime: number): void;
  (e: 'error', message: string): void;
}>();

const { t } = useI18n();

const audioRef = ref<HTMLAudioElement | null>(null);
const downloadBusy = ref(false);
const downloadError = ref(false);
const waveformData = ref<number[] | null>(null);
const waveformKey = ref('');
const waveformLoadingKey = ref('');
let downloadRequest: AbortController | null = null;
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

async function download(): Promise<void> {
  const resolveSource = props.resolveSource;
  if (!resolveSource || downloadRequest) return;
  const request = new AbortController();
  downloadRequest = request;
  downloadBusy.value = true;
  downloadError.value = false;
  try {
    const source = await resolveSource(request.signal);
    if (request.signal.aborted) {
      source.release?.();
      return;
    }
    const link = document.createElement('a');
    link.href = source.url;
    link.download = props.title || props.asset?.originalName || '';
    link.click();
    if (source.release) setTimeout(source.release, 1000);
  } catch {
    if (!request.signal.aborted) downloadError.value = true;
  } finally {
    downloadBusy.value = false;
    downloadRequest = null;
  }
}

onBeforeUnmount(() => {
  downloadRequest?.abort();
  waveformRequest?.abort();
});

const effectiveSrc = computed(() => props.src || props.asset?.playbackUrl || '');
const hasSource = computed(() => Boolean(effectiveSrc.value || props.resolveSource));

const {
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
  seekBy,
  setVolume,
  toggleMute,
  cycleSpeed,
  retry,
  mediaEvents,
} = useControlledMediaElement({
  elementRef: audioRef,
  policy: props.policy,
  durationHint: () => props.durationHint ?? props.asset?.durationSeconds ?? null,
  getTrack: () => ({
    trackKey: props.trackKey ?? (props.asset?.id ? `asset:${props.asset.id}` : effectiveSrc.value),
    resolveSource: props.resolveSource,
    kind: props.compact ? 'voice' : 'audio',
    src: effectiveSrc.value,
    title:
      props.title ||
      props.asset?.originalName ||
      t(props.compact ? 'media.voiceMessage' : 'media.audio'),
    durationHint: props.durationHint ?? props.asset?.durationSeconds ?? undefined,
    asset: props.asset,
  }),
  beforePlay: () => emit('start'),
  onPlay: () => emit('play'),
  onPause: () => emit('pause'),
  onEnded: () => emit('ended'),
  onTimeUpdate: (time) => emit('timeupdate', time),
  onError: (msg) => emit('error', msg),
});

const canPause = computed(() => isPlaying.value || (isHostedMatch.value && isLoading.value));

function handleKeydown(event: KeyboardEvent): void {
  if (event.target !== event.currentTarget) return;
  if (event.key === ' ') {
    event.preventDefault();
    togglePlay();
  } else if (event.key === 'ArrowLeft') {
    event.preventDefault();
    seekBy(-5);
  } else if (event.key === 'ArrowRight') {
    event.preventDefault();
    seekBy(5);
  } else if (event.key.toLowerCase() === 'm') {
    event.preventDefault();
    toggleMute();
  }
}

onMounted(() => {
  if (props.autoplay && hosted.value && hasSource.value && !isPlaying.value) togglePlay();
});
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
        :size="18"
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
            {{ formatMediaTime(currentTime) }} / {{ formatMediaTime(duration) }}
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
              :size="18"
            />
          </button>
          <input
            v-if="showVolume"
            type="range"
            min="0"
            max="1"
            step="0.05"
            class="app-audio-player__volume"
            :value="muted ? 0 : volume"
            :aria-label="t('media.volume')"
            @input="setVolume(Number(($event.target as HTMLInputElement).value))"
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
      v-if="showDownload && resolveSource"
      type="button"
      class="app-audio-player__download-btn"
      :aria-label="t('media.download')"
      :disabled="downloadBusy"
      @click="void download()"
    >
      <AppIcon
        name="download"
        :size="18"
      />
    </button>
    <a
      v-tooltip="true"
      v-else-if="showDownload && effectiveSrc"
      :href="effectiveSrc"
      download
      class="app-audio-player__download-btn"
      :aria-label="t('media.download')"
    >
      <AppIcon
        name="download"
        :size="18"
      />
    </a>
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
  align-items: center;
  gap: var(--space-10);
  background-color: var(--card);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m, 12px);
  padding: var(--space-8) var(--space-12);
  width: 100%;
  min-width: 0;
  max-width: 420px;
  box-sizing: border-box;
  color: var(--text-1);
  box-shadow: var(--shadow-soft);
  outline: none;
}

.app-audio-player:focus-visible {
  box-shadow: 0 0 0 2px var(--accent);
}

.app-audio-player--error {
  border-color: var(--danger);
}

.app-audio-player__play-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  border-radius: 50%;
  border: none;
  background-color: var(--accent);
  color: var(--on-accent);
  cursor: pointer;
  flex-shrink: 0;
  transition:
    transform var(--theme-transition),
    opacity var(--theme-transition);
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
  flex: 1;
  min-width: 0;
  gap: var(--space-4);
}

.app-audio-player__meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-6);
}

.app-audio-player__actions {
  display: flex;
  align-items: center;
  gap: var(--space-4);
}

.app-audio-player__volume {
  width: clamp(40px, 12vw, 72px);
  accent-color: var(--accent);
}

.app-audio-player__time {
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
  border-radius: var(--radius-card-s, 4px);
  padding: var(--space-2) var(--space-6);
  font-size: var(--type-button-s-size);
  line-height: var(--type-button-s-line);
  font-weight: var(--type-button-s-weight);
  color: var(--text-2);
  cursor: pointer;
  transition:
    background-color var(--theme-transition),
    color var(--theme-transition);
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
  border-radius: var(--radius-card-s, 4px);
  transition: color var(--theme-transition);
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
    width: 44px;
    height: 44px;
  }

  .app-audio-player__mute-btn,
  .app-audio-player__speed-btn,
  .app-audio-player__download-btn {
    min-width: 44px;
    min-height: 44px;
  }
}
</style>
