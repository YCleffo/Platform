<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from '../resources';
import { computed, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import { formatNumber } from '@/shared/formatting/number';
import { useEducationI18n } from '../i18n';
import { useStudentChoices } from '../useStudentChoices';
import type { DeviceDetail } from './api';
import { deviceTitle } from './deviceActionLabels';
const { stateError } = useEducationFeedback();

const props = defineProps<{
  open: boolean;
  device: DeviceDetail | null;
  busy: boolean;
  detailLoading: boolean;
  assignAllowed: boolean;
  error: string;
}>();
const emit = defineEmits<{ close: []; assign: [studentId: string] }>();
const { t, locale } = useEducationI18n();

const {
  search,
  students,
  loading,
  error: rosterError,
  refresh,
  loadMore,
  hasMore,
} = useStudentChoices(undefined, () => props.open);
const studentId = ref('');
watch([students, () => props.device?.id], ([rows, deviceId], [, previousId]) => {
  if (deviceId !== previousId || !rows.some((student) => student.id === studentId.value))
    studentId.value = '';
});

const title = computed(() =>
  props.device
    ? `${t('education.assignStudent')} · ${deviceTitle(props.device, t)}`
    : t('education.assignStudent'),
);
</script>

<template>
  <AppFormDialog
    :model-value="open"
    :persistent="false"
    :submitting="busy"
    :submit-disabled="detailLoading || !assignAllowed || !studentId"
    :submit-label="t('education.startPreparation')"
    :cancel-label="t('education.cancel')"
    :action-error="
      error || (!detailLoading && !assignAllowed ? t('education.deviceReadinessChanged') : null)
    "
    @submit="emit('assign', studentId)"
    :title="title"
    :description="t('education.assignHint')"
    size="l"
    @update:model-value="emit('close')"
  >
    <AppSearchField
      id="roster-search"
      v-model="search"
      :label="t('education.searchStudents')"
      :disabled="busy"
      show-label
      maxlength="160"
      @keydown.enter.prevent
    />
    <AppContentState
      :loading="loading && !students.length"
      v-bind="stateError(rosterError)"
      :empty="students.length || hasMore ? undefined : t('education.noPeople')"
      :search-empty="
        !students.length && !hasMore && search.trim() ? t('education.noSearchResults') : undefined
      "
      :allow-global-search="false"
      compact
      retry
      @clear-search="search = ''"
      @retry="refresh"
    />
    <AppScrollArea
      v-if="students.length"
      v-slot="{ viewport }"
      overlay
    >
      <div
        v-bind="viewport"
        class="edu-roster-list"
      >
        <button
          v-for="(student, index) in students"
          :key="student.id"
          type="button"
          :disabled="busy"
          :aria-pressed="studentId === student.id"
          class="edu-roster-item"
          :class="{ 'edu-roster-item--selected': studentId === student.id }"
          @click="studentId = student.id"
        >
          <strong>{{ personLabel(student.name) }}</strong>
          <span class="app-secondary-text">{{ formatNumber(index + 1, locale) }}</span>
        </button>
      </div>
    </AppScrollArea>
    <AppButton
      v-if="hasMore && !rosterError"
      type="button"
      variant="soft"
      :disabled="busy || loading"
      :loading="loading"
      @click="loadMore"
    >
      {{ t('education.loadMore') }}
    </AppButton>
  </AppFormDialog>
</template>

<style scoped>
.edu-roster-list {
  max-height: 220px;
  border: var(--control-stroke) solid var(--border);
  margin: var(--space-12) 0;
}

.edu-roster-item {
  width: 100%;
  padding: var(--space-8) var(--space-12);
  display: flex;
  justify-content: space-between;
  gap: var(--space-8);
  cursor: pointer;
  border: 0;
  border-bottom: var(--control-stroke) solid var(--border);
  background: transparent;
  color: var(--text-1);
  font: inherit;
  text-align: left;
}

.edu-roster-item:hover {
  background: var(--surface-2);
}

.edu-roster-item--selected {
  background: var(--surface-2);
  box-shadow: inset var(--control-stroke-strong) 0 0 var(--focus-border);
}
</style>
