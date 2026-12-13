import { computed, ref, watch, type Ref } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  workspaceApi,
  type WorkspaceDashboardResponse,
  type WorkspacePreferences,
} from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import { useOperationsCenter } from './useOperationsCenter';

const limitKey = 'dashboard.recentOperations.limit';
const limits = [5, 10, 20] as const;
const options = limits.map((limit) => ({ value: String(limit), label: String(limit) }));

function readLimit(response: WorkspacePreferences) {
  return limits.find((limit) => response.preferences[limitKey] === limit) ?? limits[0];
}

export function useRecentOperations(dashboard: Readonly<Ref<WorkspaceDashboardResponse | null>>) {
  const center = useOperationsCenter();
  const toast = useToast();
  const limit = ref<number>(limits[0]);
  const busy = ref(false);
  const unavailable = ref(false);
  const operations = computed(() => center.operations.slice(0, limit.value));
  // The shell already owns the collection. A second operation query is unnecessary.
  const organization = computed(() => {
    const id = center.organizationId;
    return id && id === dashboard.value?.organizationId && center.operations.length > limits[0]
      ? id
      : null;
  });
  let controller: AbortController | undefined;

  async function load() {
    const id = organization.value;
    if (!id || busy.value) return;
    const { signal } = (controller = new AbortController());
    busy.value = true;
    try {
      const result = await workspaceApi.getPreferences(id, signal);
      if (!signal.aborted) {
        limit.value = readLimit(result);
        unavailable.value = false;
      }
    } catch (error) {
      if (!signal.aborted) {
        unavailable.value = true;
        toast.error(resolveErrorMessage(error));
      }
    } finally {
      if (!signal.aborted) busy.value = false;
    }
  }

  watch(
    [organization, coreAdminSessionEpoch],
    (_, _previous, onCleanup) => {
      onCleanup(() => {
        controller?.abort();
        controller = undefined;
      });
      busy.value = false;
      unavailable.value = false;
      limit.value = limits[0];
      void load();
    },
    { immediate: true, flush: 'sync' },
  );

  async function selectLimit(value: string | string[]) {
    const id = organization.value;
    const signal = controller?.signal;
    const selected = limits.find((limit) => String(limit) === value);
    if (
      !id ||
      !signal ||
      signal.aborted ||
      busy.value ||
      unavailable.value ||
      !selected ||
      selected === limit.value
    )
      return;
    busy.value = true;
    try {
      const result = await workspaceApi.updatePreferences(
        { key: limitKey, value: selected, scope: 'organization' },
        id,
      );
      if (!signal.aborted) limit.value = readLimit(result);
    } catch (error) {
      if (!signal.aborted) toast.error(resolveErrorMessage(error));
    } finally {
      if (!signal.aborted) busy.value = false;
    }
  }

  return {
    operations,
    limit,
    options,
    busy,
    unavailable,
    canChoose: computed(() => !!organization.value),
    selectLimit,
    load,
  };
}
