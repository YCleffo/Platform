<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { useEducationI18n } from '../i18n';
import { useEducationFeedback } from '../resources';
import { useEducationChoices } from '../useEducationChoices';
import { deviceApi, type ClassroomSelection, type DeviceClassroom } from './api';

const props = defineProps<{ id: string; emptyLabel: string; disabled?: boolean }>();
const current = defineModel<ClassroomSelection | null>({ required: true });
const open = ref(false);
const { t } = useEducationI18n();
const { issue } = useEducationFeedback();
const searchLimit = 80;
const { scope, items, search, hasMore, loading, error, refresh, loadMore } =
  useEducationChoices<DeviceClassroom>(
    (org, offset, signal, term) => deviceApi.classrooms(org, signal, offset, term),
    { enabled: () => open.value, searchLimit },
  );
watch(
  scope,
  () => {
    open.value = false;
    current.value = null;
  },
  { flush: 'sync' },
);
const selection = computed({
  get: () => current.value?.id ?? '',
  set: (id: string) => {
    const room = items.value.find((row) => row.id === id);
    if (!id) current.value = null;
    else if (room) current.value = { id, name: room.name };
  },
});
const options = computed(() => {
  const rows = open.value ? items.value : current.value ? [current.value] : [];
  const result = rows.map(({ id, name }) => ({ value: id, label: name }));
  if (!search.value.trim()) result.unshift({ value: '', label: props.emptyLabel });
  return result;
});
const more = computed(() => {
  if (loading.value) return { label: t('education.loading'), disabled: true };
  if (error.value) return { label: t('education.retry'), description: issue(error.value) };
  return hasMore.value ? { label: t('education.loadMore') } : undefined;
});
</script>

<template>
  <AppDropdown
    :id="id"
    :key="scope"
    v-model="selection"
    v-model:open="open"
    :label="t('education.classroom')"
    :disabled="disabled"
    show-label
    :options="options"
    searchable="remote"
    :search-max-length="searchLimit"
    :more="more"
    @search="search = $event"
    @more="error ? refresh() : loadMore()"
  />
</template>
