<script setup lang="ts">
import { watch } from 'vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { mediaController } from '@/shared/media/mediaController';
import GlobalMediaHost from '@/shared/media/GlobalMediaHost.vue';
import GlobalMiniPlayer from '@/shared/media/GlobalMiniPlayer.vue';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useOperationsCenter } from './useOperationsCenter';
import CommandPalette from './CommandPalette.vue';
import OperationsCenterDrawer from './OperationsCenterDrawer.vue';
import UndoToastHost from './UndoToastHost.vue';

const adminAuth = useAdminAuthStore();
const operations = useOperationsCenter();

watch(
  [() => adminAuth.isAuthenticated, coreAdminSessionEpoch],
  async ([authed], [prevAuthed, prevEpoch], onCleanup) => {
    if (prevAuthed && (!authed || coreAdminSessionEpoch.value !== prevEpoch)) {
      mediaController.reset();
    }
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
      mediaController.reset();
      operations.reset();
    }
  },
  { immediate: true },
);

watch(
  () => operations.organizationId,
  (nextOrg, prevOrg) => {
    if (prevOrg && nextOrg !== prevOrg) {
      mediaController.reset();
    }
  },
);
</script>

<template>
  <CommandPalette />
  <OperationsCenterDrawer />
  <UndoToastHost />
  <GlobalMediaHost />
  <GlobalMiniPlayer />
</template>
