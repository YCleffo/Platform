<script setup lang="ts">
import AppIconButton from '../actions/AppIconButton.vue';
import { ChevronLeft } from '@/shared/ui/icons';

defineProps<{ expanded: boolean; controls?: string }>();
const emit = defineEmits<{ toggle: [] }>();
</script>

<template>
  <AppIconButton
    class="app-sidebar-toggle"
    variant="ghost"
    size="m"
    :label="expanded ? $t('admin.collapseSidebar') : $t('admin.expandSidebar')"
    :aria-expanded="expanded"
    :aria-controls="controls"
    @click="emit('toggle')"
  >
    <ChevronLeft
      class="app-sidebar-toggle__arrow"
      size="var(--icon-m)"
      aria-hidden="true"
    />
  </AppIconButton>
</template>

<style scoped>
.app-sidebar-toggle__arrow {
  rotate: 0deg;
  transition:
    var(--theme-transition),
    rotate var(--motion-control-duration) var(--motion-ease),
    scale var(--motion-fast-duration) var(--motion-ease);
}
.app-sidebar-toggle[aria-expanded='false'] .app-sidebar-toggle__arrow {
  rotate: -180deg;
}
.app-sidebar-toggle:active .app-sidebar-toggle__arrow {
  scale: 0.92;
}
</style>
