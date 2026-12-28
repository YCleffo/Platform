<script setup lang="ts">
import { computed, useId } from 'vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppFormDialog from './AppFormDialog.vue';

const props = defineProps<{
  title: string;
  label: string;
  submitLabel?: string;
  maxlength?: number;
  busy?: boolean;
  allowEmpty?: boolean;
  submitDisabled?: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });
const name = defineModel<string>({ required: true });
const emit = defineEmits<{ submit: [value: string] }>();

const formId = `name-form-${useId()}`;
const trimmedName = computed(() => name.value.trim());
const canSubmit = computed(
  () => !props.submitDisabled && (props.allowEmpty || trimmedName.value.length > 0),
);

function submit(): void {
  if (open.value && !props.busy && canSubmit.value) emit('submit', trimmedName.value);
}
</script>

<template>
  <AppFormDialog
    v-model="open"
    :id="formId"
    :title="title"
    :submitting="busy"
    :submit-disabled="!canSubmit"
    :submit-label="submitLabel"
    size="s"
    @submit="submit"
  >
    <AppInput
      :id="`${formId}-input`"
      v-model="name"
      :label="label"
      :maxlength="maxlength"
      :readonly="busy"
      autofocus
      :required="!allowEmpty"
    />
  </AppFormDialog>
</template>
