import { onScopeDispose, watch, type Ref } from 'vue';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useEducationWorkspace } from '../workspace';

interface DeviceRealtimeOptions {
  detailId: Ref<string>;
  detailLoading: Ref<boolean>;
  loading: Ref<boolean>;
  actionBusy: Ref<boolean>;
  assignBusy: Ref<boolean>;
  editBusy: Ref<boolean>;
  confirmation: { value: unknown };
  loadDetail: () => Promise<void>;
  refresh: () => Promise<void>;
}

export function useDeviceRealtime(options: DeviceRealtimeOptions) {
  const workspace = useEducationWorkspace();
  let syncBusy = false;

  async function runSync(operation: () => Promise<void>): Promise<void> {
    if (syncBusy) return;
    syncBusy = true;
    try {
      await operation();
    } finally {
      syncBusy = false;
    }
  }

  watch(
    [() => workspace.organizationId, () => workspace.context?.personId],
    ([org, person], _, onCleanup) => {
      if (!org || !person) return;
      const unsubscribe = realtimeClient.subscribe('user:' + person, (event) => {
        if (event.organizationId !== org || event.eventType !== 'classroom.session.updated') return;
        if (options.detailId.value && !options.detailLoading.value)
          void runSync(options.loadDetail);
        else if (!options.loading.value) void runSync(options.refresh);
      });
      onCleanup(unsubscribe);
    },
    { immediate: true },
  );

  const poll = setInterval(() => {
    if (document.hidden) return;
    if (
      !workspace.organizationId ||
      options.actionBusy.value ||
      options.assignBusy.value ||
      options.editBusy.value ||
      options.confirmation.value
    )
      return;
    if (options.detailId.value && !options.detailLoading.value) void runSync(options.loadDetail);
    else if (!options.detailId.value && !options.loading.value) void runSync(options.refresh);
  }, 10000);

  onScopeDispose(() => {
    clearInterval(poll);
  });
}
