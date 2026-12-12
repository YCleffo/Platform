import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  platformAdminApi,
  type CoreDiskCapacity,
  type ServiceHealthItem,
} from '@/shared/api/core/platformAdmin';
import { resolveErrorMessage } from '@/shared/errors/humanize';

export function usePlatformHealthAccess() {
  const auth = useAdminAuthStore();
  return computed(() => auth.isAuthenticated && auth.roles.includes('core.superadmin'));
}

export function useSuperadminHealth() {
  const canViewHealth = usePlatformHealthAccess();
  const healthItems = shallowRef<ServiceHealthItem[]>([]);
  const diskCapacity = shallowRef<CoreDiskCapacity | null>(null);
  const refreshingHealth = ref(false);
  const healthError = ref<string | null>(null);
  let controller: AbortController | undefined;

  async function load(): Promise<void> {
    if (!canViewHealth.value || refreshingHealth.value) return;
    const request = new AbortController();
    controller = request;
    const epoch = coreAdminSessionEpoch.value;
    const isCurrent = () =>
      !request.signal.aborted && epoch === coreAdminSessionEpoch.value && canViewHealth.value;
    refreshingHealth.value = true;
    healthError.value = null;
    const [checks, disk] = await Promise.allSettled([
      platformAdminApi.getServicesHealth(request.signal),
      platformAdminApi.getCoreDiskCapacity(request.signal),
    ]);
    if (!isCurrent()) return;
    if (checks.status === 'fulfilled') healthItems.value = checks.value;
    else healthError.value = resolveErrorMessage(checks.reason) || null;
    diskCapacity.value = disk.status === 'fulfilled' ? disk.value : null;
    refreshingHealth.value = false;
    controller = undefined;
  }

  watch(
    [canViewHealth, coreAdminSessionEpoch],
    ([allowed]) => {
      controller?.abort();
      controller = undefined;
      refreshingHealth.value = false;
      healthItems.value = [];
      diskCapacity.value = null;
      healthError.value = null;
      if (allowed) void load();
    },
    { immediate: true },
  );
  onScopeDispose(() => {
    controller?.abort();
  });

  return { canViewHealth, healthItems, diskCapacity, refreshingHealth, healthError, load };
}
