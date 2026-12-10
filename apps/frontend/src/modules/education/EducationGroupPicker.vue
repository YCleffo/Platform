<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { educationApi, type Group, type GroupFilters } from './api';
import { useEducationResource } from './resources';
import { useEducationWorkspace } from './workspace';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';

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
  <div class="edu-form">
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
    <EducationState
      v-if="page.loading.value || page.error.value"
      :loading="page.loading.value"
      :error="page.error.value"
      variant="list"
      @retry="page.refresh"
    />
    <EducationState
      v-else-if="selection.error.value"
      :error="selection.error.value"
      @retry="selection.refresh"
    />
    <p
      v-else-if="invalid"
      class="edu-subtle"
      role="status"
    >
      {{ t('education.groupSelectionUnavailable') }}
    </p>
    <p
      v-else-if="pageItems && !pageItems.items.length"
      class="edu-subtle"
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
      :has-more="pageItems.nextOffset !== null"
      @prev="offset = Math.max(0, offset - pageItems.limit)"
      @next="offset = pageItems.nextOffset ?? offset"
    />
  </div>
</template>
