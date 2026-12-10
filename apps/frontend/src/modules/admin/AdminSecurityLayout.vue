<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';

const route = useRoute();
const { t } = useI18n();

const items = computed<AppTabItem[]>(() => [
  {
    value: 'admin-security',
    label: t('security.passwordTitle'),
    to: { name: 'admin-security' },
  },
  {
    value: 'admin-security-mfa',
    label: t('security.mfaTitle'),
    to: { name: 'admin-security-mfa' },
  },
  {
    value: 'admin-security-sessions',
    label: t('coreSecurity.sessionsTitle'),
    to: { name: 'admin-security-sessions' },
  },
  {
    value: 'admin-security-passkeys',
    label: t('coreCredentials.passkeysTitle'),
    to: { name: 'admin-security-passkeys' },
  },
  {
    value: 'admin-security-identities',
    label: t('coreCredentials.identitiesTitle'),
    to: { name: 'admin-security-identities' },
  },
]);

const active = computed(() => String(route.name ?? 'admin-security'));
</script>

<template>
  <AppSettingsPage
    class="core-security"
    :title="$t('admin.security')"
    title-visually-hidden
    :active="active"
    :items="items"
    :label="$t('admin.security')"
  >
    <RouterView />
  </AppSettingsPage>
</template>
