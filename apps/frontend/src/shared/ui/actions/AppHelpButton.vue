<script setup lang="ts">
import AppIconButton from './AppIconButton.vue';
import { CircleHelp } from '@/shared/ui/icons';
import { vTooltip } from '@/shared/ui/overlays/tooltip';

defineProps<{ text: string; context?: string }>();
</script>

<template>
  <span
    v-tooltip.press="text"
    class="app-help-button"
  >
    <AppIconButton
      :label="context ? $t('common.helpFor', { context }) : $t('common.help')"
      size="xs"
      :tooltip="false"
    >
      <CircleHelp size="var(--icon-s)" />
    </AppIconButton>
  </span>
</template>

<style scoped>
.app-help-button {
  display: inline-flex;
  vertical-align: middle;
}
</style>
