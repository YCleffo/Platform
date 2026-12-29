<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { formatNumber, formatPercent, formatUnit } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import { actT } from '../activityI18n';
import type { TypingLiveStats } from './typingEngine';

const props = defineProps<{
  remainingSeconds: number | null;
  isZen: boolean;
  elapsedMs: number;
  typedCount: number;
  expectedCount: number;
  stats: TypingLiveStats;
  isComposing: boolean;
  composingText: string;
}>();
const { locale } = i18n.global;
</script>

<template>
  <div
    class="uact-arena__metrics"
    aria-live="off"
  >
    <span class="uact-arena__timer">
      <template v-if="props.remainingSeconds !== null">
        {{ formatUnit(props.remainingSeconds, 'second', locale) }}
      </template>
      <template v-else-if="!props.isZen">
        {{ formatNumber(props.typedCount, locale) }} /
        {{ formatNumber(props.expectedCount, locale) }}
      </template>
      <template v-else>
        {{ formatUnit(Math.floor(props.elapsedMs / 1000), 'second', locale) }}
      </template>
    </span>
    <span class="uact-arena__stat">
      <strong>{{ formatNumber(props.stats.wpm, locale) }}</strong>
      {{ actT('typingWpm') }}
    </span>
    <span class="uact-arena__stat">
      <strong>{{ formatNumber(props.stats.rawWpm, locale) }}</strong>
      {{ actT('typingRaw') }}
    </span>
    <span class="uact-arena__stat">
      <strong>{{ formatNumber(props.stats.cpm, locale) }}</strong>
      {{ actT('typingCpm') }}
    </span>
    <span class="uact-arena__stat">
      <strong>{{ formatPercent(props.stats.accuracy, locale) }}</strong>
      {{ actT('typingAccuracy') }}
    </span>
    <span class="uact-arena__stat">
      <strong>{{ formatNumber(props.stats.errors, locale) }}</strong>
      {{ actT('typingErrors') }}
    </span>
    <AppBadge
      v-if="props.isComposing"
      variant="warning"
    >
      {{ actT('typingComposing') }}: {{ props.composingText }}
    </AppBadge>
  </div>
</template>

<style scoped>
.uact-arena__metrics {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-16);
  min-height: var(--control-size-m);
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
  font-variant-numeric: tabular-nums;
}

.uact-arena__timer {
  font-size: var(--type-h1-size);
  line-height: var(--type-h1-line);
  font-weight: var(--type-h1-weight);
  color: var(--accent-text);
  min-inline-size: 3ch;
}

.uact-arena__stat {
  color: var(--text-2);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
}

.uact-arena__stat strong {
  color: var(--text-1);
}
</style>
