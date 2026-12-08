<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';

const route = useRoute();
const { t } = useI18n();

const items = computed<AppTabItem[]>(() => [
  { value: 'settings', label: t('appearance.appearance'), to: { name: 'settings' } },
  { value: 'security', label: t('nav.security'), to: { name: 'security' } },
  { value: 'privacy', label: t('privacy.title'), to: { name: 'privacy' } },
  { value: 'settings-developer', label: t('developer.title'), to: { name: 'settings-developer' } },
  {
    value: 'settings-components',
    label: t('menus.components'),
    to: { name: 'settings-components' },
  },
]);

const active = computed(() => String(route.name ?? 'settings'));
const title = computed(
  () => items.value.find((item) => item.value === active.value)?.label ?? t('nav.settings'),
);
</script>

<template>
  <AppSettingsPage
    class="settings-layout"
    :title="title"
    :active="active"
    :items="items"
    :label="$t('nav.settings')"
    :title-class="active === 'privacy' ? 'privacy__title' : undefined"
  >
    <RouterView />
  </AppSettingsPage>
</template>
