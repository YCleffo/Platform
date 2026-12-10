<script setup lang="ts">
import ThemePreferenceField from '@/app/appearance/ThemePreferenceField.vue';
import { LOCALE_NATIVE_NAMES, type SupportedLocale } from '@/shared/i18n';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';

defineProps<{ locale: string }>();
const emit = defineEmits<{
  'update:locale': [value: SupportedLocale];
}>();

const languageOptions = [
  { value: 'ru', label: LOCALE_NATIVE_NAMES.ru },
  { value: 'en', label: LOCALE_NATIVE_NAMES.en },
] as const;

function chooseLanguage(value: string | string[]): void {
  if (value === 'en' || value === 'ru') emit('update:locale', value);
}
</script>

<template>
  <AppSettingsSection :title="$t('appearance.colorLanguage')">
    <ThemePreferenceField class="appearance-theme__choices" />
    <AppSettingsRow
      :label="$t('appearance.language')"
      label-for="appearance-language"
      control-width="full"
    >
      <AppDropdown
        id="appearance-language"
        :model-value="locale"
        :label="$t('appearance.language')"
        :options="languageOptions"
        @update:model-value="chooseLanguage"
      />
    </AppSettingsRow>
  </AppSettingsSection>
</template>

<style scoped>
.appearance-theme__choices {
  margin-bottom: var(--space-12);
}
</style>
