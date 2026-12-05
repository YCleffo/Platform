<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import { useEducationI18n } from './i18n';
import { useEducationError } from './resources';
withDefaults(
  defineProps<{
    loading?: boolean;
    error?: unknown;
    empty?: string;
    variant?: 'card' | 'list' | 'table';
  }>(),
  { loading: false, error: undefined, empty: undefined, variant: 'card' },
);
defineEmits<{ retry: [] }>();
const { t } = useEducationI18n();
const issue = useEducationError();
</script>
<template>
  <div
    v-if="loading"
    class="education-state"
    role="status"
    :aria-label="t('education.loading')"
  >
    <AppSkeleton :variant="variant" />
  </div>
  <AppErrorState
    v-else-if="error"
    class="education-state"
    :message="issue(error)"
  >
    <AppButton
      type="button"
      @click="$emit('retry')"
      variant="soft"
    >
      {{ t('education.retry') }}
    </AppButton>
  </AppErrorState>
  <AppEmptyState
    v-else-if="empty"
    class="education-state"
    :title="empty"
  />
</template>
