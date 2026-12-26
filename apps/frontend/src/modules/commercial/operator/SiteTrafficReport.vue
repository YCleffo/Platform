<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  createSiteAnalyticsApi,
  type TrafficReport,
  type TrafficRow,
} from '@/shared/api/commercial/siteAnalytics';
import { formatNumber } from '@/shared/formatting/number';
import { formatDate } from '@/shared/formatting/date';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppTimeSeries from '@/shared/ui/data/AppTimeSeries.vue';
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { operatorHttp } from './session';

const props = defineProps<{ provider: string; revision: number }>();
const { t, locale } = useI18n();
const api = createSiteAnalyticsApi(operatorHttp);
const report = ref<TrafficReport | null>(null);
const days = ref(7);
const loading = ref(false);
const error = ref<string | null>(null);
let request: AbortController | undefined;
const periods = computed(() =>
  [7, 30, 90, 365].map((days) => ({
    label: t(`analytics.days${days}`),
    value: String(days),
  })),
);
const measures = ['visits', 'users', 'pageviews'] as const;
const columns = computed<AppDataTableColumn<TrafficRow>[]>(() => [
  { key: 'label', label: t('analytics.site.name'), mobile: 'primary' },
  ...measures.map((key) => ({ key, label: t(`analytics.site.${key}`), align: 'end' as const })),
]);
const series = computed(
  () =>
    report.value?.timeline.map((item) => ({
      id: item.label,
      at: item.label,
      value: item.visits,
      secondary: item.pageviews,
    })) ?? [],
);

async function load(): Promise<void> {
  request?.abort();
  request = new AbortController();
  const { signal } = request;
  loading.value = true;
  error.value = null;
  report.value = null;
  try {
    const data = await api.report(props.provider, days.value, signal);
    if (!signal.aborted) report.value = data;
  } catch (reason) {
    if (!signal.aborted) error.value = resolveErrorMessage(reason);
  } finally {
    if (!signal.aborted) loading.value = false;
  }
}
watch([() => props.provider, () => props.revision, days], load, { immediate: true });
onBeforeUnmount(() => request?.abort());
</script>

<template>
  <AppPageSection :title="t('analytics.site.report')">
    <template #actions>
      <AppDropdown
        id="site-traffic-period"
        :model-value="String(days)"
        :label="t('analytics.period')"
        :options="periods"
        @update:model-value="days = Number($event)"
      />
    </template>
    <AppContentState
      :loading="loading"
      :error="error"
      retry
      @retry="load"
    >
      <template v-if="report">
        <AppMetricGrid>
          <AppMetricCard
            v-for="key in measures"
            :key="key"
            :label="t(`analytics.site.${key}`)"
            :value="formatNumber(report.totals[key], locale)"
          />
        </AppMetricGrid>
        <AppTimeSeries
          :entries="series"
          :label="t('analytics.site.visits')"
          :secondary-label="t('analytics.site.pageviews')"
          :format-at="(value) => formatDate(String(value), locale, 'UTC')"
          :empty-text="t('analytics.site.noData')"
        />
        <AppDataTable
          v-for="group in ['sources', 'pages'] as const"
          :key="group"
          :label="t(`analytics.site.${group}`)"
          :rows="report[group]"
          :row-key="(row) => row.label"
          :columns="columns"
          :empty="t('analytics.site.noData')"
          mobile-layout="accordion"
        >
          <template #cell-visits="{ row }">{{ formatNumber(row.visits, locale) }}</template>
          <template #cell-users="{ row }">{{ formatNumber(row.users, locale) }}</template>
          <template #cell-pageviews="{ row }">{{ formatNumber(row.pageviews, locale) }}</template>
        </AppDataTable>
      </template>
    </AppContentState>
  </AppPageSection>
</template>
