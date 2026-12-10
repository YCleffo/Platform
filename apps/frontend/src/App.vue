<script setup lang="ts">
import AppToast from '@/shared/ui/feedback/AppToast.vue';
import WorkspaceShellOverlays from '@/modules/workspace/WorkspaceShellOverlays.vue';
import UndoToastHost from '@/modules/workspace/UndoToastHost.vue';
</script>

<template>
  <RouterView />
  <WorkspaceShellOverlays />
  <AppToast>
    <UndoToastHost />
  </AppToast>
</template>
