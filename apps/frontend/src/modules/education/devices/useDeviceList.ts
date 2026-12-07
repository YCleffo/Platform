import { onScopeDispose, ref, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useEducationResource } from '../resources';
import { useEducationWorkspace } from '../workspace';
import { deviceApi } from './api';

export function useDeviceList() {
  const workspace = useEducationWorkspace();
  const offset = ref(0);
  const selectedClassroomId = ref('');
  const selectedStatus = ref('');
  const searchQuery = ref('');
  let searchTimer: ReturnType<typeof setTimeout> | null = null;

  const resource = useEducationResource(
    (org, signal) =>
      deviceApi.devices(
        org,
        offset.value,
        selectedClassroomId.value || undefined,
        selectedStatus.value || undefined,
        searchQuery.value || undefined,
        signal,
      ),
    [offset, selectedClassroomId, selectedStatus],
  );

  watch([selectedClassroomId, selectedStatus], () => {
    offset.value = 0;
  });

  watch(searchQuery, () => {
    if (searchTimer) clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
      offset.value = 0;
      void resource.refresh();
    }, 300);
  });

  function resetFilters(): void {
    if (searchTimer) clearTimeout(searchTimer);
    selectedClassroomId.value = '';
    selectedStatus.value = '';
    searchQuery.value = '';
    offset.value = 0;
    void resource.refresh();
  }

  function reset(): void {
    if (searchTimer) clearTimeout(searchTimer);
    searchTimer = null;
    offset.value = 0;
    selectedClassroomId.value = '';
    selectedStatus.value = '';
    searchQuery.value = '';
  }

  function previousPage(): void {
    offset.value = Math.max(0, offset.value - 50);
  }

  function nextPage(): void {
    offset.value = resource.data.value?.nextOffset ?? 0;
  }

  watch([() => workspace.organizationId, () => workspace.revision, coreAdminSessionEpoch], reset, {
    flush: 'sync',
  });

  onScopeDispose(() => {
    if (searchTimer) clearTimeout(searchTimer);
  });

  return {
    ...resource,
    offset,
    selectedClassroomId,
    selectedStatus,
    searchQuery,
    resetFilters,
    reset,
    previousPage,
    nextPage,
  };
}
