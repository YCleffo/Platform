import { ref, watch, type Ref } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useToast } from '@/shared/composables/useToast';
import { useEducationFeedback, useEducationResource } from '../resources';
import { useEducationI18n } from '../i18n';
import { useEducationWorkspace } from '../workspace';
import { deviceApi, type ClassroomSelection, type DeviceClassroom } from './api';
import { useDeviceContext } from './deviceContext';

interface ClassroomOptions {
  selectedClassroom?: Ref<ClassroomSelection | null>;
  refreshDevices?: () => Promise<void>;
}

export function useClassrooms(options: ClassroomOptions = {}) {
  const workspace = useEducationWorkspace();
  const { context } = useDeviceContext();
  const { t } = useEducationI18n();
  const { issue } = useEducationFeedback();
  const toast = useToast();

  const offset = ref(0);
  const search = ref('');
  const showArchived = ref(false);

  const open = ref(false);

  const list = useEducationResource(
    (org, signal) =>
      deviceApi.classrooms(org, signal, offset.value, search.value.trim(), showArchived.value),
    [offset, search, showArchived],
    () => open.value,
  );

  watch(
    [search, showArchived],
    () => {
      offset.value = 0;
    },
    { flush: 'sync' },
  );

  const newName = ref('');
  const error = ref('');
  const busy = ref(false);
  const editingId = ref<string | null>(null);
  const editingName = ref('');

  async function refreshClassrooms(): Promise<void> {
    await Promise.all([list.refresh(), options.refreshDevices?.()]);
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
      const updated = await deviceApi.updateClassroom(
        workspace.organizationId,
        classroom.id,
        editingName.value.trim(),
      );
      if (!ctx.current()) return;
      if (options.selectedClassroom?.value?.id === updated.id) {
        options.selectedClassroom.value = { id: updated.id, name: updated.name };
      }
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
      if (options.selectedClassroom?.value?.id === classroom.id) {
        // Clearing the filter already refreshes the device list.
        options.selectedClassroom.value = null;
        await list.refresh();
      } else {
        await refreshClassrooms();
      }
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

  function reset(): void {
    open.value = false;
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
    open,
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
    reset,
  };
}
