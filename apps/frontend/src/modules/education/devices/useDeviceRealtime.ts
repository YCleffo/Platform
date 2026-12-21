import { watch, type Ref } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { subscribeUserEvents } from '@/shared/realtime/userChannel';
import { useEducationWorkspace } from '../workspace';
import type { Device, DeviceDetail } from './api';

interface DeviceRealtimeOptions {
  detailId: Ref<string>;
  detail: Readonly<Ref<DeviceDetail | null>>;
  devices: Readonly<Ref<readonly Device[]>>;
  statusFilter: Ref<string>;
  detailLoading: Ref<boolean>;
  loading: Ref<boolean>;
  blocked: Readonly<Ref<boolean>>;
  loadDetail: () => Promise<void>;
  refresh: () => Promise<void>;
}

// The server derives OFFLINE from the last heartbeat, so a stopped agent cannot
// send the event that would invalidate an AVAILABLE row.
const heartbeatLifetime = 90_000;

export function useDeviceRealtime(options: DeviceRealtimeOptions) {
  const workspace = useEducationWorkspace();
  watch(
    [
      () => workspace.organizationId,
      () => workspace.context?.personId,
      () => workspace.revision,
      coreAdminSessionEpoch,
    ],
    ([org, person], _, onCleanup) => {
      if (!org || !person) return;
      let active = true;
      let inFlight = false;
      let listDirty = false;
      let detailDirty = '';
      let scheduled: ReturnType<typeof setTimeout> | undefined;
      let expiry: ReturnType<typeof setTimeout> | undefined;

      function canRead() {
        return active && !document.hidden && navigator.onLine && !options.blocked.value;
      }

      function pending() {
        const id = options.detailId.value;
        return id
          ? detailDirty === id && !options.detailLoading.value
          : listDirty && !options.loading.value;
      }

      async function flush() {
        scheduled = undefined;
        if (!canRead() || inFlight || !pending()) return;
        inFlight = true;
        try {
          if (options.detailId.value) {
            detailDirty = '';
            await options.loadDetail();
          } else {
            listDirty = false;
            await options.refresh();
          }
        } finally {
          inFlight = false;
          schedule();
        }
      }

      function schedule() {
        if (scheduled === undefined && canRead() && !inFlight && pending()) {
          scheduled = setTimeout(() => void flush(), 200);
        }
      }

      function invalidate(deviceId?: string) {
        if (!active) return;
        listDirty = true;
        const id = options.detailId.value;
        if (id && (!deviceId || id === deviceId)) detailDirty = id;
        schedule();
      }

      function checkExpiry() {
        clearTimeout(expiry);
        const detail = options.detail.value;
        const selected = options.detailId.value;
        const rows = selected
          ? detail?.online
            ? [detail]
            : []
          : options.devices.value.filter((row) => row.status === 'AVAILABLE');
        // An offline filter can gain rows which were previously outside the page.
        let delay =
          !selected && options.statusFilter.value === 'OFFLINE' ? heartbeatLifetime : Infinity;
        const estimated = workspace.estimatedNow();
        const now = Number.isFinite(estimated) ? estimated : Date.now();
        for (const row of rows) {
          if (!row.lastSeenAt) continue;
          const remaining = Date.parse(row.lastSeenAt) + heartbeatLifetime - now;
          // If the local clock differs, keep the server authoritative and avoid a tight retry loop.
          delay = Math.min(delay, remaining > 0 ? remaining : heartbeatLifetime, heartbeatLifetime);
        }
        if (Number.isFinite(delay)) expiry = setTimeout(() => invalidate(), delay + 250);
      }

      const stopExpiry = watch(
        [options.detailId, options.detail, options.devices, options.statusFilter],
        checkExpiry,
        { immediate: true },
      );
      const stopBusy = watch(
        [options.detailId, options.blocked, options.loading, options.detailLoading],
        schedule,
      );
      const unsubscribe = subscribeUserEvents(
        { organizationId: org, personId: person },
        (event) => {
          if (
            event.eventType === 'classroom.session.updated' ||
            event.eventType === 'classroom.device.updated'
          ) {
            const id = event.payload.deviceId;
            if (typeof id === 'string') invalidate(id);
          }
        },
        invalidate,
      );
      const recover = () => {
        if (
          !document.hidden &&
          navigator.onLine &&
          realtimeClient.getConnectionStatus() !== 'connected'
        )
          invalidate();
        else schedule();
      };
      const fallback = setInterval(recover, 30_000);
      document.addEventListener('visibilitychange', recover);
      window.addEventListener('online', recover);
      onCleanup(() => {
        active = false;
        unsubscribe();
        stopExpiry();
        stopBusy();
        clearInterval(fallback);
        clearTimeout(expiry);
        clearTimeout(scheduled);
        document.removeEventListener('visibilitychange', recover);
        window.removeEventListener('online', recover);
      });
    },
    { immediate: true, flush: 'sync' },
  );
}
