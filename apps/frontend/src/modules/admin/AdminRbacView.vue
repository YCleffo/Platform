<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminResourceConfigs } from './adminConfigs';
import AdminResourceView from './AdminResourceView.vue';
import RbacMatrixView from './rbac/RbacMatrixView.vue';
import AccountRoleAssignmentDialog from './rbac/AccountRoleAssignmentDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';

const { t } = useI18n();
const configs = useAdminResourceConfigs();
const rolesConfig = computed(() => configs.value.roles!);
const permissionsConfig = computed(() => configs.value.permissions!);
const tab = ref<'roles' | 'permissions' | 'matrix'>('roles');
const showAssignDialog = ref(false);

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
    <div class="admin-tabs__header">
      <AppTabs
        :model-value="tab"
        :items="tabs"
        :label="t('admin.rbac')"
        @update:model-value="selectTab"
      />
      <AppButton
        variant="secondary"
        size="m"
        @click="showAssignDialog = true"
      >
        {{ $t('admin.assignRolesToEmployee') }}
      </AppButton>
    </div>

    <RbacMatrixView v-if="tab === 'matrix'" />
    <AdminResourceView
      v-else-if="tab === 'roles'"
      :config="rolesConfig"
    />
    <AdminResourceView
      v-else
      :config="permissionsConfig"
    />

    <AccountRoleAssignmentDialog
      :open="showAssignDialog"
      @close="showAssignDialog = false"
    />
  </AppPage>
</template>

<style scoped>
.admin-tabs {
  display: grid;
  gap: var(--space-16);
}
.admin-tabs__header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-12);
}
</style>
