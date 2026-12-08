<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { useEducationI18n } from '../i18n';

defineProps<{
  open: boolean;
  path: string;
  busy: boolean;
}>();
const emit = defineEmits<{
  'update:open': [value: boolean];
  'update:path': [value: string];
  submit: [];
}>();
const { t } = useEducationI18n();
</script>

<template>
  <AppDialog
    :model-value="open"
    :title="t('education.renameFile')"
    @update:model-value="(value) => emit('update:open', value)"
  >
    <form
      class="edu-dialog-form"
      @submit.prevent="emit('submit')"
    >
      <AppInput
        id="rename-file-path"
        :model-value="path"
        :label="t('education.newFilePath')"
        maxlength="500"
        required
        @update:model-value="(value) => emit('update:path', String(value))"
      />
      <div class="edu-form-actions">
        <AppButton
          leading-icon="check"
          type="submit"
          :disabled="busy"
          variant="primary"
        >
          {{ t('education.save') }}
        </AppButton>
        <AppButton
          type="button"
          :disabled="busy"
          @click="emit('update:open', false)"
          variant="soft"
        >
          {{ t('education.cancel') }}
        </AppButton>
      </div>
    </form>
  </AppDialog>
</template>

<style scoped>
.edu-dialog-form {
  display: grid;
  gap: var(--space-16);
}
</style>
