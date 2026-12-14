<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AdminCountChart, { type AdminCountRow } from './AdminCountChart.vue';

const props = defineProps<{
  records: readonly AdminCountRow[];
  accountStatuses?: readonly AdminCountRow[];
  accountError?: string;
  loading: boolean;
}>();

const { t } = useI18n();
const dataset = ref('records');
const view = ref<'chart' | 'table'>('chart');
const tabs = computed(() => [
  { value: 'records', label: t('admin.platformCounts') },
  { value: 'accounts', label: t('admin.accountsByStatus') },
]);
const views = computed(() => [
  { value: 'chart' as const, label: t('admin.statisticsChart') },
  { value: 'table' as const, label: t('admin.statisticsTable') },
]);
const chart = computed(() => {
  const accountRows = dataset.value === 'accounts' ? props.accountStatuses : undefined;
  return {
    title: t(accountRows ? 'admin.accountsByStatus' : 'admin.platformCounts'),
    rows: accountRows ?? props.records,
    basis: accountRows ? ('total' as const) : ('maximum' as const),
    error: accountRows ? props.accountError : undefined,
    emptyMessage: accountRows ? t('admin.noAccountData') : undefined,
    loading: props.loading,
    view: view.value,
  };
});
</script>

<template>
  <AppPageSection
    :title="$t('admin.dashboardStatistics')"
    :aria-label="$t('admin.dashboardStatistics')"
  >
    <template #actions>
      <AppDropdown
        v-model="view"
        :label="$t('admin.statisticsView')"
        :options="views"
        :searchable="false"
        fit="content"
        size="s"
      />
    </template>
    <AppTabs
      v-if="accountStatuses"
      v-model="dataset"
      :items="tabs"
      :label="$t('admin.dashboardStatistics')"
      size="s"
      scrollable
    >
      <template #panel>
        <AdminCountChart v-bind="chart" />
      </template>
    </AppTabs>
    <AdminCountChart
      v-else
      v-bind="chart"
    />
  </AppPageSection>
</template>
