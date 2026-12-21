<script setup lang="ts">
import { computed, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { personLabel } from '@/shared/formatting/person';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationI18n } from './i18n';
import { useEducationFeedback } from './resources';
import { useStudentChoices } from './useStudentChoices';
import { useEducationWorkspace } from './workspace';

const props = defineProps<{
  id?: string;
  label: string;
  groupId?: string | null;
  allLabel?: string;
  /** Additional participants from authorized history, only for read-only filters. */
  historical?: readonly { id: string; name: string }[];
  disabled?: boolean;
  clearable?: boolean;
  multiple?: boolean;
}>();
const model = defineModel<string | string[]>({ required: true });
const workspace = useEducationWorkspace();
watch(
  [coreAdminSessionEpoch, () => workspace.organizationId],
  () => {
    if (model.value.length) model.value = props.multiple ? [] : '';
  },
  { flush: 'sync' },
);
const { t } = useEducationI18n();
const { stateError } = useEducationFeedback();
const { scope, search, students, loading, error, refresh, hasMore, loadMore } = useStudentChoices(
  () => props.groupId,
);
const options = computed(() => {
  const term = search.value.trim().toLocaleLowerCase();
  const labels = new Map<string, string>();
  if (props.allLabel && !term) labels.set('', props.allLabel);
  for (const student of students.value) labels.set(student.id, personLabel(student.name));
  if (!error.value) {
    for (const { id, name } of props.historical ?? []) {
      if (labels.has(id)) continue;
      if (!term || name.toLocaleLowerCase().includes(term) || id.toLowerCase().includes(term)) {
        labels.set(id, personLabel(name));
      }
    }
  }
  return Array.from(labels, ([value, label]) => ({ value, label }));
});
const more = computed(() => {
  if (loading.value) return { label: t('education.loading'), disabled: true };
  if (hasMore.value && !error.value) return { label: t('education.loadMore') };
  return undefined;
});
</script>

<template>
  <div class="app-field-stack">
    <AppDropdown
      :id="id"
      :key="scope"
      v-model="model"
      :label="label"
      :placeholder="typeof model === 'string' && model ? personLabel(null) : allLabel"
      show-label
      :multiple="multiple"
      :clearable="clearable"
      :disabled="disabled"
      :options="options"
      searchable="remote"
      :search-max-length="160"
      :more="more"
      @search="search = $event"
      @more="loadMore"
    />
    <AppContentState
      v-if="error"
      v-bind="stateError(error)"
      compact
      retry
      @retry="refresh"
    />
  </div>
</template>
