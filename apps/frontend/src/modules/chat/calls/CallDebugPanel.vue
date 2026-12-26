<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { personLabel } from '@/shared/formatting/person';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { chatT } from '../chatI18n';
import type { ChatCall } from './callApi';
import type { MediaProvider, MediaSource, TrackStats } from './MediaProvider';

const props = defineProps<{ call: ChatCall; provider: MediaProvider }>();
const emit = defineEmits<{ close: [] }>();
const { locale } = useI18n();
const stats = ref<TrackStats[]>([]);
const labels = {
  microphone: 'callMicrophone',
  camera: 'callCamera',
  screen_share: 'callScreen',
  screen_share_audio: 'callScreenAudio',
} as const satisfies Record<MediaSource, string>;

let timer: ReturnType<typeof setTimeout> | undefined;
let active = true;
async function sample() {
  const values = await props.provider.stats();
  if (!active) return;
  stats.value = values;
  timer = setTimeout(sample, 1000);
}
onMounted(sample);
onUnmounted(() => {
  active = false;
  clearTimeout(timer);
});

function number(value: number | undefined, unit?: string) {
  if (value === undefined) return '—';
  return formatNumber(value, locale.value, { maximumFractionDigits: 1 }) + (unit ? ' ' + unit : '');
}

function transport(stream: TrackStats) {
  if (!stream.protocol) return '—';
  const protocol = stream.protocol.toUpperCase();
  if (stream.candidateType === 'relay') {
    return 'TURN/' + (stream.relayProtocol?.toUpperCase() ?? protocol);
  }
  return protocol + (stream.candidateType ? ' · ' + stream.candidateType : '');
}

const streams = computed(() =>
  stats.value.map((stream) => ({
    ...stream,
    title: [
      stream.local
        ? chatT('callMe')
        : personLabel(
            props.call.participants.find((person) => person.mediaId === stream.participant)?.name,
          ),
      chatT(labels[stream.source]),
      chatT(stream.local ? 'callSend' : 'callReceive'),
    ].join(' · '),
    rows: [
      ['codec', chatT('callCodec'), stream.codec ?? '—'],
      [
        'resolution',
        chatT('callResolution'),
        stream.width && stream.height ? number(stream.width) + ' × ' + number(stream.height) : '—',
      ],
      [
        'bitrate',
        chatT('callBitrate'),
        number(stream.bitrate === undefined ? undefined : stream.bitrate / 1000, chatT('callKbps')),
      ],
      ['fps', chatT('callFps'), number(stream.fps, chatT('callFpsUnit'))],
      ['rtt', chatT('callRtt'), number(stream.rtt, chatT('callMilliseconds'))],
      ['jitter', chatT('callJitter'), number(stream.jitter, chatT('callMilliseconds'))],
      ['loss', chatT('callPacketLoss'), formatPercent(stream.loss, locale.value)],
      ['ice', chatT('callIce'), stream.ice ?? '—'],
      ['transport', chatT('callTransport'), transport(stream)],
    ],
  })),
);
</script>

<template>
  <AppDialog
    :model-value="true"
    size="l"
    :title="chatT('callDebug')"
    @update:model-value="emit('close')"
  >
    <AppContentState
      v-if="!streams.length"
      :empty="chatT('callDebugWaiting')"
      compact
    />
    <div
      v-else
      class="call-stats"
    >
      <AppCard
        v-for="stream in streams"
        :key="stream.id"
        :heading="stream.title"
        padding="compact"
        :data-stream="stream.source"
        :data-local="stream.local"
        data-testid="call-stream"
      >
        <dl class="call-stats-list">
          <div
            v-for="[key, label, value] in stream.rows"
            :key="key"
          >
            <dt>{{ label }}</dt>
            <dd :data-testid="'call-' + key">{{ value }}</dd>
          </div>
        </dl>
      </AppCard>
    </div>
  </AppDialog>
</template>

<style scoped>
.call-stats {
  display: grid;
  gap: var(--space-12);
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr));
  overflow-wrap: anywhere;
}

.call-stats-list {
  display: grid;
  gap: var(--space-8);
  margin: var(--space-12) 0 0;
  font-variant-numeric: tabular-nums;
}

.call-stats-list > div {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-4) var(--space-12);
}

dt {
  color: var(--text-2);
}

dd {
  margin: 0;
  color: var(--text-1);
}
</style>
