import { computed, ref, watch, type Ref } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { useToast } from '@/shared/composables/useToast';
import { useEducationFeedback } from '../resources';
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
  const { issue } = useEducationFeedback();
  const toast = useToast();

  const actionError = ref('');
  const actionBusy = ref(false);
  const enrollments = ref(new Map<string, DeviceEnrollment>());

  const assignDevice = ref<DeviceDetail | null>(null);
  const assignBusy = ref(false);
  const assignError = ref('');

  function closeAssign(): void {
    assignDevice.value = null;
  }

  const assignAllowed = computed(
    () =>
      !!detail.value &&
      detail.value.id === assignDevice.value?.id &&
      canDevice(detail.value, 'assign'),
  );

  async function assign(studentId: string): Promise<void> {
    const target = detail.value;
    if (assignBusy.value || detailLoading.value || !target || !assignAllowed.value || !studentId)
      return;
    assignBusy.value = true;
    assignError.value = '';
    const ctx = context();
    try {
      await deviceApi.startSession(ctx.org, target.id, studentId, target.stateVersion);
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
      assignError.value = '';
      assignDevice.value = target;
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
    enrollments.value.clear();
    closeAssign();
  }

  watch([() => workspace.organizationId, () => workspace.revision, coreAdminSessionEpoch], reset, {
    flush: 'sync',
  });

  return {
    actionError,
    actionBusy,
    enrollments,
    assignDevice,
    assignBusy,
    assignError,
    closeAssign,
    assignAllowed,
    assign,
    deviceAction,
    runDeviceAction,
    reset,
  };
}
