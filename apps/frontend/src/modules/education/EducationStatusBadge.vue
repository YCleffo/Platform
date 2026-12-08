<script setup lang="ts">
import { computed } from 'vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant, type EducationBadgeVariant } from './status';

interface Props {
  status?: string | null;
  variant?: EducationBadgeVariant;
  size?: 's' | 'm';
}

const props = withDefaults(defineProps<Props>(), {
  status: undefined,
  variant: undefined,
  size: 's',
});

const resolvedVariant = computed(() => props.variant ?? educationStatusVariant(props.status));
</script>

<template>
  <AppBadge
    class="edu-status"
    :variant="resolvedVariant"
    :size="size"
  >
    <slot />
  </AppBadge>
</template>
