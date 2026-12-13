import { coreAdminSession } from '@/core/admin/session';
import { useSessionOperation } from '@/shared/composables/useSessionOperation';

export function useAdminOperation() {
  return useSessionOperation(coreAdminSession.epoch);
}
