import { onScopeDispose } from 'vue';
import { coreAdminSession } from '@/core/admin/session';
import { useEducationWorkspace } from '../workspace';

export interface DeviceOperationContext {
  org: string;
  current: () => boolean;
}

export function useDeviceContext() {
  const workspace = useEducationWorkspace();
  let active = true;
  onScopeDispose(() => {
    active = false;
  });
  function context(): DeviceOperationContext {
    const org = workspace.organizationId;
    const epoch = coreAdminSession.epoch();
    const revision = workspace.revision;
    return {
      org,
      current: () =>
        active &&
        org === workspace.organizationId &&
        epoch === coreAdminSession.epoch() &&
        revision === workspace.revision,
    };
  }
  return { context };
}
