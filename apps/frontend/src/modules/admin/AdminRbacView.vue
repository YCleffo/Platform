<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminResourceConfigs } from './adminConfigs';
import ResourceTable from './workbench/ResourceTable.vue';
import RbacMatrixView from './rbac/RbacMatrixView.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';

const { t } = useI18n();
const configs = useAdminResourceConfigs();
const rolesConfig = computed(() => configs.value.roles!);
const permissionsConfig = computed(() => configs.value.permissions!);
const tab = ref<'roles' | 'permissions' | 'matrix'>('roles');

const tabs = computed<AppTabItem[]>(() => [
  { value: 'roles', label: rolesConfig.value.title },
  { value: 'permissions', label: permissionsConfig.value.title },
  { value: 'matrix', label: t('admin.rbacMatrixTab') },
]);

function selectTab(value: string): void {
  tab.value = value as 'roles' | 'permissions' | 'matrix';
}
</script>

<template>
  <AppPage
    class="admin-tabs"
    width="full"
  >
    <template #header>
      <AppPageHeader :title="t('admin.rbac')" />
    </template>
    <AppTabs
      :model-value="tab"
      :items="tabs"
      :label="t('admin.rbac')"
      @update:model-value="selectTab"
    >
      <template #panel="{ value }">
        <RbacMatrixView v-if="value === 'matrix'" />
        <ResourceTable
          v-else
          :config="value === 'roles' ? rolesConfig : permissionsConfig"
          :heading-level="2"
        />
      </template>
    </AppTabs>
  </AppPage>
</template>
