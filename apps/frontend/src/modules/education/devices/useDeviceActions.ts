import { computed, onScopeDispose, ref, watch, type Ref } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { useToast } from '@/shared/composables/useToast';
import { educationApi } from '../api';
import { useEducationError } from '../resources';
import { useEducationI18n } from '../i18n';
import { useEducationWorkspace } from '../workspace';
import {
  canDevice,
  deviceApi,
  type DeviceAction,
  type DeviceDetail,
  type DeviceEnrollment,
} from './api';
import { deviceActionLabelKeys } from './deviceActionLabels';
import { useDeviceContext } from './deviceContext';

interface DeviceActionOptions {
  detail: Ref<DeviceDetail | null>;
  detailId: Ref<string>;
  detailLoading: Ref<boolean>;
  detailError: Ref<string>;
  loadDetail: () => Promise<void>;
  refresh: () => Promise<void>;
  confirm: (entry: { title: string; description: string; run: () => Promise<void> }) => void;
  openEdit: (device: DeviceDetail) => void;
}

export function useDeviceActions(options: DeviceActionOptions) {
  const { detail, detailId, detailLoading, detailError, loadDetail, refresh, confirm, openEdit } =
    options;
  const workspace = useEducationWorkspace();
  const { context } = useDeviceContext();
  const { t } = useEducationI18n();
  const issue = useEducationError();
  const toast = useToast();

  const actionError = ref('');
  const actionBusy = ref(false);
  const enrollments = ref(new Map<string, DeviceEnrollment>());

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
      openEdit(target);
      return;
    }
    if (action === 'enroll') {
      await runDeviceAction(action, target);
      return;
    }
    confirm({
      title: t(`education.${deviceActionLabelKeys[action]}`),
      description: t(`education.confirmDevice_${action}`),
      run: () => runDeviceAction(action, target),
    });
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

  function reset(): void {
    actionBusy.value = false;
    assignBusy.value = false;
    actionError.value = '';
    assignError.value = '';
    rosterSearch.value = '';
    assignStudentId.value = '';
    enrollments.value.clear();
    closeAssign();
  }

  watch([() => workspace.organizationId, () => workspace.revision, coreAdminSessionEpoch], reset, {
    flush: 'sync',
  });

  onScopeDispose(() => {
    rosterController?.abort();
  });

  return {
    actionError,
    actionBusy,
    enrollments,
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
    deviceAction,
    runDeviceAction,
    reset,
  };
}
