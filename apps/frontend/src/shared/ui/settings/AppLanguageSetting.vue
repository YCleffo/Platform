<script setup lang="ts">
import { computed } from 'vue';
import { LOCALE_NATIVE_NAMES, SUPPORTED_LOCALES, type SupportedLocale } from '@/shared/i18n';
import AppDropdown from '../fields/AppDropdown.vue';
import AppSettingsRow from './AppSettingsRow.vue';

const props = defineProps<{
  id: string;
  label: string;
  defaultLabel?: string;
  regionalTags?: boolean;
  retainedValue?: string | null;
  disabled?: boolean;
}>();
const model = defineModel<string | null>({ required: true });
const defaultValue = 'default';
const localeTags = { en: 'en-US', ru: 'ru-RU' } satisfies Record<SupportedLocale, string>;
const languages = [...SUPPORTED_LOCALES].reverse();
const options = computed(() => {
  const choices = languages.map<{ value: string; label: string }>((language) => ({
    value: props.regionalTags ? localeTags[language] : language,
    label: LOCALE_NATIVE_NAMES[language],
  }));
  if (props.defaultLabel) choices.unshift({ value: defaultValue, label: props.defaultLabel });
  const retainedValue = props.retainedValue ?? model.value;
  if (retainedValue && !choices.some(({ value }) => value === retainedValue)) {
    choices.push({ value: retainedValue, label: retainedValue });
  }
  return choices;
});

function select(value: string | string[]): void {
  if (typeof value !== 'string') return;
  model.value = value === defaultValue ? null : value;
}
</script>

<template>
  <AppSettingsRow
    :label="label"
    :label-for="id"
    control-width="full"
  >
    <AppDropdown
      :id="id"
      :model-value="model ?? defaultValue"
      :label="label"
      :options="options"
      :disabled="disabled"
      @update:model-value="select"
    />
  </AppSettingsRow>
</template>
