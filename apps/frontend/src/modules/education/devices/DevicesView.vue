<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { computed, ref, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useToast } from '@/shared/composables/useToast';
import DeviceDetailDialog from './DeviceDetailDialog.vue';
import DeviceHistoryDialog from './DeviceHistoryDialog.vue';
import EducationState from '../EducationState.vue';
import DeviceFiltersBar from './DeviceFiltersBar.vue';
import DeviceSeatCard from './DeviceSeatCard.vue';
import CreateDeviceForm from './CreateDeviceForm.vue';
import EditDeviceDialog from './EditDeviceDialog.vue';
import DeviceAssignDialog from './DeviceAssignDialog.vue';
import ClassroomManagerDialog from './ClassroomManagerDialog.vue';
import { canDevice, deviceApi, type Device, type DeviceClassroom } from './api';
import { useEducationWorkspace } from '../workspace';
import { useEducationError } from '../resources';
import { useEducationI18n } from '../i18n';
import { useDeviceList } from './useDeviceList';
import { useDeviceDetail } from './useDeviceDetail';
import { useDeviceActions } from './useDeviceActions';
import { useClassrooms } from './useClassrooms';
import { useDeviceContext } from './deviceContext';
import { useDeviceRealtime } from './useDeviceRealtime';

const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const issue = useEducationError();
const toast = useToast();
const { context } = useDeviceContext();

const confirmation = ref<{ title: string; description: string; run: () => Promise<void> } | null>(
  null,
);

async function confirmAction(): Promise<void> {
  const action = confirmation.value;
  confirmation.value = null;
  await action?.run();
}

function requestConfirmation(entry: {
  title: string;
  description: string;
  run: () => Promise<void>;
}): void {
  confirmation.value = entry;
}

const {
  data: deviceData,
  loading,
  error,
  refresh,
  offset,
  selectedClassroomId,
  selectedStatus,
  searchQuery,
  resetFilters,
  previousPage,
  nextPage,
} = useDeviceList();

const classrooms = useClassrooms({ selectedClassroomId, refreshDevices: refresh });
const { data: allClassroomsData } = classrooms.all;
const {
  data: classroomPage,
  loading: classroomListLoading,
  error: classroomListError,
  refresh: refreshClassroomList,
} = classrooms.list;
const {
  offset: classroomOffset,
  search: classroomSearch,
  showArchived,
  newName: newClassroomName,
  error: classroomError,
  busy: classroomBusy,
  editingId: editingClassroomId,
  editingName: editingClassroomName,
  archiveClassroom,
  createClassroom,
  renameClassroom,
  restoreClassroom,
  previousPage: previousClassroomPage,
  nextPage: nextClassroomPage,
} = classrooms;

const { detail, detailId, detailLoading, detailError, loadDetail, openDetail, setDetailOpen } =
  useDeviceDetail();

const editingDevice = ref<Device | null>(null);
const editName = ref('');
const editNumber = ref('');
const editClassroomId = ref('');
const editError = ref('');
const editBusy = ref(false);

function openEditDevice(device: Device): void {
  editingDevice.value = device;
  editName.value = device.name;
  editNumber.value = device.number;
  editClassroomId.value = device.classroomId ?? '';
  editError.value = '';
}

function setEditOpen(open: boolean): void {
  if (!open) editingDevice.value = null;
}

const {
  actionError,
  actionBusy,
  enrollments,
  deviceAction,
  assignDevice,
  assignStudentId,
  assignBusy,
  assignError,
  rosterSearch,
  filteredRoster,
  rosterLoading,
  rosterError,
  loadRoster,
  closeAssign,
  assignAllowed,
  assign,
} = useDeviceActions({
  detail,
  detailId,
  detailLoading,
  detailError,
  loadDetail,
  refresh,
  confirm: requestConfirmation,
  openEdit: openEditDevice,
});

const showCreate = ref(false);
const createName = ref('');
const createNumber = ref('');
const createClassroomId = ref('');
const createError = ref('');
const createBusy = ref(false);

const showClassroomModal = ref(false);
const historyDevice = ref<Device | null>(null);

function setAssignOpen(open: boolean): void {
  if (!open && !assignBusy.value) closeAssign();
}

function setClassroomOpen(open: boolean): void {
  if (!open) showClassroomModal.value = false;
}

function startClassroomEdit(classroom: DeviceClassroom): void {
  editingClassroomId.value = classroom.id;
  editingClassroomName.value = classroom.name;
}

function requestArchive(classroom: DeviceClassroom): void {
  confirmation.value = {
    title: t('education.archiveClassroom'),
    description: t('education.archiveClassroomConfirm'),
    run: () => archiveClassroom(classroom),
  };
}

async function createDevice(): Promise<void> {
  if (createBusy.value) return;
  createBusy.value = true;
  createError.value = '';
  const ctx = context();
  try {
    await deviceApi.createDevice(workspace.organizationId, {
      classroomId: createClassroomId.value || undefined,
      name: createName.value.trim(),
      number: createNumber.value.trim(),
    });
    if (!ctx.current()) return;
    showCreate.value = false;
    createName.value = '';
    createNumber.value = '';
    toast.show(t('education.deviceSaved'), 'success');
    await refresh();
  } catch (failure) {
    if (!ctx.current()) return;
    createError.value = issue(failure instanceof Error ? failure : new Error(String(failure)));
  } finally {
    if (ctx.current()) createBusy.value = false;
  }
}

async function saveEditDevice(): Promise<void> {
  if (
    editBusy.value ||
    editingDevice.value?.id !== detail.value?.id ||
    !editingDevice.value ||
    !canDevice(detail.value, 'edit')
  )
    return;
  editBusy.value = true;
  editError.value = '';
  const ctx = context();
  try {
    await deviceApi.updateDevice(workspace.organizationId, editingDevice.value.id, {
      classroomId: editClassroomId.value || null,
      name: editName.value.trim(),
      number: editNumber.value.trim(),
    });
    if (!ctx.current()) return;
    editingDevice.value = null;
    toast.show(t('education.deviceSaved'), 'success');
    await refresh();
    if (ctx.current() && detailId.value) await loadDetail();
  } catch (failure) {
    if (!ctx.current()) return;
    editError.value = issue(failure instanceof Error ? failure : new Error(String(failure)));
  } finally {
    if (ctx.current()) editBusy.value = false;
  }
}

watch(
  [() => workspace.organizationId, () => workspace.revision, coreAdminSessionEpoch],
  () => {
    showCreate.value = false;
    showClassroomModal.value = false;
    editingDevice.value = null;
    historyDevice.value = null;
    confirmation.value = null;
    createName.value = '';
    createNumber.value = '';
    createClassroomId.value = '';
    createError.value = '';
    createBusy.value = false;
    editName.value = '';
    editNumber.value = '';
    editClassroomId.value = '';
    editError.value = '';
    editBusy.value = false;
  },
  { flush: 'sync' },
);

const ready = computed(() => !!deviceData.value && !!allClassroomsData.value);
const deviceItems = computed(() => deviceData.value?.items ?? []);
const classroomOptions = computed(() => allClassroomsData.value?.items ?? []);
const hasFilters = computed(
  () => !!selectedClassroomId.value || !!selectedStatus.value || !!searchQuery.value.trim(),
);

useDeviceRealtime({
  detailId,
  detailLoading,
  loading,
  actionBusy,
  assignBusy,
  editBusy,
  confirmation,
  loadDetail,
  refresh,
});
</script>

<template>
  <section class="edu-classroom-view">
    <header class="edu-page-title">
      <div>
        <h1>{{ t('education.computers') }}</h1>
        <p class="edu-subtle">
          {{ t('education.computersHint') }}
        </p>
      </div>
      <div class="edu-page-title__actions">
        <AppButton
          type="button"
          @click="showClassroomModal = true"
          variant="soft"
        >
          {{ t('education.manageClassrooms') }}
        </AppButton>
        <AppButton
          type="button"
          @click="showCreate = !showCreate"
          variant="primary"
        >
          {{ t('education.addDevice') }}
        </AppButton>
      </div>
    </header>

    <DeviceFiltersBar
      v-if="ready"
      v-model:selected-classroom-id="selectedClassroomId"
      v-model:selected-status="selectedStatus"
      v-model:search-query="searchQuery"
      :classrooms="classroomOptions"
      :count="deviceItems.length"
      @reset="resetFilters"
      @refresh="refresh"
    />

    <EducationState
      :loading="loading"
      :error="error"
      variant="list"
      @retry="refresh"
    />

    <CreateDeviceForm
      v-if="showCreate && ready"
      v-model:number="createNumber"
      v-model:name="createName"
      v-model:classroom-id="createClassroomId"
      :classrooms="classroomOptions"
      :busy="createBusy"
      :error="createError"
      @submit="createDevice"
      @cancel="showCreate = false"
    />

    <template v-if="deviceData">
      <EducationState
        v-if="!deviceItems.length"
        :empty="t(hasFilters ? 'education.noSearchResults' : 'education.noDevices')"
      />
      <div
        v-else
        class="edu-seats-grid"
      >
        <DeviceSeatCard
          v-for="device in deviceItems"
          :key="device.id"
          :device="device"
          :enrollment="enrollments.get(device.id)"
          @details="openDetail"
          @history="historyDevice = $event"
        />
      </div>

      <div
        v-if="offset || deviceData.nextOffset !== null"
        class="edu-form-actions"
      >
        <AppButton
          v-if="offset"
          type="button"
          @click="previousPage"
          variant="soft"
        >
          {{ t('education.back') }}
        </AppButton>
        <AppButton
          v-if="deviceData.nextOffset !== null"
          type="button"
          @click="nextPage"
          variant="soft"
        >
          {{ t('education.loadMore') }}
        </AppButton>
      </div>
    </template>

    <DeviceDetailDialog
      :open="Boolean(detailId)"
      :device="detail"
      :loading="detailLoading"
      :error="detailError"
      :action-error="actionError"
      :busy="actionBusy || detailLoading || !!detailError"
      :enrollment="detail ? enrollments.get(detail.id) : undefined"
      @close="setDetailOpen(false)"
      @refresh="loadDetail"
      @action="deviceAction"
    />

    <EditDeviceDialog
      v-model:number="editNumber"
      v-model:name="editName"
      v-model:classroom-id="editClassroomId"
      :open="Boolean(editingDevice)"
      :device-number="editingDevice?.number ?? null"
      :classrooms="classroomOptions"
      :busy="editBusy"
      :loading="detailLoading"
      :can-edit="canDevice(detail, 'edit')"
      :error="editError"
      @close="setEditOpen(false)"
      @submit="saveEditDevice"
    />

    <DeviceAssignDialog
      v-model:search="rosterSearch"
      v-model:student-id="assignStudentId"
      :open="Boolean(assignDevice)"
      :device="assignDevice"
      :students="filteredRoster"
      :roster-loading="rosterLoading"
      :roster-error="rosterError"
      :busy="assignBusy"
      :detail-loading="detailLoading"
      :assign-allowed="assignAllowed"
      :error="assignError"
      @close="setAssignOpen(false)"
      @assign="assign"
      @retry="loadRoster"
    />

    <ClassroomManagerDialog
      v-model:new-name="newClassroomName"
      v-model:search="classroomSearch"
      v-model:show-archived="showArchived"
      v-model:editing-name="editingClassroomName"
      :open="Boolean(showClassroomModal && allClassroomsData)"
      :classrooms="classroomPage?.items ?? []"
      :loading="classroomListLoading"
      :list-error="classroomListError"
      :error="classroomError"
      :busy="classroomBusy"
      :offset="classroomOffset"
      :next-offset="classroomPage?.nextOffset ?? null"
      :editing-id="editingClassroomId"
      @close="setClassroomOpen(false)"
      @create="createClassroom"
      @rename="renameClassroom"
      @edit="startClassroomEdit"
      @cancel-edit="editingClassroomId = null"
      @restore="restoreClassroom"
      @archive="requestArchive"
      @retry="refreshClassroomList"
      @prev="previousClassroomPage"
      @next="nextClassroomPage"
    />

    <DeviceHistoryDialog
      v-if="historyDevice"
      :key="historyDevice.id"
      :device="historyDevice"
      :organization-id="workspace.organizationId"
      @close="historyDevice = null"
    />
    <AppConfirmDialog
      v-if="confirmation"
      :model-value="true"
      :title="confirmation.title"
      :description="confirmation.description"
      :confirm-label="confirmation.title"
      danger
      @update:model-value="confirmation = null"
      @confirm="confirmAction"
    />
  </section>
</template>

<style scoped>
.edu-classroom-view {
  display: flex;
  flex-direction: column;
  gap: var(--space-20);
}

.edu-seats-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 260px), 1fr));
  gap: var(--space-16);
}
</style>
