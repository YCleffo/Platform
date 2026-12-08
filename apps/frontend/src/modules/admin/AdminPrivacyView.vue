<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import { useAdminResourceConfigs } from './adminConfigs';
import ResourceTable from './workbench/ResourceTable.vue';
import WorkflowPanel from './workbench/WorkflowPanel.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import PrivacyOperatorRequests from './privacy/PrivacyOperatorRequests.vue';

const { t } = useI18n();
const route = useRoute();
const router = useRouter();
const configs = useAdminResourceConfigs();
const holdsConfig = computed(() => configs.value.legalHolds!);
const tabs = computed<AppTabItem[]>(() => [
  { value: 'requests', label: t('admin.privacyRequests') },
  { value: 'holds', label: holdsConfig.value.title },
  { value: 'advanced', label: t('admin.advancedPrivacy') },
]);
const tab = computed(
  () => tabs.value.find(({ value }) => value === route.query.tab)?.value ?? 'requests',
);
function chooseTab(key: string): void {
  if (key !== tab.value) void router.push({ query: { ...route.query, tab: key } });
}
</script>

<template>
  <AppPage
    class="admin-tabs"
    width="full"
  >
    <template #header>
      <AppPageHeader
        :title="t('admin.privacy')"
        size="m"
      />
    </template>
    <AppTabs
      :model-value="tab"
      :items="tabs"
      :label="t('admin.privacy')"
      @update:model-value="chooseTab"
    />
    <PrivacyOperatorRequests v-if="tab === 'requests'" />
    <ResourceTable
      v-else-if="tab === 'holds'"
      :config="holdsConfig"
      :heading-level="2"
    />
    <WorkflowPanel v-else />
  </AppPage>
</template>

<style scoped>
.admin-tabs {
  display: grid;
  gap: var(--space-16);
}
</style>
