<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';
import { usePersonalSettingsLinks } from '@/app/layouts/appNavigationLinks';

const route = useRoute();
const { t } = useI18n();
const personalLinks = usePersonalSettingsLinks();

const items = computed<AppTabItem[]>(() => [
  { value: 'settings', label: t('appearance.appearance'), to: { name: 'settings' } },
  ...personalLinks.value.map(({ routeName, label, to }) => ({ value: routeName, label, to })),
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
