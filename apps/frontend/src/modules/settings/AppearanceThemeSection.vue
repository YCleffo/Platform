<script setup lang="ts">
import ThemePreferenceField from '@/app/appearance/ThemePreferenceField.vue';
import type { SupportedLocale } from '@/shared/i18n';
import AppLanguageSetting from '@/shared/ui/settings/AppLanguageSetting.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';

defineProps<{ locale: string }>();
const emit = defineEmits<{
  'update:locale': [value: SupportedLocale];
}>();

function chooseLanguage(value: string | null): void {
  if (value === 'en' || value === 'ru') emit('update:locale', value);
}
</script>

<template>
  <AppSettingsSection
    :title="$t('appearance.colorLanguage')"
    title-visually-hidden
  >
    <ThemePreferenceField class="appearance-theme__choices" />
    <AppLanguageSetting
      id="appearance-language"
      :model-value="locale"
      :label="$t('appearance.language')"
      @update:model-value="chooseLanguage"
    />
  </AppSettingsSection>
</template>

<style scoped>
.appearance-theme__choices {
  margin-bottom: var(--space-12);
}
</style>
