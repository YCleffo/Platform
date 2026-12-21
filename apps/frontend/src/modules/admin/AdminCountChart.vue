<script lang="ts">
export interface AdminCountRow {
  key: string;
  label: string;
  value?: number;
}
</script>

<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatPercent } from '@/shared/formatting/number';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppBarChart, { type ChartTone } from '@/shared/ui/data/AppBarChart.vue';

const props = defineProps<{
  title: string;
  rows: readonly AdminCountRow[];
  basis: 'maximum' | 'total';
  view: 'chart' | 'table';
  loading: boolean;
  emptyMessage?: string;
  error?: string;
}>();
const { t, locale } = useI18n();
const isDistribution = computed(() => props.basis === 'total');

const rows = computed(() => {
  const values = props.rows.map(({ value }) => value ?? 0);
  const denominator = isDistribution.value
    ? values.reduce((sum, value) => sum + value, 0)
    : Math.max(0, ...values);

  return props.rows.map((row) => {
    const ratio = denominator > 0 ? (row.value ?? 0) / denominator : 0;
    return {
      ...row,
      percent: row.value === undefined ? undefined : formatPercent(ratio * 100, locale.value),
    };
  });
});

const statusTones: Record<string, ChartTone> = {
  active: 'success',
  disabled: 'danger',
  pending_verification: 'warning',
  pending_approval: 'info',
  archived: 'accent',
};
const chartRows = computed(() =>
  props.rows.map((row) => ({
    ...row,
    tone: isDistribution.value ? (statusTones[row.key] ?? 'neutral') : ('accent' as const),
  })),
);

type DisplayRow = (typeof rows.value)[number];

const columns = computed(() => {
  const base: AppDataTableColumn<DisplayRow>[] = [
    { key: 'label', label: t(isDistribution.value ? 'common.status' : 'admin.statisticsMetric') },
    {
      key: 'value',
      label: t('admin.statisticsCount'),
      format: 'number',
      align: 'end',
      width: '29%',
    },
  ];
  if (isDistribution.value) {
    base.push({ key: 'percent', label: t('admin.statisticsShare'), align: 'end', width: '29%' });
  }
  return base;
});
</script>

<template>
  <div
    class="admin-count-chart"
    :aria-busy="loading"
  >
    <AppContentState
      :loading="loading && !rows.length && !error"
      loading-variant="list"
      :loading-rows="3"
      :error="error"
      :empty="!rows.length ? emptyMessage : undefined"
      compact
    >
      <AppDataTable
        v-if="view === 'table'"
        :label="title"
        :columns="columns"
        :rows="rows"
        :focusable="false"
        row-key="key"
        max-height="none"
        fixed
      />
      <AppBarChart
        v-else
        :label="title"
        :rows="chartRows"
        :basis="basis"
        :layout="isDistribution ? 'stacked' : 'horizontal'"
        :description="t(isDistribution ? 'admin.chartScaleAccounts' : 'admin.chartScaleMaximum')"
        :show-share="isDistribution"
      />
    </AppContentState>
  </div>
</template>
