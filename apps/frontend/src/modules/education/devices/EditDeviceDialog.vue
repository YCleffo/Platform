<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { useEducationI18n } from '../i18n';
import type { DeviceClassroom } from './api';

defineProps<{
  open: boolean;
  deviceNumber: string | null;
  classrooms: DeviceClassroom[];
  busy: boolean;
  loading: boolean;
  canEdit: boolean;
  error: string;
}>();
const emit = defineEmits<{ close: []; submit: [] }>();
const { t } = useEducationI18n();

const number = defineModel<string>('number', { required: true });
const name = defineModel<string>('name', { required: true });
const classroomId = defineModel<string>('classroomId', { required: true });
</script>

<template>
  <AppDialog
    :model-value="open"
    :title="t('education.editDevice')"
    :description="deviceNumber ?? undefined"
    @update:model-value="emit('close')"
  >
    <form
      class="edu-dialog-form"
      @submit.prevent="emit('submit')"
    >
      <AppInput
        id="edit-device-number"
        v-model="number"
        :label="t('education.deviceNumber')"
        maxlength="40"
        required
      />
      <AppInput
        id="edit-device-name"
        v-model="name"
        :label="t('education.deviceName')"
        maxlength="160"
      />
      <AppDropdown
        id="edit-device-classroom"
        v-model="classroomId"
        :label="t('education.classroom')"
        :options="[
          { value: '', label: t('education.noClassroom') },
          ...classrooms.map((c) => ({ value: c.id, label: c.name })),
        ]"
        show-label
      />
      <div class="edu-form-actions">
        <AppButton
          leading-icon="check"
          type="submit"
          :disabled="busy || loading || !canEdit"
          variant="primary"
        >
          {{ t('education.save') }}
        </AppButton>
        <AppButton
          type="button"
          @click="emit('close')"
          variant="soft"
        >
          {{ t('education.cancel') }}
        </AppButton>
      </div>
      <p
        v-if="error"
        class="edu-error"
        role="alert"
      >
        {{ error }}
      </p>
    </form>
  </AppDialog>
</template>

<style scoped>
.edu-dialog-form {
  display: grid;
  gap: var(--space-16);
}
</style>
