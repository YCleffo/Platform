<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import type { EducationBadgeVariant } from '../status';
import { AppIcon } from '@/shared/ui/icons';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { computed, onScopeDispose, ref, watch } from 'vue';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { useToast } from '@/shared/composables/useToast';
import DeviceDetailsPanel from './DeviceDetailsPanel.vue';
import DeviceHistoryDialog from './DeviceHistoryDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import {
  deviceApi,
  deviceStates,
  canDevice,
  type DeviceDetail,
  type DeviceAction,
  type Device,
  type DeviceClassroom,
  type DeviceEnrollment,
  type DeviceStatus,
} from './api';
import { educationApi } from '../api';
import { useEducationWorkspace } from '../workspace';
import { useEducationResource, useEducationError } from '../resources';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';

const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const issue = useEducationError();
const toast = useToast();
const confirmation = ref<{ title: string; description: string; run: () => Promise<void> } | null>(
  null,
);

async function confirmAction(): Promise<void> {
  const action = confirmation.value;
  confirmation.value = null;
  await action?.run();
}

const offset = ref(0);
const selectedClassroomId = ref('');
const selectedStatus = ref('');
const searchQuery = ref('');

const { data, loading, error, refresh } = useEducationResource(
  async (org, signal) => {
    const [devices, classrooms] = await Promise.all([
      deviceApi.devices(
        org,
        offset.value,
        selectedClassroomId.value || undefined,
        selectedStatus.value || undefined,
        searchQuery.value || undefined,
        signal,
      ),
      deviceApi.allClassrooms(org, signal),
    ]);
    return { devices, classrooms };
  },
  [offset, selectedClassroomId, selectedStatus],
);

const classroomOffset = ref(0),
  classroomSearch = ref(''),
  showArchived = ref(false);
const classroomResource = useEducationResource(
  (org, signal) =>
    deviceApi.classrooms(
      org,
      signal,
      classroomOffset.value,
      classroomSearch.value,
      showArchived.value,
    ),
  [classroomOffset, classroomSearch, showArchived],
);
watch([classroomSearch, showArchived], () => {
  classroomOffset.value = 0;
});
async function refreshClassrooms(): Promise<void> {
  await Promise.all([refresh(), classroomResource.refresh()]);
}
async function restoreClassroom(classroom: DeviceClassroom): Promise<void> {
  if (classroomBusy.value) return;
  classroomBusy.value = true;
  const ctx = context();
  classroomError.value = '';
  try {
    await deviceApi.restoreClassroom(ctx.org, classroom.id);
    if (!ctx.current()) return;
    toast.show(t('education.classroomRestored'), 'success');
    await refreshClassrooms();
  } catch (failure) {
    if (ctx.current()) classroomError.value = issue(failure);
  } finally {
    if (ctx.current()) classroomBusy.value = false;
  }
}
// Classroom management modal
const showClassroomModal = ref(false);
const newClassroomName = ref('');
const classroomError = ref('');
const classroomBusy = ref(false);
const editingClassroomId = ref<string | null>(null);
const editingClassroomName = ref('');

async function createClassroom(): Promise<void> {
  if (!newClassroomName.value.trim() || classroomBusy.value) return;
  classroomBusy.value = true;
  classroomError.value = '';
  const ctx = context();
  try {
    await deviceApi.createClassroom(workspace.organizationId, newClassroomName.value.trim());
    if (!ctx.current()) return;
    newClassroomName.value = '';
    toast.show(t('education.classroomSaved'), 'success');
    await refreshClassrooms();
  } catch (err) {
    if (!ctx.current()) return;
    classroomError.value = issue(err instanceof Error ? err : new Error(String(err)));
  } finally {
    if (ctx.current()) classroomBusy.value = false;
  }
}

async function renameClassroom(classroom: DeviceClassroom): Promise<void> {
  if (!editingClassroomName.value.trim() || classroomBusy.value) return;
  classroomBusy.value = true;
  classroomError.value = '';
  const ctx = context();
  try {
    await deviceApi.updateClassroom(
      workspace.organizationId,
      classroom.id,
      editingClassroomName.value.trim(),
    );
    if (!ctx.current()) return;
    editingClassroomId.value = null;
    toast.show(t('education.classroomSaved'), 'success');
    await refreshClassrooms();
  } catch (err) {
    if (!ctx.current()) return;
    classroomError.value = issue(err instanceof Error ? err : new Error(String(err)));
  } finally {
    if (ctx.current()) classroomBusy.value = false;
  }
}

async function archiveClassroom(classroom: DeviceClassroom): Promise<void> {
  if (classroomBusy.value) return;
  classroomBusy.value = true;
  classroomError.value = '';
  const ctx = context();
  try {
    await deviceApi.archiveClassroom(workspace.organizationId, classroom.id);
    if (!ctx.current()) return;
    toast.show(t('education.classroomArchived'), 'success');
    if (selectedClassroomId.value === classroom.id) {
      selectedClassroomId.value = '';
    }
    await refreshClassrooms();
  } catch (err) {
    if (!ctx.current()) return;
    classroomError.value = issue(err instanceof Error ? err : new Error(String(err)));
  } finally {
    if (ctx.current()) classroomBusy.value = false;
  }
}

function requestArchive(classroom: DeviceClassroom): void {
  confirmation.value = {
    title: t('education.archiveClassroom'),
    description: t('education.archiveClassroomConfirm'),
    run: () => archiveClassroom(classroom),
  };
}

// Device creation
const showCreate = ref(false);
const createName = ref('');
const createNumber = ref('');
const createClassroomId = ref('');
const createError = ref('');
const createBusy = ref(false);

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

// Device editing / moving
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

// Enrollments
const enrollments = ref(new Map<string, DeviceEnrollment>());

// Student assignment with search & pagination
const assignDevice = ref<DeviceDetail | null>(null);
const assignStudentId = ref('');
const assignBusy = ref(false);
const assignError = ref('');
const rosterSearch = ref('');
const roster = ref<{ items: { id: string; name?: string }[] } | null>(null);
const rosterLoading = ref(false);
const rosterError = ref<unknown>(null);
let rosterController: AbortController | undefined;

async function loadRoster(): Promise<void> {
  rosterController?.abort();
  const request = new AbortController();
  rosterController = request;
  const ctx = context();
  rosterLoading.value = true;
  rosterError.value = null;
  const items: { id: string; name?: string }[] = [];
  try {
    let next: number | null = 0;
    while (next !== null) {
      const pageOffset: number = next;
      const page = await educationApi.students(ctx.org, pageOffset, request.signal);
      if (request.signal.aborted || !ctx.current()) return;
      items.push(...page.items);
      next = page.nextOffset;
      if (next !== null && next <= pageOffset) throw new Error('Invalid pagination');
    }
    roster.value = { items };
  } catch (failure) {
    if (!request.signal.aborted && ctx.current()) rosterError.value = failure;
  } finally {
    if (!request.signal.aborted && ctx.current()) rosterLoading.value = false;
  }
}

const filteredRoster = computed(() => {
  if (!roster.value?.items) return [];
  if (!rosterSearch.value.trim()) return roster.value.items;
  const q = rosterSearch.value.toLowerCase();
  return roster.value.items.filter(
    (s) => (s.name ?? '').toLowerCase().includes(q) || s.id.toLowerCase().includes(q),
  );
});

async function openAssign(device: DeviceDetail): Promise<void> {
  if (!canDevice(device, 'assign')) return;
  assignDevice.value = device;
  assignStudentId.value = '';
  assignError.value = '';
  rosterSearch.value = '';
  roster.value = null;
  await loadRoster();
}

function closeAssign(): void {
  rosterController?.abort();
  assignDevice.value = null;
  roster.value = null;
  rosterLoading.value = false;
}

const assignAllowed = computed(
  () =>
    !!detail.value &&
    detail.value.id === assignDevice.value?.id &&
    canDevice(detail.value, 'assign'),
);

async function assign(): Promise<void> {
  const target = detail.value;
  if (
    assignBusy.value ||
    detailLoading.value ||
    !target ||
    !assignAllowed.value ||
    !assignStudentId.value
  )
    return;
  assignBusy.value = true;
  assignError.value = '';
  const ctx = context();
  try {
    await deviceApi.startSession(ctx.org, target.id, assignStudentId.value, target.stateVersion);
    if (!ctx.current()) return;
    closeAssign();
    toast.show(t('education.deviceAction_assign'), 'success');
    await refresh();
    if (ctx.current() && detailId.value) await loadDetail();
  } catch (failure) {
    if (!ctx.current()) return;
    assignError.value = issue(failure);
    if (failure instanceof ApiError && failure.status === 409) await loadDetail();
  } finally {
    if (ctx.current()) assignBusy.value = false;
  }
}

const historyDevice = ref<Device | null>(null);

const detail = ref<DeviceDetail | null>(null),
  detailId = ref(''),
  detailLoading = ref(false),
  detailError = ref(''),
  actionError = ref(''),
  actionBusy = ref(false);
let detailController: AbortController | null = null,
  active = true;
function context() {
  const org = workspace.organizationId,
    epoch = coreAdminSession.epoch(),
    revision = workspace.revision;
  return {
    org,
    current: () =>
      active &&
      org === workspace.organizationId &&
      epoch === coreAdminSession.epoch() &&
      revision === workspace.revision,
  };
}
async function loadDetail(): Promise<void> {
  if (!detailId.value) return;
  detailController?.abort();
  const controller = new AbortController();
  detailController = controller;
  const ctx = context(),
    id = detailId.value;
  detailLoading.value = true;
  detailError.value = '';
  try {
    const result = await deviceApi.device(ctx.org, id, controller.signal);
    if (ctx.current() && !controller.signal.aborted && detailId.value === id) detail.value = result;
  } catch (failure) {
    if (ctx.current() && !controller.signal.aborted) {
      if (failure instanceof ApiError && [401, 403, 404].includes(failure.status))
        detail.value = null;
      detailError.value = issue(failure);
    }
  } finally {
    if (ctx.current() && !controller.signal.aborted) detailLoading.value = false;
  }
}
async function openDetail(device: Device): Promise<void> {
  detail.value = null;
  detailId.value = device.id;
  actionError.value = '';
  await loadDetail();
}
function setDetailOpen(open: boolean): void {
  if (!open) closeDetail();
}
function setAssignOpen(open: boolean): void {
  if (!open && !assignBusy.value) closeAssign();
}
function setEditOpen(open: boolean): void {
  if (!open) editingDevice.value = null;
}
function setClassroomOpen(open: boolean): void {
  if (!open) showClassroomModal.value = false;
}
function closeDetail(): void {
  detailController?.abort();
  detailId.value = '';
  detail.value = null;
  detailError.value = '';
}
async function deviceAction(action: DeviceAction): Promise<void> {
  const target = detail.value;
  if (
    !target ||
    !canDevice(target, action) ||
    actionBusy.value ||
    detailLoading.value ||
    detailError.value
  )
    return;
  if (action === 'assign') {
    await openAssign(target);
    return;
  }
  if (action === 'edit') {
    openEditDevice(target);
    return;
  }
  if (action === 'enroll') {
    await runDeviceAction(action, target);
    return;
  }
  const labels = {
    revoke: 'revokeDevice',
    end_session: 'endSession',
    cancel_assignment: 'cancelAssignment',
    retry_recovery: 'retryRecovery',
  };
  confirmation.value = {
    title: t(`education.${labels[action]}`),
    description: t(`education.confirmDevice_${action}`),
    run: () => runDeviceAction(action, target),
  };
}

async function runDeviceAction(
  action: Exclude<DeviceAction, 'assign' | 'edit'>,
  observed: DeviceDetail,
): Promise<void> {
  const target = detail.value;
  if (!target || actionBusy.value || detailLoading.value || detailError.value) return;
  if (
    target.id !== observed.id ||
    target.stateVersion !== observed.stateVersion ||
    !canDevice(target, action)
  ) {
    actionError.value = t('education.deviceReadinessChanged');
    return;
  }
  const ctx = context();
  const session = target.sessions.find((item) => item.status !== 'CLOSED');
  if (!session && (action === 'end_session' || action === 'cancel_assignment')) {
    actionError.value = t('education.deviceReadinessChanged');
    await loadDetail();
    return;
  }
  actionBusy.value = true;
  actionError.value = '';
  try {
    if (action === 'enroll') {
      const result = await deviceApi.enroll(ctx.org, target.id);
      if (ctx.current()) enrollments.value.set(target.id, result);
    } else if (action === 'revoke') {
      await deviceApi.revoke(ctx.org, target.id);
      if (ctx.current()) enrollments.value.delete(target.id);
    } else if (action === 'retry_recovery')
      await deviceApi.retryRecovery(ctx.org, target.id, target.stateVersion);
    else if (session && action === 'cancel_assignment')
      await deviceApi.cancelAssignment(ctx.org, target.id, session.id, target.stateVersion);
    else if (session) await deviceApi.endSession(ctx.org, target.id, session.id);
    if (ctx.current()) {
      toast.show(
        t(`education.deviceAction_${action}`),
        action === 'end_session' || action === 'retry_recovery' ? 'info' : 'success',
      );
      await refresh();
      if (detailId.value === target.id) await loadDetail();
    }
  } catch (failure) {
    if (ctx.current()) {
      actionError.value = issue(failure);
      if (failure instanceof ApiError && failure.status === 409 && detailId.value === target.id)
        await loadDetail();
    }
  } finally {
    if (ctx.current()) actionBusy.value = false;
  }
}
watch(
  [() => workspace.organizationId, () => workspace.revision, coreAdminSessionEpoch],
  () => {
    offset.value = 0;
    classroomOffset.value = 0;
    selectedClassroomId.value = '';
    selectedStatus.value = '';
    searchQuery.value = '';
    classroomSearch.value = '';
    showArchived.value = false;
    newClassroomName.value = '';
    editingClassroomId.value = null;
    editingClassroomName.value = '';
    createName.value = '';
    createNumber.value = '';
    createClassroomId.value = '';
    editName.value = '';
    editNumber.value = '';
    editClassroomId.value = '';
    assignStudentId.value = '';
    rosterSearch.value = '';
    closeDetail();
    historyDevice.value = null;
    closeAssign();
    editingDevice.value = null;
    enrollments.value.clear();
    showCreate.value = false;
    showClassroomModal.value = false;
    confirmation.value = null;
    actionBusy.value = false;
    assignBusy.value = false;
    classroomBusy.value = false;
    createBusy.value = false;
    editBusy.value = false;
    actionError.value = '';
    assignError.value = '';
    classroomError.value = '';
    createError.value = '';
    editError.value = '';
  },
  { flush: 'sync' },
);
watch(
  [() => workspace.organizationId, () => workspace.context?.personId],
  ([org, person], _, onCleanup) => {
    if (!org || !person) return;
    const unsubscribe = realtimeClient.subscribe('user:' + person, (event) => {
      if (event.organizationId !== org || event.eventType !== 'classroom.session.updated') return;
      if (detailId.value && !detailLoading.value) void loadDetail();
      else if (!loading.value) void refresh();
    });
    onCleanup(unsubscribe);
  },
  { immediate: true },
);
const poll = setInterval(() => {
  if (
    !workspace.organizationId ||
    actionBusy.value ||
    assignBusy.value ||
    editBusy.value ||
    confirmation.value
  )
    return;
  if (detailId.value && !detailLoading.value) void loadDetail();
  else if (!detailId.value && !loading.value) void refresh();
}, 10000);
onScopeDispose(() => {
  active = false;
  clearInterval(poll);
  detailController?.abort();
  rosterController?.abort();
  if (searchTimer) clearTimeout(searchTimer);
});

watch([selectedClassroomId, selectedStatus], () => {
  offset.value = 0;
});

function resetFilters(): void {
  if (searchTimer) clearTimeout(searchTimer);
  selectedClassroomId.value = '';
  selectedStatus.value = '';
  searchQuery.value = '';
  offset.value = 0;
  void refresh();
}

// Search debounce
let searchTimer: ReturnType<typeof setTimeout> | null = null;
watch(searchQuery, () => {
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    offset.value = 0;
    void refresh();
  }, 300);
});

function statusVariant(status: DeviceStatus): EducationBadgeVariant {
  switch (status) {
    case 'AVAILABLE':
      return 'success';
    case 'ACTIVE':
      return 'primary';
    case 'SYNCING_IN':
    case 'SYNCING_OUT':
    case 'CLEANUP':
      return 'info';
    case 'PREPARING':
    case 'RESERVED':
      return 'warning';
    case 'RECOVERY_REQUIRED':
    case 'ERROR':
      return 'danger';
    case 'OFFLINE':
    default:
      return 'neutral';
  }
}

function formatDate(iso: string | null): string {
  if (!iso) return '—';
  try {
    return new Date(iso).toLocaleString(locale.value, {
      hour: '2-digit',
      minute: '2-digit',
      day: '2-digit',
      month: '2-digit',
    });
  } catch {
    return iso;
  }
}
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

    <!-- Filters & Classrooms bar -->
    <div
      v-if="data"
      class="edu-filter-bar"
    >
      <div class="edu-filter-bar__fields">
        <AppDropdown
          id="classroom-filter"
          v-model="selectedClassroomId"
          :label="t('education.classroom')"
          show-label
          :options="[
            { value: '', label: t('education.allClassrooms') },
            ...data.classrooms.items.map((c) => ({ value: c.id, label: c.name })),
          ]"
        />
        <AppDropdown
          id="status-filter"
          v-model="selectedStatus"
          :label="t('education.deviceStatus')"
          show-label
          :options="[
            { value: '', label: t('education.allStatuses') },
            ...deviceStates.map((value) => ({
              value,
              label: t(`education.device_${value.toLowerCase()}`),
            })),
          ]"
        />
        <AppInput
          id="search-filter"
          v-model="searchQuery"
          :label="t('education.searchComputers')"
          maxlength="80"
        />
      </div>
      <div class="edu-filter-bar__actions">
        <p
          class="edu-filter-summary"
          role="status"
        >
          {{ t('education.resultsCount', { count: data.devices.items.length }) }}
        </p>
        <AppButton
          v-if="selectedClassroomId || selectedStatus || searchQuery.trim()"
          type="button"
          variant="soft"
          icon="close"
          :label="t('education.resetFilters')"
          @click="resetFilters"
        />
        <AppButton
          :label="t('education.refresh')"
          type="button"
          @click="refresh"
          variant="ghost"
          tooltip
        >
          <AppIcon
            name="restart"
            :size="18"
          />
        </AppButton>
      </div>
    </div>

    <EducationState
      :loading="loading"
      :error="error"
      variant="list"
      @retry="refresh"
    />

    <!-- Create Device Form -->
    <AppCard
      v-if="showCreate && data"
      class="edu-form"
      @submit.prevent="createDevice"
      as="form"
    >
      <h3>{{ t('education.addDevice') }}</h3>
      <div class="edu-form-actions">
        <AppInput
          id="education-device-number"
          v-model="createNumber"
          :label="t('education.deviceNumber')"
          maxlength="40"
          required
        />
        <AppInput
          id="education-device-name"
          v-model="createName"
          :label="t('education.deviceName')"
          maxlength="160"
        />
        <AppDropdown
          id="education-device-classroom"
          v-model="createClassroomId"
          :label="t('education.classroom')"
          show-label
          :options="[
            { value: '', label: t('education.noClassroom') },
            ...data.classrooms.items.map((classroom) => ({
              value: classroom.id,
              label: classroom.name,
            })),
          ]"
        />
        <AppButton
          type="submit"
          :disabled="createBusy"
          variant="primary"
        >
          {{ t('education.save') }}
        </AppButton>
        <AppButton
          type="button"
          @click="showCreate = false"
          variant="soft"
        >
          {{ t('education.cancel') }}
        </AppButton>
      </div>
      <p
        v-if="createError"
        class="edu-error"
        role="alert"
      >
        {{ createError }}
      </p>
    </AppCard>

    <!-- Visual Seats / Workstations Grid -->
    <template v-if="data">
      <EducationState
        v-if="!data.devices.items.length"
        :empty="
          t(
            selectedClassroomId || selectedStatus || searchQuery.trim()
              ? 'education.noSearchResults'
              : 'education.noDevices',
          )
        "
      />
      <div
        v-else
        class="edu-seats-grid"
      >
        <AppCard
          v-for="device in data.devices.items"
          :key="device.id"
          as="article"
          padding="compact"
          class="edu-seat-card"
        >
          <header class="edu-seat-card__header">
            <span class="edu-seat-number">
              {{ device.number }}
            </span>
            <AppBadge
              :variant="statusVariant(device.status)"
              size="s"
            >
              {{ t(`education.device_${device.status.toLowerCase()}`) }}
            </AppBadge>
          </header>

          <div class="edu-seat-card__body">
            <h4 class="edu-seat-name">
              {{ device.name || t('education.computerNumber', { number: device.number }) }}
            </h4>
            <p class="edu-subtle">
              {{ device.classroomName || t('education.noClassroom') }}
            </p>

            <div
              v-if="device.lastSeenAt"
              class="edu-seat-meta"
            >
              <span>{{ t('education.lastSeen') }}:</span>
              <strong>{{ formatDate(device.lastSeenAt) }}</strong>
            </div>

            <!-- Enrollment code badge -->
            <div
              v-if="enrollments.get(device.id)"
              class="edu-invite-pill"
            >
              <span>{{ t('education.generateEnrollment') }}:</span>
              <code>{{ enrollments.get(device.id)?.code }}</code>
            </div>

            <!-- Recovery required alert -->
            <div
              v-if="device.status === 'RECOVERY_REQUIRED' || device.status === 'ERROR'"
              class="edu-error-badge"
            >
              <AppIcon
                name="alert-triangle"
                :size="16"
              />
              {{ t('education.syncProblem') }}
            </div>
          </div>

          <footer class="edu-seat-card__actions">
            <AppButton
              :label="t('education.deviceDetails')"
              type="button"
              @click="openDetail(device)"
              variant="primary"
              size="s"
              tooltip
            >
              <AppIcon
                name="info"
                :size="18"
              />
            </AppButton>
            <AppButton
              :label="t('education.deviceHistory')"
              type="button"
              @click="historyDevice = device"
              variant="soft"
              size="s"
              tooltip
            >
              <AppIcon
                name="history"
                :size="18"
              />
            </AppButton>
          </footer>
        </AppCard>
      </div>

      <!-- Pagination -->
      <div
        v-if="offset || data.devices.nextOffset !== null"
        class="edu-form-actions"
      >
        <AppButton
          v-if="offset"
          type="button"
          @click="offset = Math.max(0, offset - 50)"
          variant="soft"
        >
          {{ t('education.back') }}
        </AppButton>
        <AppButton
          v-if="data.devices.nextOffset !== null"
          type="button"
          @click="offset = data.devices.nextOffset ?? 0"
          variant="soft"
        >
          {{ t('education.loadMore') }}
        </AppButton>
      </div>
    </template>

    <AppDialog
      :model-value="Boolean(detailId)"
      :title="t('education.deviceDetails')"
      size="l"
      @update:model-value="setDetailOpen"
    >
      <div class="edu-dialog-stack">
        <p
          v-if="detailLoading && !detail"
          class="edu-subtle"
        >
          {{ t('education.loading') }}
        </p>
        <p
          v-if="detailError"
          class="edu-error"
          role="alert"
        >
          {{ detailError }}
        </p>
        <p
          v-if="actionError"
          class="edu-error"
          role="alert"
        >
          {{ actionError }}
        </p>
        <DeviceDetailsPanel
          v-if="detail"
          :device="detail"
          :busy="actionBusy || detailLoading || !!detailError"
          :enrollment="enrollments.get(detail.id)"
          @action="deviceAction"
        />
        <div class="edu-form-actions">
          <AppButton
            :label="t('education.refresh')"
            type="button"
            :disabled="detailLoading"
            @click="loadDetail"
            variant="soft"
            tooltip
          >
            <AppIcon
              name="restart"
              :size="18"
            />
          </AppButton>
          <AppButton
            type="button"
            @click="closeDetail"
            variant="soft"
          >
            {{ t('education.back') }}
          </AppButton>
        </div>
      </div>
    </AppDialog>

    <AppDialog
      :model-value="Boolean(assignDevice)"
      :title="
        assignDevice
          ? `${t('education.assignStudent')}: ${assignDevice.number} (${assignDevice.name})`
          : t('education.assignStudent')
      "
      :description="t('education.assignHint')"
      size="l"
      @update:model-value="setAssignOpen"
    >
      <div class="edu-dialog-stack">
        <AppInput
          id="roster-search"
          v-model="rosterSearch"
          :label="t('education.searchStudents')"
          maxlength="80"
        />
        <EducationState
          :loading="rosterLoading"
          :error="rosterError"
          :empty="filteredRoster.length ? undefined : t('education.noPeople')"
          @retry="loadRoster"
        />
        <div
          v-if="filteredRoster.length"
          class="edu-roster-list"
        >
          <button
            v-for="student in filteredRoster"
            :key="student.id"
            type="button"
            :aria-pressed="assignStudentId === student.id"
            class="edu-roster-item"
            :class="{ 'edu-roster-item--selected': assignStudentId === student.id }"
            @click="assignStudentId = student.id"
          >
            <strong>{{ student.name || student.id }}</strong>
            <span class="edu-subtle">{{ student.id.slice(0, 8) }}</span>
          </button>
        </div>
        <div class="edu-form-actions">
          <AppButton
            type="button"
            :disabled="assignBusy || detailLoading || !assignAllowed || !assignStudentId"
            @click="assign"
            variant="primary"
          >
            {{ t('education.startPreparation') }}
          </AppButton>
          <AppButton
            type="button"
            :disabled="assignBusy"
            @click="closeAssign"
            variant="soft"
          >
            {{ t('education.cancel') }}
          </AppButton>
        </div>
        <p
          v-if="assignError || (!detailLoading && !assignAllowed)"
          class="edu-error"
          role="alert"
        >
          {{ assignError || t('education.deviceReadinessChanged') }}
        </p>
      </div>
    </AppDialog>

    <AppDialog
      :model-value="Boolean(editingDevice)"
      :title="t('education.editDevice')"
      :description="editingDevice?.number"
      @update:model-value="setEditOpen"
    >
      <form
        class="edu-dialog-form"
        @submit.prevent="saveEditDevice"
      >
        <AppInput
          id="edit-device-number"
          v-model="editNumber"
          :label="t('education.deviceNumber')"
          maxlength="40"
          required
        />
        <AppInput
          id="edit-device-name"
          v-model="editName"
          :label="t('education.deviceName')"
          maxlength="160"
        />
        <AppDropdown
          id="edit-device-classroom"
          v-model="editClassroomId"
          :label="t('education.classroom')"
          :options="[
            { value: '', label: t('education.noClassroom') },
            ...(data?.classrooms.items ?? []).map((c) => ({ value: c.id, label: c.name })),
          ]"
          show-label
        />
        <div class="edu-form-actions">
          <AppButton
            type="submit"
            :disabled="editBusy || detailLoading || !canDevice(detail, 'edit')"
            variant="primary"
          >
            {{ t('education.save') }}
          </AppButton>
          <AppButton
            type="button"
            @click="editingDevice = null"
            variant="soft"
          >
            {{ t('education.cancel') }}
          </AppButton>
        </div>
        <p
          v-if="editError"
          class="edu-error"
          role="alert"
        >
          {{ editError }}
        </p>
      </form>
    </AppDialog>

    <AppDialog
      :model-value="Boolean(showClassroomModal && data)"
      :title="t('education.manageClassrooms')"
      size="l"
      @update:model-value="setClassroomOpen"
    >
      <div class="edu-dialog-stack">
        <form
          class="edu-inline-form"
          @submit.prevent="createClassroom"
        >
          <AppInput
            id="new-classroom-name"
            v-model="newClassroomName"
            :label="t('education.classroomName')"
            maxlength="160"
            required
          />
          <AppButton
            type="submit"
            :disabled="classroomBusy"
            variant="primary"
          >
            {{ t('education.createClassroom') }}
          </AppButton>
        </form>

        <p
          v-if="classroomError"
          class="edu-error"
          role="alert"
        >
          {{ classroomError }}
        </p>

        <AppInput
          id="classroom-search"
          v-model="classroomSearch"
          :label="t('education.searchClassrooms')"
          maxlength="80"
        />
        <AppCheckbox
          id="classroom-show-archived"
          v-model="showArchived"
          :label="t('education.showArchived')"
        />
        <EducationState
          :loading="classroomResource.loading.value"
          :error="classroomResource.error.value"
          @retry="classroomResource.refresh"
        />
        <ul class="edu-list">
          <li
            v-for="classroom in classroomResource.data.value?.items ?? []"
            :key="classroom.id"
            class="edu-list__item"
          >
            <div
              v-if="editingClassroomId === classroom.id"
              class="edu-inline-form"
            >
              <AppInput
                :id="`rename-${classroom.id}`"
                v-model="editingClassroomName"
                :label="t('education.classroomName')"
                maxlength="160"
                required
              />
              <AppButton
                type="button"
                :disabled="classroomBusy"
                @click="renameClassroom(classroom)"
                variant="primary"
              >
                {{ t('education.save') }}
              </AppButton>
              <AppButton
                type="button"
                @click="editingClassroomId = null"
                variant="soft"
              >
                {{ t('education.cancel') }}
              </AppButton>
            </div>
            <div
              v-else
              class="edu-list__main"
            >
              <strong>{{ classroom.name }}</strong>
              <span class="edu-subtle">{{ formatDate(classroom.createdAt) }}</span>
            </div>
            <div
              v-if="editingClassroomId !== classroom.id"
              class="edu-form-actions"
            >
              <AppButton
                :label="t('education.edit')"
                v-if="!classroom.archivedAt"
                type="button"
                :disabled="classroomBusy"
                @click="
                  editingClassroomId = classroom.id;
                  editingClassroomName = classroom.name;
                "
                variant="soft"
                size="s"
                tooltip
              >
                <AppIcon
                  name="pencil"
                  :size="18"
                />
              </AppButton>
              <AppButton
                type="button"
                :disabled="classroomBusy"
                @click="
                  classroom.archivedAt ? restoreClassroom(classroom) : requestArchive(classroom)
                "
                variant="soft"
                size="s"
              >
                {{ t(classroom.archivedAt ? 'education.restoreClassroom' : 'education.archive') }}
              </AppButton>
            </div>
          </li>
        </ul>
        <div class="edu-form-actions">
          <AppButton
            v-if="classroomOffset"
            type="button"
            @click="classroomOffset = Math.max(0, classroomOffset - 50)"
            variant="soft"
          >
            {{ t('education.back') }}
          </AppButton>
          <AppButton
            v-if="classroomResource.data.value?.nextOffset != null"
            type="button"
            @click="classroomOffset = classroomResource.data.value?.nextOffset ?? 0"
            variant="soft"
          >
            {{ t('education.loadMore') }}
          </AppButton>
        </div>

        <div class="edu-form-actions">
          <AppButton
            type="button"
            @click="showClassroomModal = false"
            variant="soft"
          >
            {{ t('education.back') }}
          </AppButton>
        </div>
      </div>
    </AppDialog>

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

.edu-seat-card {
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: var(--space-12);
  min-width: 0;
}

.edu-seat-card__header {
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.edu-seat-number {
  font-size: var(--type-h2-size);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
  color: var(--accent-text);
}

.edu-seat-name {
  margin: 0;
  font-size: var(--type-body-large-size);
  line-height: var(--type-body-large-line);
  font-weight: var(--type-body-large-emphasis-weight);
}

.edu-seat-meta {
  display: flex;
  gap: var(--space-8);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  margin-top: var(--space-4);
}

.edu-invite-pill {
  margin-top: var(--space-8);
  padding: var(--space-4) var(--space-8);
  background: var(--surface-2);
  border-radius: var(--radius-control-s);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-4);
}

.edu-error-badge {
  display: flex;
  align-items: flex-start;
  gap: var(--space-6);
  margin-top: var(--space-8);
  color: var(--danger-text);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.edu-error-badge > svg {
  flex: none;
}

.edu-seat-card__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-6);
  border-top: 1px solid var(--border);
  padding-top: var(--space-12);
}

.edu-roster-list {
  max-height: 220px;
  overflow-y: auto;
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  margin: var(--space-12) 0;
}

.edu-roster-item {
  width: 100%;
  padding: var(--space-8) var(--space-12);
  display: flex;
  justify-content: space-between;
  gap: var(--space-8);
  cursor: pointer;
  border: 0;
  border-bottom: 1px solid var(--border);
  background: transparent;
  color: var(--text-1);
  font: inherit;
  text-align: left;
}

.edu-roster-item:hover {
  background: var(--surface-2);
}

.edu-roster-item--selected {
  background: var(--surface-2);
  box-shadow: inset 2px 0 0 var(--focus-border);
}

.edu-inline-form {
  display: flex;
  gap: var(--space-8);
  align-items: flex-end;
}
@media (max-width: 600px) {
  .edu-inline-form {
    flex-wrap: wrap;
  }
}
.edu-dialog-form,
.edu-dialog-stack {
  display: grid;
  gap: var(--space-16);
}
</style>
