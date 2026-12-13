<script setup lang="ts">
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from '../resources';
import { computed, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import { useEducationI18n } from '../i18n';
import { useStudentChoices } from '../useStudentChoices';
import type { DeviceDetail } from './api';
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
const { t } = useEducationI18n();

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
    ? `${t('education.assignStudent')}: ${props.device.number} (${props.device.name})`
    : t('education.assignStudent'),
);
</script>

<template>
  <AppDialog
    :model-value="open"
    :title="title"
    :description="t('education.assignHint')"
    size="l"
    @update:model-value="emit('close')"
  >
    <div class="edu-dialog-stack">
      <AppSearchField
        id="roster-search"
        v-model="search"
        :label="t('education.searchStudents')"
        :disabled="busy"
        show-label
        maxlength="160"
      />
      <AppContentState
        :loading="loading && !students.length"
        v-bind="stateError(rosterError)"
        :empty="students.length || hasMore ? undefined : t('education.noPeople')"
        :search-empty="
          !students.length && search.trim() ? t('education.noSearchResults') : undefined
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
            v-for="student in students"
            :key="student.id"
            type="button"
            :disabled="busy"
            :aria-pressed="studentId === student.id"
            class="edu-roster-item"
            :class="{ 'edu-roster-item--selected': studentId === student.id }"
            @click="studentId = student.id"
          >
            <strong>{{ student.name || student.id }}</strong>
            <span class="app-secondary-text">{{ student.id.slice(0, 8) }}</span>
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
      <div class="app-inline-actions">
        <AppButton
          type="button"
          :disabled="busy || detailLoading || !assignAllowed || !studentId"
          @click="emit('assign', studentId)"
          variant="primary"
        >
          {{ t('education.startPreparation') }}
        </AppButton>
        <AppButton
          type="button"
          :disabled="busy"
          @click="emit('close')"
          variant="soft"
        >
          {{ t('education.cancel') }}
        </AppButton>
      </div>
      <p
        v-if="error || (!detailLoading && !assignAllowed)"
        class="app-feedback-error"
        role="alert"
      >
        {{ error || t('education.deviceReadinessChanged') }}
      </p>
    </div>
  </AppDialog>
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

.edu-dialog-stack {
  display: grid;
  gap: var(--space-16);
}
</style>
