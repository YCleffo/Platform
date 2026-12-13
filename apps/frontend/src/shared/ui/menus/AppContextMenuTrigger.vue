<script setup lang="ts">
import { MoreHorizontal } from '@/shared/ui/icons';
import AppIconButton from '../actions/AppIconButton.vue';

defineProps<{
  label: string;
  size?: 'xs' | 's' | 'm' | 'l';
  variant?: 'ghost' | 'secondary' | 'soft';
}>();
</script>

<template>
  <AppIconButton
    :label="label"
    :size="size"
    :variant="variant"
  >
    <MoreHorizontal
      size="var(--icon-control)"
      aria-hidden="true"
    />
  </AppIconButton>
</template>
