<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppInput from './AppInput.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { Search, X } from '@/shared/ui/icons';

withDefaults(
  defineProps<{
    id: string;
    label: string;
    modelValue: string;
    placeholder?: string;
    size?: 's' | 'm' | 'l';
    disabled?: boolean;
    loading?: boolean;
  }>(),
  {
    placeholder: undefined,
    size: 'm',
    disabled: false,
    loading: false,
  },
);

const emit = defineEmits<{
  'update:modelValue': [value: string];
  clear: [];
  submit: [];
}>();

const { t } = useI18n();

function onInput(value: string | number): void {
  emit('update:modelValue', value === undefined || value === null ? '' : String(value));
}

function clear(): void {
  emit('update:modelValue', '');
  emit('clear');
}
</script>

<template>
  <AppInput
    :id="id"
    :model-value="modelValue"
    :label="label"
    :placeholder="placeholder ?? label"
    type="search"
    :size="size"
    :disabled="disabled"
    hide-label
    @update:model-value="onInput"
    @keydown.enter="emit('submit')"
  >
    <template #leading>
      <Search
        :size="16"
        aria-hidden="true"
      />
    </template>
    <template
      v-if="modelValue && !disabled && !loading"
      #trailing
    >
      <AppIconButton
        :label="t('common.clear')"
        size="s"
        @click.stop="clear"
      >
        <X
          :size="16"
          aria-hidden="true"
        />
      </AppIconButton>
    </template>
  </AppInput>
</template>
