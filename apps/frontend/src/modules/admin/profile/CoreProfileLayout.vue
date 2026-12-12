<script setup lang="ts">
import { computed } from 'vue';
import { RouterView, useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';

const route = useRoute();
const { t } = useI18n();

const items = computed<AppTabItem[]>(() => [
  {
    value: 'admin-profile',
    label: t('coreProfile.personal'),
    to: { name: 'admin-profile' },
  },
  {
    value: 'admin-profile-preferences',
    label: t('coreProfile.preferences'),
    to: { name: 'admin-profile-preferences' },
  },
  {
    value: 'admin-profile-privacy',
    label: t('corePrivacy.title'),
    to: { name: 'admin-profile-privacy' },
  },
  {
    value: 'admin-profile-consents',
    label: t('coreProfile.consents'),
    to: { name: 'admin-profile-consents' },
  },
]);

const active = computed(() => {
  const name = String(route.name ?? 'admin-profile');
  return name.startsWith('admin-profile-privacy') ? 'admin-profile-privacy' : name;
});
</script>

<template>
  <AppSettingsPage
    class="core-profile-layout"
    :title="$t('coreProfile.title')"
    :active="active"
    :items="items"
    :label="$t('coreProfile.title')"
  >
    <RouterView />
  </AppSettingsPage>
</template>
