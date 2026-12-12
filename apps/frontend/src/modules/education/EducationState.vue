<script setup lang="ts">
import { computed } from 'vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { educationPageErrorKind, useEducationError } from './resources';
const props = withDefaults(
  defineProps<{
    loading?: boolean;
    error?: unknown;
    empty?: string;
    compact?: boolean;
    variant?: 'card' | 'list' | 'table';
    onRetry?: () => void;
  }>(),
  { loading: false, error: undefined, empty: undefined, variant: 'card' },
);
const issue = useEducationError();
const kind = computed(() => educationPageErrorKind(props.error));
</script>
<template>
  <AppContentState
    state-class="education-state"
    :loading="loading"
    :loading-variant="variant"
    :error-kind="kind"
    :error="error ? issue(error) : undefined"
    :retry="Boolean(props.onRetry)"
    :empty="empty"
    :compact="compact"
    @retry="props.onRetry?.()"
  />
</template>

<style scoped>
.education-state {
  margin: var(--space-12) 0;
}
</style>
