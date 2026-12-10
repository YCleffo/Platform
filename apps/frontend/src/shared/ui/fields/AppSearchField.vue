<script setup lang="ts">
import { ref } from 'vue';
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
    showLabel?: boolean;
    size?: 's' | 'm' | 'l';
    disabled?: boolean;
    loading?: boolean;
  }>(),
  {
    placeholder: undefined,
    showLabel: false,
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
const field = ref<InstanceType<typeof AppInput> | null>(null);

function onInput(value: string | number): void {
  emit('update:modelValue', value === undefined || value === null ? '' : String(value));
}

function clear(): void {
  field.value?.focus({ preventScroll: true });
  emit('update:modelValue', '');
  emit('clear');
}
</script>

<template>
  <AppInput
    ref="field"
    :id="id"
    :model-value="modelValue"
    :label="label"
    :placeholder="placeholder ?? (showLabel ? undefined : label)"
    type="search"
    :size="size"
    :disabled="disabled"
    :hide-label="!showLabel"
    @update:model-value="onInput"
    @keydown.enter="emit('submit')"
  >
    <template #leading>
      <Search
        :size="16"
        aria-hidden="true"
      />
    </template>
    <template #trailing>
      <AppIconButton
        v-if="modelValue && !disabled && !loading"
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
