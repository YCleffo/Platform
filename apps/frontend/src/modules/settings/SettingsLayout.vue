<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';
import { usePersonalSettingsLinks } from '@/app/layouts/appNavigationLinks';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';

const route = useRoute();
const { t } = useI18n();
const personalLinks = usePersonalSettingsLinks();
const coreAuth = useAdminAuthStore();
const settingsIndex = { name: 'settings' };

const items = computed<AppTabItem[]>(() => [
  {
    value: 'settings-appearance',
    label: t('appearance.appearance'),
    to: { name: 'settings-appearance' },
  },
  { value: 'settings-shortcuts', label: t('shortcuts.title'), to: { name: 'settings-shortcuts' } },
  {
    value: 'settings-navigation',
    label: t('navigationPreferences.title'),
    to: { name: 'settings-navigation' },
  },
  ...(coreAuth.isAuthenticated
    ? [
        {
          value: 'admin-profile-preferences',
          label: t('coreProfile.preferences'),
          to: { name: 'admin-profile-preferences' },
        },
      ]
    : []),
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
    title-visually-hidden
    :active="active"
    :items="items"
    :label="$t('nav.settings')"
    :index-to="settingsIndex"
    :width="
      ['settings', 'settings-appearance', 'settings-shortcuts', 'settings-navigation'].includes(
        active,
      )
        ? 'narrow'
        : 'standard'
    "
    :title-class="active === 'privacy' ? 'privacy__title' : undefined"
  >
    <RouterView />
  </AppSettingsPage>
</template>
