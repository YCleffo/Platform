import { ref, shallowRef, type Ref, type ShallowRef } from 'vue';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useAdminOperation } from '../useAdminOperation';

export interface SuperadminList<T> {
  items: ShallowRef<T[]>;
  loading: Ref<boolean>;
  error: Ref<string>;
  load: () => Promise<void>;
}

export function useSuperadminList<T>(loader: () => Promise<T[]>): SuperadminList<T> {
  const guard = useAdminOperation();
  const items = shallowRef<T[]>([]);
  const loading = ref(true);
  const error = ref('');

  async function load(): Promise<void> {
    const op = guard.begin();
    loading.value = true;
    error.value = '';
    try {
      const data = await loader();
      if (!guard.current(op)) return;
      items.value = data;
    } catch (caught) {
      if (!guard.current(op)) return;
      error.value = resolveErrorMessage(caught);
    } finally {
      if (guard.current(op)) loading.value = false;
    }
  }

  return { items, loading, error, load };
}
