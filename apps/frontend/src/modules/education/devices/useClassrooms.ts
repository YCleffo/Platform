import { ref, watch, type Ref } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useToast } from '@/shared/composables/useToast';
import { useEducationError, useEducationResource } from '../resources';
import { useEducationI18n } from '../i18n';
import { useEducationWorkspace } from '../workspace';
import { deviceApi, type DeviceClassroom } from './api';
import { useDeviceContext } from './deviceContext';

interface ClassroomOptions {
  selectedClassroomId?: Ref<string>;
  refreshDevices?: () => Promise<void>;
}

export function useClassrooms(options: ClassroomOptions = {}) {
  const workspace = useEducationWorkspace();
  const { context } = useDeviceContext();
  const { t } = useEducationI18n();
  const issue = useEducationError();
  const toast = useToast();

  const offset = ref(0);
  const search = ref('');
  const showArchived = ref(false);

  const all = useEducationResource((org, signal) => deviceApi.allClassrooms(org, signal), []);

  const list = useEducationResource(
    (org, signal) =>
      deviceApi.classrooms(org, signal, offset.value, search.value, showArchived.value),
    [offset, search, showArchived],
  );

  watch([search, showArchived], () => {
    offset.value = 0;
  });

  const newName = ref('');
  const error = ref('');
  const busy = ref(false);
  const editingId = ref<string | null>(null);
  const editingName = ref('');

  async function refreshClassrooms(): Promise<void> {
    await Promise.all([
      all.refresh(),
      list.refresh(),
      options.refreshDevices?.() ?? Promise.resolve(),
    ]);
  }

  async function createClassroom(): Promise<void> {
    if (!newName.value.trim() || busy.value) return;
    busy.value = true;
    error.value = '';
    const ctx = context();
    try {
      await deviceApi.createClassroom(workspace.organizationId, newName.value.trim());
      if (!ctx.current()) return;
      newName.value = '';
      toast.show(t('education.classroomSaved'), 'success');
      await refreshClassrooms();
    } catch (err) {
      if (!ctx.current()) return;
      error.value = issue(err instanceof Error ? err : new Error(String(err)));
    } finally {
      if (ctx.current()) busy.value = false;
    }
  }

  async function renameClassroom(classroom: DeviceClassroom): Promise<void> {
    if (!editingName.value.trim() || busy.value) return;
    busy.value = true;
    error.value = '';
    const ctx = context();
    try {
      await deviceApi.updateClassroom(
        workspace.organizationId,
        classroom.id,
        editingName.value.trim(),
      );
      if (!ctx.current()) return;
      editingId.value = null;
      toast.show(t('education.classroomSaved'), 'success');
      await refreshClassrooms();
    } catch (err) {
      if (!ctx.current()) return;
      error.value = issue(err instanceof Error ? err : new Error(String(err)));
    } finally {
      if (ctx.current()) busy.value = false;
    }
  }

  async function archiveClassroom(classroom: DeviceClassroom): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    const ctx = context();
    try {
      await deviceApi.archiveClassroom(workspace.organizationId, classroom.id);
      if (!ctx.current()) return;
      toast.show(t('education.classroomArchived'), 'success');
      if (options.selectedClassroomId?.value === classroom.id)
        options.selectedClassroomId.value = '';
      await refreshClassrooms();
    } catch (err) {
      if (!ctx.current()) return;
      error.value = issue(err instanceof Error ? err : new Error(String(err)));
    } finally {
      if (ctx.current()) busy.value = false;
    }
  }

  async function restoreClassroom(classroom: DeviceClassroom): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    const ctx = context();
    error.value = '';
    try {
      await deviceApi.restoreClassroom(ctx.org, classroom.id);
      if (!ctx.current()) return;
      toast.show(t('education.classroomRestored'), 'success');
      await refreshClassrooms();
    } catch (failure) {
      if (ctx.current()) error.value = issue(failure);
    } finally {
      if (ctx.current()) busy.value = false;
    }
  }

  function previousPage(): void {
    offset.value = Math.max(0, offset.value - 50);
  }

  function nextPage(): void {
    offset.value = list.data.value?.nextOffset ?? 0;
  }

  function reset(): void {
    offset.value = 0;
    search.value = '';
    showArchived.value = false;
    newName.value = '';
    editingId.value = null;
    editingName.value = '';
    error.value = '';
    busy.value = false;
  }

  watch([() => workspace.organizationId, () => workspace.revision, coreAdminSessionEpoch], reset, {
    flush: 'sync',
  });

  return {
    all,
    list,
    offset,
    search,
    showArchived,
    newName,
    error,
    busy,
    editingId,
    editingName,
    refreshClassrooms,
    createClassroom,
    renameClassroom,
    archiveClassroom,
    restoreClassroom,
    previousPage,
    nextPage,
    reset,
  };
}
