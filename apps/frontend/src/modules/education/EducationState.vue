<script setup lang="ts">
import { computed } from 'vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState, { isTerminalPageError } from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import { useEducationI18n } from './i18n';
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
const { t } = useEducationI18n();
const issue = useEducationError();
const kind = computed(() => educationPageErrorKind(props.error));
</script>
<template>
  <div
    v-if="loading && !isTerminalPageError(kind)"
    class="education-state"
    role="status"
    :aria-label="t('education.loading')"
  >
    <AppSkeleton :variant="variant" />
  </div>
  <AppErrorState
    v-else-if="error"
    class="education-state"
    :kind="kind"
    :message="issue(error)"
    :retry="Boolean(props.onRetry)"
    @retry="props.onRetry?.()"
  />
  <AppEmptyState
    v-else-if="empty"
    class="education-state"
    :title="empty"
    :compact="compact"
  />
</template>
