<script setup lang="ts">
import { computed } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import EducationState from '../EducationState.vue';
import { useEducationI18n } from '../i18n';
import type { DeviceDetail } from './api';

const props = defineProps<{
  open: boolean;
  device: DeviceDetail | null;
  students: { id: string; name?: string }[];
  rosterLoading: boolean;
  rosterError: unknown;
  busy: boolean;
  detailLoading: boolean;
  assignAllowed: boolean;
  error: string;
}>();
const emit = defineEmits<{ close: []; assign: []; retry: [] }>();
const { t } = useEducationI18n();

const search = defineModel<string>('search', { required: true });
const studentId = defineModel<string>('studentId', { required: true });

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
        show-label
        maxlength="80"
      />
      <EducationState
        :loading="rosterLoading"
        :error="rosterError"
        :empty="students.length ? undefined : t('education.noPeople')"
        @retry="emit('retry')"
      />
      <div
        v-if="students.length"
        class="edu-roster-list app-scroll-surface--compact"
      >
        <button
          v-for="student in students"
          :key="student.id"
          type="button"
          :aria-pressed="studentId === student.id"
          class="edu-roster-item"
          :class="{ 'edu-roster-item--selected': studentId === student.id }"
          @click="studentId = student.id"
        >
          <strong>{{ student.name || student.id }}</strong>
          <span class="app-secondary-text">{{ student.id.slice(0, 8) }}</span>
        </button>
      </div>
      <div class="app-inline-actions">
        <AppButton
          type="button"
          :disabled="busy || detailLoading || !assignAllowed || !studentId"
          @click="emit('assign')"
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
  overflow-y: auto;
  border: 1px solid var(--border);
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
  border-bottom: 1px solid var(--border);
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
  box-shadow: inset 2px 0 0 var(--focus-border);
}

.edu-dialog-stack {
  display: grid;
  gap: var(--space-16);
}
</style>
