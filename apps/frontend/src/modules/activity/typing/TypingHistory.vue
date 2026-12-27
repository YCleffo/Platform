<script setup lang="ts">
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';

import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppTimeSeries from '@/shared/ui/data/AppTimeSeries.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { formatNumber, formatPercent, formatUnit } from '@/shared/formatting/number';
import { actT, typingPracticeModeLabel } from '../activityI18n';
import type { ActivityAnalytics } from '../activityApi';
import type { TypingHistoryRow } from './typingEngine';

const props = defineProps<{
  rows: TypingHistoryRow[];
  summary?: ActivityAnalytics['summary'] | null;
  loading: boolean;
  error: boolean;
}>();
const { locale } = useI18n();
const speed = computed(() =>
  props.rows
    .filter((row) => row.speedMeasured !== false)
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
const summaryItems = computed(() => {
  const summary = props.summary;
  if (!summary || summary.typingResultCount === undefined) return [];
  const value = (metric: number | null | undefined, percent = false) =>
    metric == null ? '—' : percent ? formatPercent(metric, locale.value) : format(metric);
  return [
    { key: 'best', label: actT('typingBestSpeed'), value: value(summary.typingBestWpm) },
    {
      key: 'accuracy',
      label: actT('typingBestAccuracy'),
      value: value(summary.typingBestAccuracy, true),
    },
    { key: 'average', label: actT('typingAverageSpeed'), value: value(summary.typingAverageWpm) },
    {
      key: 'consistency',
      label: actT('typingBestConsistency'),
      value: value(summary.typingBestConsistency, true),
    },
    { key: 'total', label: actT('typingCompletedCount'), value: value(summary.typingResultCount) },
    { key: 'currency', label: actT('typingCurrency'), value: value(summary.currencyBalance) },
  ];
});
const columns = computed<AppDataTableColumn<TypingHistoryRow>[]>(() => [
  {
    key: 'wpm',
    label: actT('typingWpm'),
    value: (row) =>
      row.speedMeasured !== false ? format(row.wpm) : actT('typingSpeedUnconfirmed'),
    mobile: 'primary',
  },
  {
    key: 'accuracy',
    label: actT('typingAccuracy'),
    value: (row) => formatPercent(row.accuracy, locale.value),
  },
  {
    key: 'mode',
    label: actT('typingPracticeMode'),
    value: (row) => typingPracticeModeLabel(row.mode, row.submode),
  },
  { key: 'language', label: actT('typingPracticeLanguage') },
  {
    key: 'elapsedSeconds',
    label: actT('typingTime'),
    value: (row) =>
      row.elapsedSeconds === null ? '—' : formatUnit(row.elapsedSeconds, 'second', locale.value),
  },
  { key: 'currency', label: actT('typingCurrency'), value: (row) => format(row.currency) },
  {
    key: 'completedAt',
    label: actT('typingCompletedAt'),
    value: (row) => (row.completedAt ? formatDateTime(row.completedAt, locale.value) : '—'),
  },
]);
</script>

<template>
  <div
    class="uact-arena__history"
    :aria-busy="loading || undefined"
  >
    <AppContentState :loading="loading">
      <AppPageSection
        v-if="summaryItems.length"
        :title="actT('typingRecordsAllTime')"
      >
        <AppMetricGrid density="compact">
          <AppMetricCard
            v-for="item in summaryItems"
            :key="item.key"
            :label="item.label"
            :value="item.value"
            :data-typing-stat="item.key"
          />
        </AppMetricGrid>
      </AppPageSection>
      <AppMetricGrid
        v-if="rows.length"
        density="wide"
      >
        <AppTimeSeries
          :entries="speed"
          :label="actT('typingSpeedTrend')"
          :unit="actT('typingWpm')"
        />
        <AppTimeSeries
          v-if="currency.length"
          :entries="currency"
          :label="`${actT('typingCurrencyTrend')} · ${format(balance)}`"
        />
      </AppMetricGrid>
      <AppPageSection
        v-if="!error || rows.length"
        :title="actT('typingHistoryTitle')"
      >
        <AppDataTable
          :columns="columns"
          :rows="rows"
          row-key="id"
          :label="actT('typingHistoryTitle')"
          :empty="actT('typingNoHistory')"
          mobile-layout="accordion"
        />
      </AppPageSection>
    </AppContentState>
  </div>
</template>

<style scoped>
.uact-arena__history {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}
</style>
