import { onScopeDispose, ref, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { useEducationFeedback } from '../resources';
import { useEducationWorkspace } from '../workspace';
import { useWorkspaceResource } from '@/modules/workspace/useWorkspaceResource';
import { deviceApi, type DeviceDetail } from './api';
import { useDeviceContext } from './deviceContext';

export function useDeviceDetail() {
  const workspace = useEducationWorkspace();
  const { context } = useDeviceContext();
  const { issue } = useEducationFeedback();

  const detail = ref<DeviceDetail | null>(null);
  const detailId = ref('');
  const detailLoading = ref(false);
  const detailError = ref('');
  let controller: AbortController | null = null;
  let generation = 0;

  async function loadDetail(): Promise<void> {
    if (!detailId.value) return;
    controller?.abort();
    const request = new AbortController();
    controller = request;
    const version = ++generation;
    const ctx = context();
    const id = detailId.value;
    detailLoading.value = true;
    detailError.value = '';
    try {
      const result = await deviceApi.device(ctx.org, id, request.signal);
      if (
        ctx.current() &&
        !request.signal.aborted &&
        version === generation &&
        detailId.value === id
      )
        detail.value = result;
    } catch (failure) {
      if (ctx.current() && !request.signal.aborted && version === generation) {
        if (failure instanceof ApiError && [401, 403, 404].includes(failure.status))
          detail.value = null;
        detailError.value = issue(failure);
      }
    } finally {
      if (ctx.current() && !request.signal.aborted && version === generation)
        detailLoading.value = false;
    }
  }

  useWorkspaceResource(
    'education-devices',
    'deviceId',
    () => workspace.organizationId,
    (_org, id) => openDetail(id),
    () => detailId.value,
    closeDetail,
  );

  async function openDetail(id: string): Promise<void> {
    detail.value = null;
    detailId.value = id;
    await loadDetail();
  }

  function closeDetail(): void {
    controller?.abort();
    generation++;
    detailId.value = '';
    detail.value = null;
    detailError.value = '';
    detailLoading.value = false;
  }

  function setDetailOpen(open: boolean): void {
    if (!open) closeDetail();
  }

  watch(
    [() => workspace.organizationId, () => workspace.revision, coreAdminSessionEpoch],
    closeDetail,
    { flush: 'sync' },
  );

  onScopeDispose(closeDetail);

  return {
    detail,
    detailId,
    detailLoading,
    detailError,
    loadDetail,
    openDetail,
    closeDetail,
    setDetailOpen,
  };
}
