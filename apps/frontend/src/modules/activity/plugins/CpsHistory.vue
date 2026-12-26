<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatDateTime } from '@/shared/formatting/date';
import { formatNumber, formatUnit } from '@/shared/formatting/number';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import type { CpsResult } from '../activityApi';
import { actT } from '../activityI18n';
import { formatCpsGoal, isCpsResult } from './cps';

const props = defineProps<{
  history: Array<Record<string, unknown>>;
  records: CpsResult[];
  loading: boolean;
  error: boolean;
}>();
const { locale } = useI18n();
type HistoryRow = CpsResult & { id: string; completedAt: string };
const rows = computed<HistoryRow[]>(() =>
  props.history.flatMap((row) => {
    const metrics = row.metrics;
    if (!isCpsResult(metrics) || typeof row.id !== 'string' || typeof row.completedAt !== 'string')
      return [];
    return [{ ...metrics, id: row.id, completedAt: row.completedAt }];
  }),
);
function goal(result: CpsResult): string {
  return formatCpsGoal(result.mode, result.target, locale.value);
}
const columns = computed<AppDataTableColumn<HistoryRow>[]>(() => [
  {
    key: 'cps',
    label: actT('cpsRate'),
    value: (row) => formatNumber(row.cps, locale.value),
    mobile: 'primary',
  },
  { key: 'target', label: actT('cpsTarget'), value: goal },
  {
    key: 'clicks',
    label: actT('cpsClicks'),
    value: (row) => formatNumber(row.clicks, locale.value),
  },
  {
    key: 'elapsedMs',
    label: actT('cpsTime'),
    value: (row) => formatUnit(row.elapsedMs / 1000, 'second', locale.value),
  },
  {
    key: 'completedAt',
    label: actT('cpsDate'),
    value: (row) => formatDateTime(row.completedAt, locale.value),
  },
]);
</script>

<template>
  <AppContentState :loading="loading">
    <AppPageSection
      v-if="records.length"
      :title="actT('cpsBest')"
    >
      <AppMetricGrid density="compact">
        <AppMetricCard
          v-for="record in records"
          :key="`${record.mode}-${record.target}`"
          :label="goal(record)"
          :value="formatNumber(record.cps, locale)"
          :description="actT('cpsRate')"
        />
      </AppMetricGrid>
    </AppPageSection>
    <AppPageSection
      v-if="!error || rows.length"
      :title="actT('cpsHistory')"
    >
      <AppDataTable
        :label="actT('cpsHistory')"
        :columns="columns"
        :rows="rows"
        :empty="actT('cpsEmpty')"
        row-key="id"
        mobile-layout="accordion"
      />
    </AppPageSection>
  </AppContentState>
</template>
