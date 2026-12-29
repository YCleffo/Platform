<script setup lang="ts">
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import { isTerminalPageError } from '@/shared/ui/feedback/AppErrorState.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { computed, ref, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useToast } from '@/shared/composables/useToast';
import DeviceDetailDialog from './DeviceDetailDialog.vue';
import DeviceHistoryDialog from './DeviceHistoryDialog.vue';
import DeviceEditorDialog from './DeviceEditorDialog.vue';
import DeviceAssignDialog from './DeviceAssignDialog.vue';
import ClassroomPicker from './ClassroomPicker.vue';
import ClassroomManagerDialog from './ClassroomManagerDialog.vue';
import {
  canDevice,
  deviceApi,
  deviceStates,
  type Device,
  type ClassroomSelection,
  type DeviceClassroom,
  type DeviceStatus,
} from './api';
import { useEducationWorkspace } from '../workspace';
import { useEducationFeedback } from '../resources';
import { useEducationI18n } from '../i18n';
import { useDeviceList } from './useDeviceList';
import { deviceTitle } from './deviceActionLabels';
import { useDeviceDetail } from './useDeviceDetail';
import { useDeviceActions } from './useDeviceActions';
import { useClassrooms } from './useClassrooms';
import { useDeviceContext } from './deviceContext';
import { useDeviceRealtime } from './useDeviceRealtime';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppBadge, { type AppBadgeVariant } from '@/shared/ui/feedback/AppBadge.vue';

const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const { issue } = useEducationFeedback();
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
  selectedClassroom,
  selectedStatus,
  searchQuery,
  submitSearch,
  resetFilters,
} = useDeviceList();

const classrooms = useClassrooms({ selectedClassroom, refreshDevices: refresh });
const { open: showClassroomModal } = classrooms;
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
  createClassroom: saveClassroom,
  renameClassroom,
  restoreClassroom,
} = classrooms;

const { detail, detailId, detailLoading, detailError, loadDetail, openDetail, setDetailOpen } =
  useDeviceDetail();

const editingDevice = ref<Device | null>(null);
const editName = ref('');
const editNumber = ref('');
const editClassroom = ref<ClassroomSelection | null>(null);
const editError = ref('');
const editBusy = ref(false);

function openEditDevice(device: Device): void {
  editingDevice.value = device;
  editName.value = device.name;
  editNumber.value = device.number;
  editClassroom.value = device.classroomId
    ? { id: device.classroomId, name: device.classroomName ?? t('education.classroom') }
    : null;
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
  assignBusy,
  assignError,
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
const createClassroom = ref<ClassroomSelection | null>(null);
const createError = ref('');
const createBusy = ref(false);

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

function closeCreate(): void {
  showCreate.value = false;
  createName.value = '';
  createNumber.value = '';
  createClassroom.value = null;
  createError.value = '';
}

async function createDevice(): Promise<void> {
  if (createBusy.value) return;
  createBusy.value = true;
  createError.value = '';
  const ctx = context();
  try {
    await deviceApi.createDevice(workspace.organizationId, {
      classroomId: createClassroom.value?.id,
      name: createName.value.trim(),
      number: createNumber.value.trim(),
    });
    if (!ctx.current()) return;
    closeCreate();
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
      classroomId: editClassroom.value?.id ?? null,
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
    closeCreate();
    editingDevice.value = null;
    historyDevice.value = null;
    confirmation.value = null;
    createBusy.value = false;
    editName.value = '';
    editNumber.value = '';
    editClassroom.value = null;
    editError.value = '';
    editBusy.value = false;
  },
  { flush: 'sync' },
);

const pageErrorKind = computed(() => resolvePageErrorKind(error.value));
const columns = computed<AppDataTableColumn<Device>[]>(() => [
  {
    key: 'name',
    label: t('education.deviceName'),
    mobile: 'primary',
    value: (row) => deviceTitle(row, t, true),
  },
  { key: 'status', label: t('education.deviceStatus') },
  {
    key: 'classroomName',
    label: t('education.classroom'),
    value: (row) => row.classroomName || t('education.noClassroom'),
  },
  { key: 'lastSeenAt', label: t('education.lastSeen'), format: 'datetime', mobile: 'hidden' },
]);
const statusVariants: Record<DeviceStatus, AppBadgeVariant> = {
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

const deviceRowAttrs = () => ({ 'data-testid': 'device-row' });
const deviceItems = computed(() => deviceData.value?.items ?? []);
const statusFilters = computed(() => [
  { value: '', label: t('education.allStatuses') },
  ...deviceStates.map((value) => ({ value, label: t(`education.device_${value.toLowerCase()}`) })),
]);
const hasFilters = computed(
  () => !!selectedClassroom.value || !!selectedStatus.value || !!searchQuery.value.trim(),
);

useDeviceRealtime({
  detailId,
  detail,
  devices: deviceItems,
  statusFilter: selectedStatus,
  detailLoading,
  loading,
  blocked: computed(() =>
    Boolean(
      actionBusy.value ||
      assignBusy.value ||
      editBusy.value ||
      confirmation.value ||
      editingDevice.value ||
      assignDevice.value,
    ),
  ),
  loadDetail,
  refresh,
});
</script>

<template>
  <AppCollectionPage
    :title="t('education.computers')"
    title-visually-hidden
    width="wide"
    :error="isTerminalPageError(pageErrorKind) ? issue(error) : null"
    :error-kind="pageErrorKind"
    @retry="refresh"
    :show-pagination="false"
  >
    <AppDataTable
      refreshable
      :columns="columns"
      :loading="loading"
      :error="error ? issue(error) : null"
      :empty="t('education.noDevices')"
      :search-active="hasFilters"
      :search-empty="t('education.noSearchResults')"
      :pagination="
        deviceData
          ? {
              offset: deviceData.offset,
              limit: deviceData.limit,
              total: null,
              nextOffset: deviceData.nextOffset,
              loading,
            }
          : undefined
      "
      @retry="refresh"
      @clear-search="resetFilters"
      @update:offset="offset = $event"
      :rows="deviceItems"
      :row-attrs="deviceRowAttrs"
      row-key="id"
      :label="t('education.computers')"
      mobile-layout="accordion"
    >
      <template #search>
        <AppSearchField
          id="search-filter"
          v-model="searchQuery"
          :label="t('education.searchComputers')"
          :placeholder="t('education.search')"
          header-search="local"
          maxlength="80"
          @submit="submitSearch"
          @clear="submitSearch"
        />
      </template>
      <template #filters>
        <ClassroomPicker
          id="classroom-filter"
          v-model="selectedClassroom"
          :empty-label="t('education.allClassrooms')"
        />
        <AppDropdown
          id="status-filter"
          fit="content"
          v-model="selectedStatus"
          :label="t('education.deviceStatus')"
          :options="statusFilters"
          show-label
        />
        <AppButton
          v-if="hasFilters"
          type="button"
          variant="ghost"
          icon="close"
          :label="t('education.resetFilters')"
          @click="resetFilters"
        />
        <span
          role="status"
          class="visually-hidden"
        >
          {{ t('education.resultsCount', { count: deviceItems.length }) }}
        </span>
      </template>
      <template #toolbar-actions>
        <AppButton
          variant="secondary"
          @click="showClassroomModal = true"
        >
          {{ t('education.manageClassrooms') }}
        </AppButton>
        <AppButton
          leading-icon="plus"
          variant="primary"
          @click="showCreate = true"
        >
          {{ t('education.addDevice') }}
        </AppButton>
      </template>
      <template #cell-name="{ row }">
        <strong class="device-list__name">
          {{ deviceTitle(row, t, true) }}
        </strong>
        <small
          v-if="row.name && row.number"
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
          @click="openDetail(row.id)"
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
        v-model:classroom="createClassroom"
        :open="showCreate"
        :busy="createBusy"
        :error="createError"
        @submit="createDevice"
        @close="closeCreate"
      />

      <DeviceDetailDialog
        :open="Boolean(detailId && !editingDevice && !assignDevice && !confirmation)"
        :device="detail"
        :loading="detailLoading && !detail"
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
        v-model:classroom="editClassroom"
        :open="Boolean(editingDevice)"
        editing
        :busy="editBusy"
        :submit-disabled="detailLoading || !canDevice(detail, 'edit')"
        :error="editError"
        @close="setEditOpen(false)"
        @submit="saveEditDevice"
      />

      <DeviceAssignDialog
        :open="Boolean(assignDevice)"
        :device="assignDevice"
        :busy="assignBusy"
        :detail-loading="detailLoading"
        :assign-allowed="assignAllowed"
        :error="assignError"
        @close="setAssignOpen(false)"
        @assign="assign"
      />

      <ClassroomManagerDialog
        v-model:new-name="newClassroomName"
        v-model:search="classroomSearch"
        v-model:show-archived="showArchived"
        v-model:editing-name="editingClassroomName"
        :open="showClassroomModal && !confirmation"
        :classrooms="classroomPage?.items ?? []"
        :loading="classroomListLoading"
        :list-error="classroomListError"
        :error="classroomError"
        :busy="classroomBusy"
        :offset="classroomOffset"
        :limit="classroomPage?.limit"
        :next-offset="classroomPage?.nextOffset ?? null"
        :editing-id="editingClassroomId"
        @close="setClassroomOpen(false)"
        @create="saveClassroom"
        @rename="renameClassroom"
        @edit="startClassroomEdit"
        @cancel-edit="editingClassroomId = null"
        @restore="restoreClassroom"
        @archive="requestArchive"
        @retry="refreshClassroomList"
        @update:offset="classroomOffset = $event"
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
