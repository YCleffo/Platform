import { ref, shallowRef } from 'vue';
import { platformAdminApi, type ServiceHealthItem } from '@/shared/api/core/platformAdmin';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useAdminOperation } from '../useAdminOperation';

export function useSuperadminHealth() {
  const toast = useToast();
  const guard = useAdminOperation();
  const healthItems = shallowRef<ServiceHealthItem[]>([]);
  const refreshingHealth = ref(false);

  async function load(): Promise<void> {
    const op = guard.begin();
    refreshingHealth.value = true;
    try {
      const items = await platformAdminApi.getServicesHealth();
      if (!guard.current(op)) return;
      healthItems.value = items;
    } catch (caught) {
      if (!guard.current(op)) return;
      toast.error(resolveErrorMessage(caught));
    } finally {
      if (guard.current(op)) refreshingHealth.value = false;
    }
  }

  return { healthItems, refreshingHealth, load };
}
