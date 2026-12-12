<script setup lang="ts">
import { computed } from 'vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { usePrivacyRequestLabel } from './usePrivacyRequestLabel';

const props = defineProps<{ status: string }>();
const label = usePrivacyRequestLabel();
const variant = computed(() => {
  if (props.status === 'completed') return 'success';
  if (props.status === 'rejected') return 'danger';
  return 'neutral';
});
</script>

<template>
  <AppBadge :variant="variant">{{ label('status', status) }}</AppBadge>
</template>
