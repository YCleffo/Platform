<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppTimeSeries from '@/shared/ui/data/AppTimeSeries.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { actT, typingSubmodeLabel } from '../activityI18n';
import type { TypingHistoryRow } from './typingEngine';

const props = defineProps<{
  rows: TypingHistoryRow[];
  dimmed: boolean;
}>();
const { locale } = useI18n();
const speed = computed(() =>
  props.rows
    .slice()
    .reverse()
    .map((row) => ({
      id: row.id,
      at: row.completedAt,
      value: row.wpm,
    })),
);
const currency = computed(() =>
  props.rows
    .slice()
    .reverse()
    .flatMap((row) =>
      row.currencyTotal === null
        ? []
        : [{ id: row.id, at: row.completedAt, value: row.currencyTotal }],
    ),
);
const balance = computed(() => currency.value.at(-1)?.value ?? 0);
const format = (value: number) => formatNumber(value, locale.value);
</script>

<template>
  <div
    class="uact-arena__history"
    :class="{ 'uact-arena__history--dimmed': props.dimmed }"
  >
    <h3>{{ actT('typingHistoryTitle') }}</h3>
    <div class="uact-arena__history-charts">
      <AppTimeSeries
        :entries="speed"
        :label="actT('typingSpeedTrend')"
        :unit="actT('typingWpm')"
        :details-label="actT('typingChartDetails')"
      />
      <AppTimeSeries
        v-if="currency.length"
        :entries="currency"
        :label="`${actT('typingCurrencyTrend')} · ${format(balance)}`"
        :details-label="actT('typingChartDetails')"
      />
    </div>
    <div class="uact-arena__history-list">
      <div
        v-for="row in props.rows"
        :key="row.id"
        class="uact-arena__history-row"
      >
        <strong>{{ format(row.wpm) }} {{ actT('typingWpm') }}</strong>
        <span>{{ formatPercent(row.accuracy, locale) }}</span>
        <span v-if="row.cpm !== null">{{ format(row.cpm) }} {{ actT('typingCpm') }}</span>
        <span v-if="row.currency > 0">
          {{ actT('typingCurrency') }} +{{ format(row.currency) }}
        </span>
        <span class="uact-arena__history-meta">
          {{ row.language.toUpperCase() }} · {{ typingSubmodeLabel(row.submode) }}
        </span>
        <time
          v-if="row.completedAt"
          class="uact-arena__history-meta"
          :datetime="row.completedAt"
        >
          {{ formatDateTime(row.completedAt, locale) }}
        </time>
      </div>
    </div>
  </div>
</template>

<style scoped>
.uact-arena__history {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.uact-arena__history--dimmed {
  opacity: 0.25;
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease);
}
.uact-arena__history-charts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
  gap: var(--gap-m);
}

.uact-arena__history h3 {
  margin: 0;
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  line-height: var(--type-h3-line);
}

.uact-arena__history-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
}

.uact-arena__history-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-12);
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-s);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
  font-variant-numeric: tabular-nums;
}

.uact-arena__history-meta {
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
}
</style>
