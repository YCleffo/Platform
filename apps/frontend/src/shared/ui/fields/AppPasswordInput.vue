<script setup lang="ts">
import { ref } from 'vue';
import { Eye, EyeOff } from '@/shared/ui/icons';
import AppInput from './AppInput.vue';
import AppIconButton from '../actions/AppIconButton.vue';

interface Props {
  id: string;
  label?: string;
  placeholder?: string;
  autocomplete?: string;
  error?: string;
  hint?: string;
  required?: boolean;
  disabled?: boolean;
  size?: 'm' | 'l';
}

withDefaults(defineProps<Props>(), {
  label: undefined,
  placeholder: undefined,
  autocomplete: undefined,
  error: undefined,
  hint: undefined,
  required: false,
  disabled: false,
});

const model = defineModel<string>({ default: '' });

const visible = ref(false);
const input = ref<InstanceType<typeof AppInput> | null>(null);
defineExpose({ focus: (options?: FocusOptions) => input.value?.focus(options) });
</script>

<template>
  <AppInput
    ref="input"
    :id="id"
    v-model="model"
    :type="visible ? 'text' : 'password'"
    :label="label"
    :placeholder="placeholder"
    :autocomplete="autocomplete"
    :error="error"
    :hint="hint"
    :required="required"
    :disabled="disabled"
    :size="size"
  >
    <template #trailing>
      <AppIconButton
        size="s"
        :tooltip="false"
        :disabled="disabled"
        :aria-controls="id"
        :label="visible ? $t('common.hidePassword') : $t('common.showPassword')"
        @click="visible = !visible"
      >
        <EyeOff
          v-if="visible"
          size="var(--icon-control)"
          aria-hidden="true"
        />
        <Eye
          v-else
          size="var(--icon-control)"
          aria-hidden="true"
        />
      </AppIconButton>
    </template>
  </AppInput>
</template>
