<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { useEducationI18n } from '../i18n';
import type { DeviceClassroom } from './api';

defineProps<{ classrooms: DeviceClassroom[]; busy: boolean; error: string }>();
const emit = defineEmits<{ submit: []; cancel: [] }>();
const { t } = useEducationI18n();

const number = defineModel<string>('number', { required: true });
const name = defineModel<string>('name', { required: true });
const classroomId = defineModel<string>('classroomId', { required: true });
</script>

<template>
  <AppCard
    class="edu-form"
    @submit.prevent="emit('submit')"
    as="form"
  >
    <h3>{{ t('education.addDevice') }}</h3>
    <div class="edu-form-actions">
      <AppInput
        id="education-device-number"
        v-model="number"
        :label="t('education.deviceNumber')"
        maxlength="40"
        required
      />
      <AppInput
        id="education-device-name"
        v-model="name"
        :label="t('education.deviceName')"
        maxlength="160"
      />
      <AppDropdown
        id="education-device-classroom"
        v-model="classroomId"
        :label="t('education.classroom')"
        show-label
        :options="[
          { value: '', label: t('education.noClassroom') },
          ...classrooms.map((classroom) => ({ value: classroom.id, label: classroom.name })),
        ]"
      />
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
        @click="emit('cancel')"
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
  </AppCard>
</template>
