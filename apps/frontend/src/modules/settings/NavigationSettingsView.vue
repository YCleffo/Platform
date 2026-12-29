<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { useAppearance } from '@/app/appearance';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsSwitchRow from '@/shared/ui/settings/AppSettingsSwitchRow.vue';

const { t } = useI18n();
const { appearance, updateAppearance } = useAppearance();
const options = [
  { key: 'mobileNavLabel', id: 'settings-mobile-nav-label' },
  { key: 'mobilePageSwipe', id: 'settings-mobile-page-swipe' },
  { key: 'menuShortcutHints', id: 'settings-menu-shortcut-hints' },
] as const;
</script>

<template>
  <AppSettingsSection
    :title="t('navigationPreferences.title')"
    title-visually-hidden
  >
    <AppSettingsSwitchRow
      v-for="option in options"
      :key="option.key"
      :id="option.id"
      :label="t(`navigationPreferences.${option.key}`)"
      :help="t(`navigationPreferences.${option.key}Help`)"
      :model-value="appearance[option.key]"
      @update:model-value="updateAppearance({ [option.key]: $event })"
    />
  </AppSettingsSection>
</template>
