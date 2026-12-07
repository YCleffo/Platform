<script setup lang="ts">
import { computed } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { AppIcon } from '@/shared/ui/icons';
import { useEducationI18n } from '../i18n';
import { deviceStates, type DeviceClassroom } from './api';

const props = defineProps<{ classrooms: DeviceClassroom[]; count: number }>();
const emit = defineEmits<{ reset: []; refresh: [] }>();
const { t } = useEducationI18n();

const selectedClassroomId = defineModel<string>('selectedClassroomId', { required: true });
const selectedStatus = defineModel<string>('selectedStatus', { required: true });
const searchQuery = defineModel<string>('searchQuery', { required: true });

const classroomOptions = computed(() => [
  { value: '', label: t('education.allClassrooms') },
  ...props.classrooms.map((c) => ({ value: c.id, label: c.name })),
]);

const statusOptions = computed(() => [
  { value: '', label: t('education.allStatuses') },
  ...deviceStates.map((value) => ({
    value,
    label: t(`education.device_${value.toLowerCase()}`),
  })),
]);

const hasFilters = computed(
  () => !!selectedClassroomId.value || !!selectedStatus.value || !!searchQuery.value.trim(),
);
</script>

<template>
  <div class="edu-filter-bar">
    <div class="edu-filter-bar__fields">
      <AppDropdown
        id="classroom-filter"
        v-model="selectedClassroomId"
        :label="t('education.classroom')"
        show-label
        :options="classroomOptions"
      />
      <AppDropdown
        id="status-filter"
        v-model="selectedStatus"
        :label="t('education.deviceStatus')"
        show-label
        :options="statusOptions"
      />
      <AppInput
        id="search-filter"
        v-model="searchQuery"
        :label="t('education.searchComputers')"
        maxlength="80"
      />
    </div>
    <div class="edu-filter-bar__actions">
      <p
        class="edu-filter-summary"
        role="status"
      >
        {{ t('education.resultsCount', { count }) }}
      </p>
      <AppButton
        v-if="hasFilters"
        type="button"
        variant="soft"
        icon="close"
        :label="t('education.resetFilters')"
        @click="emit('reset')"
      />
      <AppButton
        :label="t('education.refresh')"
        type="button"
        @click="emit('refresh')"
        variant="ghost"
        tooltip
      >
        <AppIcon
          name="restart"
          :size="18"
        />
      </AppButton>
    </div>
  </div>
</template>
