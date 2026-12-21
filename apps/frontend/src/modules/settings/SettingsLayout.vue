<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';
import { usePersonalSettingsLinks } from '@/app/layouts/appNavigationLinks';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { interfaceRouteName, type InterfaceSection } from './interfaceRoutes';

const route = useRoute();
const { t } = useI18n();
const personalLinks = usePersonalSettingsLinks();
const coreAuth = useAdminAuthStore();
const destination = (section: InterfaceSection) => ({
  name: interfaceRouteName(route.meta.interfaceScope, section),
});

const items = computed<AppTabItem[]>(() => [
  {
    value: 'settings-appearance',
    label: t('appearance.appearance'),
    to: destination('settings-appearance'),
  },
  {
    value: 'settings-shortcuts',
    label: t('shortcuts.title'),
    to: destination('settings-shortcuts'),
  },
  {
    value: 'settings-navigation',
    label: t('navigationPreferences.title'),
    to: destination('settings-navigation'),
  },
  {
    value: 'settings-bottom-nav',
    label: t('bottomNavigation.title'),
    to: destination('settings-bottom-nav'),
  },
  ...(route.meta.interfaceScope !== 'operator' && coreAuth.isAuthenticated
    ? [
        {
          value: 'admin-profile-preferences',
          label: t('coreProfile.preferences'),
          to: { name: 'admin-profile-preferences' },
        },
      ]
    : []),
  ...(route.meta.interfaceScope === 'operator' ? [] : personalLinks.value).map(
    ({ routeName, label, to }) => ({
      value: routeName,
      label,
      to,
    }),
  ),
]);

const active = computed(() => String(route.meta.interfaceSection ?? route.name ?? 'settings'));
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
    :label="$t('nav.interfaceSettings')"
    :index-to="destination('settings')"
    :width="route.meta.interfaceSection ? 'narrow' : 'standard'"
    :title-class="active === 'privacy' ? 'privacy__title' : undefined"
  >
    <RouterView />
  </AppSettingsPage>
</template>
