<script setup lang="ts">
import type { MediaAsset } from './types';
import type { MediaSessionPolicy, ResolveMediaSource } from '@/shared/media/types';
import AudioPlayer from './AudioPlayer.vue';

withDefaults(
  defineProps<{
    src?: string;
    trackKey?: string;
    resolveSource?: ResolveMediaSource;
    resolveWaveform?: (signal: AbortSignal) => Promise<number[]>;
    title?: string;
    asset?: MediaAsset | null;
    waveformBars?: number[];
    autoplay?: boolean;
    durationHint?: number;
    policy?: MediaSessionPolicy;
  }>(),
  {
    src: undefined,
    asset: null,
    waveformBars: undefined,
    autoplay: false,
    durationHint: undefined,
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
</script>

<template>
  <AudioPlayer
    class="app-voice-message-player"
    :src="src"
    :track-key="trackKey"
    :resolve-source="resolveSource"
    :resolve-waveform="resolveWaveform"
    :title="title"
    :asset="asset"
    :waveform-bars="waveformBars"
    :autoplay="autoplay"
    :duration-hint="durationHint"
    :show-download="false"
    :show-volume="false"
    :compact="true"
    :policy="policy"
    @start="emit('start')"
    @play="emit('play')"
    @pause="emit('pause')"
    @ended="emit('ended')"
    @timeupdate="(time) => emit('timeupdate', time)"
    @error="(msg) => emit('error', msg)"
  />
</template>
