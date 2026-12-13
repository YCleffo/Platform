<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { computed, onScopeDispose, ref, watch } from 'vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import type { Group, GroupFilters } from './educationTypes';
import { educationApi } from './api';
import { useEducationFeedback, useEducationResource } from './resources';
import { useEducationWorkspace } from './workspace';
import { useEducationI18n } from './i18n';
const { stateError } = useEducationFeedback();

const props = withDefaults(
  defineProps<{
    id: string;
    label: string;
    disabled?: boolean;
    activeOnly?: boolean;
    clearable?: boolean;
    excludeId?: string;
    sameOwnerAs?: string;
    studentId?: string;
  }>(),
  { activeOnly: true },
);
const model = defineModel<string>({ required: true });
const emit = defineEmits<{ 'update:selection': [value: Group | null] }>();
const workspace = useEducationWorkspace();
const { t, students } = useEducationI18n();
const input = ref('');
const search = ref('');
const offset = ref(0);
let timer: ReturnType<typeof setTimeout> | undefined;
const filters = computed<GroupFilters>(() => ({
  activeOnly: props.activeOnly !== false,
  excludeId: props.excludeId,
  sameOwnerAs: props.sameOwnerAs,
  studentId: props.studentId,
}));
function applySearch(): void {
  clearTimeout(timer);
  offset.value = 0;
  search.value = [...input.value.trim()].slice(0, 160).join('');
}
watch(input, () => {
  clearTimeout(timer);
  timer = setTimeout(applySearch, 250);
});
onScopeDispose(() => clearTimeout(timer));
watch(
  [filters, () => workspace.revision],
  () => {
    input.value = '';
    applySearch();
  },
  { flush: 'sync' },
);

const page = useEducationResource(
  async (org, signal) => {
    const q = search.value;
    const pageOffset = offset.value;
    const currentFilters = filters.value;
    const items = await educationApi.groups(org, pageOffset, signal, { ...currentFilters, q });
    return { q, pageOffset, filters: currentFilters, items };
  },
  [search, offset, filters],
);
const pageItems = computed(() => {
  const value = page.data.value;
  return value?.q === search.value &&
    value.pageOffset === offset.value &&
    value.filters === filters.value
    ? value.items
    : null;
});
const selection = useEducationResource(
  async (org, signal) => {
    const id = model.value;
    const currentFilters = filters.value;
    if (!id) return null;
    const group =
      pageItems.value?.items.find((item) => item.id === id) ??
      (await educationApi.groups(org, 0, signal, { ...currentFilters, id })).items[0] ??
      null;
    return { id, filters: currentFilters, group };
  },
  [model, filters],
);
const selected = computed(() => {
  const value = selection.data.value;
  return value?.id === model.value && value.filters === filters.value ? value.group : null;
});
watch(selected, (value) => emit('update:selection', value), { immediate: true, flush: 'sync' });
const options = computed(() => {
  const items = pageItems.value?.items ?? [];
  const chosen = selected.value;
  const visible =
    chosen && !items.some((item) => item.id === chosen.id) ? [chosen, ...items] : items;
  return visible.map((group) => ({
    value: group.id,
    label: `${group.name} · ${group.id.slice(-12)}`,
    description: group.archivedAt
      ? t('education.archived')
      : group.studentCount === undefined
        ? undefined
        : students(group.studentCount),
  }));
});
const invalid = computed(
  () => !!model.value && !!selection.data.value && !selected.value && !selection.loading.value,
);
</script>

<template>
  <div class="app-field-stack">
    <AppSearchField
      :id="`${id}-search`"
      v-model="input"
      :label="t('education.searchGroups')"
      :disabled="disabled"
      :loading="page.loading.value"
      @clear="applySearch"
      @keydown.enter.prevent
      @submit="applySearch"
    />
    <AppDropdown
      :id="id"
      v-model="model"
      :label="label"
      :placeholder="t('education.chooseGroup')"
      :options="options"
      :disabled="disabled || (!options.length && !model)"
      :clearable="clearable"
      :invalid="invalid"
      :searchable="false"
      show-label
    />
    <AppContentState
      v-if="page.loading.value || page.error.value"
      :loading="page.loading.value"
      v-bind="stateError(page.error.value)"
      loading-variant="list"
      retry
      @retry="page.refresh"
    />
    <AppContentState
      v-else-if="selection.error.value"
      v-bind="stateError(selection.error.value)"
      retry
      @retry="selection.refresh"
    />
    <p
      v-else-if="invalid"
      class="app-secondary-text"
      role="status"
    >
      {{ t('education.groupSelectionUnavailable') }}
    </p>
    <p
      v-else-if="pageItems && !pageItems.items.length"
      class="app-secondary-text"
      role="status"
    >
      {{ t(search ? 'education.noMatchingGroups' : 'education.noGroups') }}
    </p>
    <AppPagination
      v-if="pageItems"
      mode="offset"
      :label="label"
      :offset="offset"
      :limit="pageItems.limit"
      :next-offset="pageItems.nextOffset"
      :loading="page.loading.value"
      @update:offset="offset = $event"
    />
  </div>
</template>
