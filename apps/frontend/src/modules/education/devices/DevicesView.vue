<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { computed, ref, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useToast } from '@/shared/composables/useToast';
import DeviceDetailDialog from './DeviceDetailDialog.vue';
import DeviceHistoryDialog from './DeviceHistoryDialog.vue';
import DeviceFiltersBar from './DeviceFiltersBar.vue';
import DeviceEditorDialog from './DeviceEditorDialog.vue';
import DeviceAssignDialog from './DeviceAssignDialog.vue';
import ClassroomManagerDialog from './ClassroomManagerDialog.vue';
import { canDevice, deviceApi, type Device, type DeviceClassroom, type DeviceStatus } from './api';
import { useEducationWorkspace } from '../workspace';
import { educationPageErrorKind, useEducationError } from '../resources';
import type { EducationBadgeVariant } from '../status';
import { useEducationI18n } from '../i18n';
import { useDeviceList } from './useDeviceList';
import { useDeviceDetail } from './useDeviceDetail';
import { useDeviceActions } from './useDeviceActions';
import { useClassrooms } from './useClassrooms';
import { useDeviceContext } from './deviceContext';
import { useDeviceRealtime } from './useDeviceRealtime';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';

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
const {
  data: allClassroomsData,
  error: allClassroomsError,
  loading: allClassroomsLoading,
} = classrooms.all;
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

const pageError = computed(() => error.value || allClassroomsError.value);
const pageLoading = computed(() => loading.value || allClassroomsLoading.value);
const noDevices = computed(() => Boolean(deviceData.value) && !deviceItems.value.length);
const columns = computed<AppDataTableColumn<Device>[]>(() => [
  { key: 'name', label: t('education.deviceName'), mobile: 'primary' },
  { key: 'status', label: t('education.deviceStatus') },
  {
    key: 'classroomName',
    label: t('education.classroom'),
    value: (row) => row.classroomName || t('education.noClassroom'),
  },
  { key: 'lastSeenAt', label: t('education.lastSeen'), format: 'datetime', mobile: 'hidden' },
]);
const statusVariants: Record<DeviceStatus, EducationBadgeVariant> = {
  AVAILABLE: 'success',
  ACTIVE: 'primary',
  SYNCING_IN: 'info',
  SYNCING_OUT: 'info',
  CLEANUP: 'info',
  PREPARING: 'warning',
  RESERVED: 'warning',
  RECOVERY_REQUIRED: 'danger',
  ERROR: 'danger',
  OFFLINE: 'neutral',
};

async function refreshPage(): Promise<void> {
  await Promise.all([refresh(), classrooms.all.refresh()]);
}

const deviceRowAttrs = () => ({ 'data-testid': 'device-row' });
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
  <AppCollectionPage
    :title="t('education.computers')"
    title-visually-hidden
    width="wide"
    :loading="pageLoading && !deviceData"
    :error="pageError ? issue(pageError) : null"
    :error-kind="educationPageErrorKind(pageError)"
    :empty="noDevices ? t('education.noDevices') : null"
    :search-active="noDevices && hasFilters"
    :search-empty="t('education.noSearchResults')"
    :offset="offset"
    :limit="50"
    :has-more="deviceData?.nextOffset != null"
    :pagination-loading="loading"
    @retry="refreshPage"
    @clear-search="resetFilters"
    @prev="previousPage"
    @next="nextPage"
    @update:offset="offset = $event"
  >
    <template #header-actions>
      <AppButton
        variant="secondary"
        @click="showClassroomModal = true"
      >
        {{ t('education.manageClassrooms') }}
      </AppButton>
      <AppButton
        leading-icon="plus"
        @click="showCreate = true"
      >
        {{ t('education.addDevice') }}
      </AppButton>
    </template>

    <template #toolbar>
      <DeviceFiltersBar
        v-if="allClassroomsData"
        v-model:selected-classroom-id="selectedClassroomId"
        v-model:selected-status="selectedStatus"
        v-model:search-query="searchQuery"
        :classrooms="classroomOptions"
        :count="deviceItems.length"
        @reset="resetFilters"
        @refresh="refreshPage"
      />
    </template>

    <AppDataTable
      :columns="columns"
      :rows="deviceItems"
      :row-attrs="deviceRowAttrs"
      row-key="id"
      :label="t('education.computers')"
      mobile-layout="list"
      compact
      framed
    >
      <template #cell-name="{ row }">
        <strong class="device-list__name">
          {{ row.name || t('education.computerNumber', { number: row.number }) }}
        </strong>
        <small
          v-if="row.name"
          class="device-list__number"
        >
          {{ row.number }}
        </small>
      </template>
      <template #cell-status="{ row }">
        <AppBadge
          :variant="statusVariants[row.status]"
          size="s"
        >
          {{ t(`education.device_${row.status.toLowerCase()}`) }}
        </AppBadge>
      </template>
      <template #actions="{ row }">
        <AppButton
          icon="info"
          :label="t('education.deviceDetails')"
          variant="secondary"
          size="s"
          @click="openDetail(row)"
        />
        <AppButton
          icon="history"
          :label="t('education.deviceHistory')"
          variant="ghost"
          size="s"
          @click="historyDevice = row"
        />
      </template>
    </AppDataTable>

    <template #overlays>
      <DeviceEditorDialog
        v-model:number="createNumber"
        v-model:name="createName"
        v-model:classroom-id="createClassroomId"
        :open="showCreate"
        :classrooms="classroomOptions"
        :busy="createBusy"
        :error="createError"
        @submit="createDevice"
        @close="showCreate = false"
      />

      <DeviceDetailDialog
        :open="Boolean(detailId && !editingDevice && !assignDevice && !confirmation)"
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

      <DeviceEditorDialog
        v-model:number="editNumber"
        v-model:name="editName"
        v-model:classroom-id="editClassroomId"
        :open="Boolean(editingDevice)"
        editing
        :classrooms="classroomOptions"
        :busy="editBusy"
        :submit-disabled="detailLoading || !canDevice(detail, 'edit')"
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
        :open="Boolean(showClassroomModal && allClassroomsData && !confirmation)"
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
    </template>
  </AppCollectionPage>
</template>

<style scoped>
.device-list__name,
.device-list__number {
  display: block;
  overflow-wrap: anywhere;
}

.device-list__number {
  color: var(--text-2);
}
</style>
