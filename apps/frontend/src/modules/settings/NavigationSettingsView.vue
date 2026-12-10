<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { useAppearance } from '@/app/appearance';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';

const { t } = useI18n();
const { appearance, updateAppearance } = useAppearance();
const options = [
  { key: 'mobileNavLabel', id: 'settings-mobile-nav-label' },
  { key: 'menuShortcutHints', id: 'settings-menu-shortcut-hints' },
  { key: 'shortcutRecordingHint', id: 'settings-shortcut-recording-hint' },
  { key: 'noteRules', id: 'settings-note-rules' },
] as const;
</script>

<template>
  <AppSettingsSection :title="t('navigationPreferences.title')">
    <AppSettingsRow
      v-for="option in options"
      :key="option.key"
      :label="t(`navigationPreferences.${option.key}`)"
      :label-for="option.id"
      :help="t(`navigationPreferences.${option.key}Help`)"
    >
      <template #default="{ describedBy }">
        <AppSwitch
          :id="option.id"
          :label="t(`navigationPreferences.${option.key}`)"
          :model-value="appearance[option.key]"
          :show-label="false"
          :aria-describedby="describedBy"
          @update:model-value="updateAppearance({ [option.key]: $event })"
        />
      </template>
    </AppSettingsRow>
  </AppSettingsSection>
</template>
