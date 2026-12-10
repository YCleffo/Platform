<script setup lang="ts">
import AppIconButton from '../actions/AppIconButton.vue';
import { ChevronLeft, ChevronRight } from '@/shared/ui/icons';

defineProps<{ expanded: boolean; controls?: string }>();
const emit = defineEmits<{ toggle: [] }>();
</script>

<template>
  <AppIconButton
    variant="secondary"
    size="s"
    :label="expanded ? $t('admin.collapseSidebar') : $t('admin.expandSidebar')"
    :aria-expanded="expanded"
    :aria-controls="controls"
    @click="emit('toggle')"
  >
    <ChevronLeft
      v-if="expanded"
      :size="18"
      aria-hidden="true"
    />
    <ChevronRight
      v-else
      :size="18"
      aria-hidden="true"
    />
  </AppIconButton>
</template>
