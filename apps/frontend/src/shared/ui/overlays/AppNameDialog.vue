<script setup lang="ts">
import { computed, useId } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDialog from './AppDialog.vue';

const props = defineProps<{
  title: string;
  label: string;
  submitLabel?: string;
  maxlength?: number;
  busy?: boolean;
  allowEmpty?: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });
const name = defineModel<string>({ required: true });
const emit = defineEmits<{ submit: [value: string] }>();

const formId = `name-form-${useId()}`;
const trimmedName = computed(() => name.value.trim());
const canSubmit = computed(() => props.allowEmpty || trimmedName.value.length > 0);

function submit(): void {
  if (open.value && !props.busy && canSubmit.value) emit('submit', trimmedName.value);
}
</script>

<template>
  <AppDialog
    v-model="open"
    :title="title"
    :persistent="busy"
    size="s"
  >
    <form
      :id="formId"
      :aria-busy="busy || undefined"
      @submit.prevent="submit"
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
    </form>
    <template #footer>
      <AppButton
        variant="ghost"
        :disabled="busy"
        @click="open = false"
      >
        {{ $t('common.cancel') }}
      </AppButton>
      <AppButton
        leading-icon="check"
        type="submit"
        :form="formId"
        :disabled="!canSubmit"
        :loading="busy"
      >
        {{ submitLabel ?? $t('common.save') }}
      </AppButton>
    </template>
  </AppDialog>
</template>
