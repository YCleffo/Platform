<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { useEducationI18n } from '../i18n';
import type { DeviceClassroom } from './api';

const props = defineProps<{
  open: boolean;
  editing?: boolean;
  classrooms: DeviceClassroom[];
  busy: boolean;
  error: string;
  submitDisabled?: boolean;
}>();
const emit = defineEmits<{ close: []; submit: [] }>();
const { t } = useEducationI18n();

const number = defineModel<string>('number', { required: true });
const name = defineModel<string>('name', { required: true });
const classroomId = defineModel<string>('classroomId', { required: true });
const current = computed(() => [number.value, name.value, classroomId.value]);
const initial = ref(current.value);
watch(
  () => props.open,
  (open) => {
    if (open) initial.value = current.value;
  },
  { immediate: true },
);
const dirty = computed(() => current.value.some((value, index) => value !== initial.value[index]));
const fieldId = computed(() => (props.editing ? 'edit-device' : 'education-device'));
const classrooms = computed(() => [
  { value: '', label: t('education.noClassroom') },
  ...props.classrooms.map((classroom) => ({ value: classroom.id, label: classroom.name })),
]);
</script>

<template>
  <AppDialog
    :model-value="open"
    :title="t(editing ? 'education.editDevice' : 'education.addDevice')"
    :persistent="busy"
    :confirm-close="dirty"
    @update:model-value="emit('close')"
  >
    <template #default="{ requestClose }">
      <AppFormPage
        :action-error="error"
        :submitting="busy"
        :submit-disabled="submitDisabled"
        width="full"
        @submit="emit('submit')"
        @cancel="requestClose"
      >
        <AppInput
          :id="`${fieldId}-number`"
          v-model="number"
          :label="t('education.deviceNumber')"
          maxlength="40"
          required
        />
        <AppInput
          :id="`${fieldId}-name`"
          v-model="name"
          :label="t('education.deviceName')"
          maxlength="160"
        />
        <AppDropdown
          :id="`${fieldId}-classroom`"
          v-model="classroomId"
          :label="t('education.classroom')"
          show-label
          :options="classrooms"
        />
      </AppFormPage>
    </template>
  </AppDialog>
</template>
