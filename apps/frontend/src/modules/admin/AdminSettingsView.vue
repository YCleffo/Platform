<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import ConfigSettingsPanel from './configuration/ConfigSettingsPanel.vue';
import ConfigFlagsPanel from './configuration/ConfigFlagsPanel.vue';
import ConfigPublicPanel from './configuration/ConfigPublicPanel.vue';
import BrandingSettingsPanel from './configuration/BrandingSettingsPanel.vue';
import BulkActionsSettingsPanel from './configuration/BulkActionsSettingsPanel.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import './configuration/configuration.css';

const { t } = useI18n();
const auth = useAdminAuthStore();
const route = useRoute();
const router = useRouter();

const tabs = computed<AppTabItem[]>(() =>
  [
    {
      value: 'branding',
      label: t('branding.title'),
      allowed: auth.can('core.settings.read'),
    },
    {
      value: 'settings',
      label: t('configuration.systemSettings'),
      allowed: auth.can('core.settings.read'),
    },
    {
      value: 'flags',
      label: t('admin.featureFlags'),
      allowed: auth.can('core.feature_flags.read'),
    },
    {
      value: 'public',
      label: t('configuration.publicConfig'),
      allowed: auth.can('core.settings.read'),
    },
    {
      value: 'bulk-actions',
      label: t('dataTable.bulkActions'),
      allowed: auth.can('core.settings.read'),
    },
  ]
    .filter((item) => item.allowed)
    .map(({ value, label }) => ({ value, label })),
);

const tab = computed(() => {
  const requested = typeof route.query.tab === 'string' ? route.query.tab : 'settings';
  return tabs.value.find(({ value }) => value === requested)?.value ?? tabs.value[0]?.value ?? '';
});

function chooseTab(key: string): void {
  if (key !== tab.value) void router.push({ query: { ...route.query, tab: key } });
}
</script>

<template>
  <AppSettingsPage
    class="config-page"
    :title="t('admin.settings')"
    title-visually-hidden
    :active="tab"
    :items="tabs"
    :label="t('admin.settings')"
    @update:active="chooseTab"
  >
    <BrandingSettingsPanel v-if="tab === 'branding'" />
    <ConfigSettingsPanel v-else-if="tab === 'settings'" />
    <ConfigFlagsPanel v-else-if="tab === 'flags'" />
    <ConfigPublicPanel v-else-if="tab === 'public'" />
    <BulkActionsSettingsPanel v-else-if="tab === 'bulk-actions'" />
    <AppEmptyState
      v-else
      :title="t('configuration.noRead')"
    />
  </AppSettingsPage>
</template>
