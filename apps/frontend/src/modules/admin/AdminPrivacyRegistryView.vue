<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminResourceConfigs } from './adminConfigs';
import ResourceTable from './workbench/ResourceTable.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';

type RegistryKind = 'representation' | 'erasure' | 'incident' | 'distribution';

const { t } = useI18n();
const configs = useAdminResourceConfigs();
const kinds: Array<{ key: RegistryKind; config: string }> = [
  { key: 'representation', config: 'representations' },
  { key: 'erasure', config: 'erasureCases' },
  { key: 'incident', config: 'privacyIncidents' },
  { key: 'distribution', config: 'distributionConsents' },
];
const tab = ref<RegistryKind>('representation');
const tabs = computed(() =>
  kinds.map((item) => ({
    ...item,
    label: t('workbench.groups.' + item.key),
    hint: t('workbench.hints.' + item.key),
    resource: configs.value[item.config],
  })),
);
const active = computed(() => tabs.value.find((item) => item.key === tab.value) ?? tabs.value[0]);
const tabItems = computed<AppTabItem[]>(() =>
  tabs.value.map((item) => ({ value: item.key, label: item.label })),
);
function selectTab(value: string): void {
  tab.value = value as RegistryKind;
}
</script>

<template>
  <AppPage
    class="privacy-registry"
    width="full"
  >
    <template #header>
      <AppPageHeader
        :title="$t('admin.privacyRegistry')"
        size="m"
      />
    </template>
    <template #navigation>
      <AppTabs
        :model-value="tab"
        :items="tabItems"
        :label="t('admin.privacyRegistry')"
        @update:model-value="selectTab"
      />
    </template>
    <p
      v-if="active"
      class="privacy-registry__hint"
    >
      {{ active.hint }}
    </p>
    <ResourceTable
      v-if="active?.resource"
      :key="active.key"
      :config="active.resource"
      :heading-level="2"
    />
  </AppPage>
</template>

<style scoped>
.privacy-registry__hint {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
}
</style>
