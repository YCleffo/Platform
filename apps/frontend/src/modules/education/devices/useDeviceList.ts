import { computed, onScopeDispose, ref, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useEducationResource } from '../resources';
import { useEducationWorkspace } from '../workspace';
import { deviceApi, type ClassroomSelection } from './api';

export function useDeviceList() {
  const workspace = useEducationWorkspace();
  const offset = ref(0);
  const selectedClassroom = ref<ClassroomSelection | null>(null);
  const selectedClassroomId = computed(() => selectedClassroom.value?.id);
  const selectedStatus = ref('');
  const searchQuery = ref('');
  const appliedQuery = ref('');
  let searchTimer: ReturnType<typeof setTimeout> | undefined;

  const resource = useEducationResource(
    (org, signal) =>
      deviceApi.devices(
        org,
        offset.value,
        selectedClassroomId.value,
        selectedStatus.value || undefined,
        appliedQuery.value || undefined,
        signal,
      ),
    [offset, selectedClassroomId, selectedStatus, appliedQuery],
  );

  watch(
    [selectedClassroomId, selectedStatus],
    () => {
      offset.value = 0;
    },
    { flush: 'sync' },
  );
  watch(
    searchQuery,
    (query) => {
      clearTimeout(searchTimer);
      if (query.trim() === appliedQuery.value) return;
      searchTimer = setTimeout(submitSearch, 300);
    },
    { flush: 'sync' },
  );

  function submitSearch(): void {
    clearTimeout(searchTimer);
    searchTimer = undefined;
    const query = searchQuery.value.trim();
    if (query === appliedQuery.value) return;
    offset.value = 0;
    appliedQuery.value = query;
  }

  function resetFilters(): void {
    appliedQuery.value = '';
    searchQuery.value = '';
    clearTimeout(searchTimer);
    searchTimer = undefined;
    offset.value = 0;
    selectedClassroom.value = null;
    selectedStatus.value = '';
  }

  watch(
    [() => workspace.organizationId, () => workspace.revision, coreAdminSessionEpoch],
    resetFilters,
    { flush: 'sync' },
  );

  onScopeDispose(() => clearTimeout(searchTimer));

  return {
    ...resource,
    offset,
    selectedClassroom,
    selectedStatus,
    searchQuery,
    submitSearch,
    resetFilters,
  };
}
