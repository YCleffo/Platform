<script setup lang="ts">
import type { Theme } from '@/app/theme';
import type { SupportedLocale } from '@/shared/i18n';
import { LayoutGrid, Moon, Sun } from '@/shared/ui/icons';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';

defineProps<{ theme: Theme; locale: string }>();
const emit = defineEmits<{
  'update:theme': [value: Theme];
  'update:locale': [value: SupportedLocale];
}>();

const themes = [
  { value: 'light', icon: Sun },
  { value: 'dark', icon: Moon },
  { value: 'system', icon: LayoutGrid },
] as const;
const languageOptions = [
  { value: 'ru', label: 'Русский' },
  { value: 'en', label: 'English' },
] as const;

function chooseTheme(value: Theme): void {
  emit('update:theme', value);
}
function chooseLanguage(value: string | string[]): void {
  if (value === 'en' || value === 'ru') emit('update:locale', value);
}
</script>

<template>
  <AppCard>
    <h2 class="appearance-section-title">{{ $t('appearance.colorLanguage') }}</h2>
    <fieldset class="appearance-view__fieldset">
      <legend>{{ $t('appearance.theme') }}</legend>
      <div class="appearance-view__choices">
        <label
          v-for="option in themes"
          :key="option.value"
          class="appearance-choice"
          :class="{ 'appearance-choice--selected': theme === option.value }"
        >
          <input
            type="radio"
            name="appearance-theme"
            :value="option.value"
            :checked="theme === option.value"
            @change="chooseTheme(option.value)"
          />
          <component
            :is="option.icon"
            :size="20"
            aria-hidden="true"
          />
          <span>{{ $t(`appearance.theme_${option.value}`) }}</span>
        </label>
      </div>
    </fieldset>
    <label
      class="appearance-view__select-label"
      for="appearance-language"
    >
      {{ $t('appearance.language') }}
    </label>
    <AppDropdown
      id="appearance-language"
      :model-value="locale"
      :label="$t('appearance.language')"
      :options="languageOptions"
      @update:model-value="chooseLanguage"
    />
  </AppCard>
</template>

<style scoped>
.appearance-section-title {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  margin-bottom: var(--space-16);
}
.appearance-view__fieldset {
  border: 0;
  padding: 0;
  margin: 0 0 var(--space-20);
  min-width: 0;
}
.appearance-view__fieldset legend,
.appearance-view__select-label {
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}
.appearance-view__fieldset legend {
  margin-bottom: var(--space-12);
}
.appearance-view__choices {
  display: grid;
  grid-template-columns: repeat(
    auto-fit,
    minmax(min(100%, calc(88px * var(--ui-font-scale))), 1fr)
  );
  gap: var(--gap-s);
}
.appearance-choice {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--gap-s);
  padding: var(--space-12) var(--space-8);
  border: 1px solid var(--border-strong);
  border-radius: var(--radius-control-m);
  cursor: pointer;
  color: var(--text-2);
  min-width: 0;
  text-align: center;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  overflow-wrap: normal;
  hyphens: none;
  transition: var(--theme-transition);
}
.appearance-choice input {
  position: absolute;
  opacity: 0;
  inset: 0;
  margin: 0;
  width: 100%;
  height: 100%;
  cursor: pointer;
}
.appearance-choice:has(:focus-visible) {
  border-color: var(--focus-border);
  transition: var(--theme-transition);
}
.appearance-choice--selected {
  color: var(--accent-text);
  background: var(--accent-soft);
  border-color: var(--accent);
  transition: var(--theme-transition);
}
.appearance-view__select-label {
  display: block;
  margin-bottom: var(--space-8);
}
</style>
