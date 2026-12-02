<script setup lang="ts">
import { watch } from 'vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useOperationsCenter } from './useOperationsCenter';
import CommandPalette from './CommandPalette.vue';
import OperationsCenterDrawer from './OperationsCenterDrawer.vue';
import UndoToastHost from './UndoToastHost.vue';

const adminAuth = useAdminAuthStore();
const operations = useOperationsCenter();

watch(
  [() => adminAuth.isAuthenticated, coreAdminSessionEpoch],
  async ([authed], _previous, onCleanup) => {
    if (authed) {
      const unsubscribe = operations.initRealtime();
      let active = true;
      onCleanup(() => {
        active = false;
        unsubscribe();
      });
      const orgId = await operations.ensureOrganization();
      if (!active) return;
      if (orgId && coreAdminSession.accessToken()) {
        void realtimeClient.connect(orgId).catch(() => undefined);
      }
      void operations.syncOperations().catch(() => undefined);
    } else {
      operations.reset();
    }
  },
  { immediate: true },
);
</script>

<template>
  <CommandPalette />
  <OperationsCenterDrawer />
  <UndoToastHost />
</template>
