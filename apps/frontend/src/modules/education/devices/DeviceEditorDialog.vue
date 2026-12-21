<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import ClassroomPicker from './ClassroomPicker.vue';
import { useEducationI18n } from '../i18n';
import type { ClassroomSelection } from './api';

const props = defineProps<{
  open: boolean;
  editing?: boolean;
  busy: boolean;
  error: string;
  submitDisabled?: boolean;
}>();
const emit = defineEmits<{ close: []; submit: [] }>();
const { t } = useEducationI18n();

const number = defineModel<string>('number', { required: true });
const name = defineModel<string>('name', { required: true });
const classroom = defineModel<ClassroomSelection | null>('classroom', { required: true });
const current = computed(() => [number.value, name.value, classroom.value?.id]);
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
</script>

<template>
  <AppFormDialog
    :model-value="open"
    :title="t(editing ? 'education.editDevice' : 'education.addDevice')"
    :confirm-close="dirty"
    @update:model-value="emit('close')"
    :action-error="error"
    :submitting="busy"
    :submit-disabled="submitDisabled"
    @submit="emit('submit')"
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
    <ClassroomPicker
      :id="`${fieldId}-classroom`"
      v-model="classroom"
      :empty-label="t('education.noClassroom')"
      :disabled="busy"
    />
  </AppFormDialog>
</template>
