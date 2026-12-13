<script setup lang="ts">
import { computed } from 'vue';
import { formatPercent } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import AppBadge, { type AppBadgeVariant } from '@/shared/ui/feedback/AppBadge.vue';
import type { ActivityAttempt } from '../activityApi';
import { actT } from '../activityI18n';

const props = defineProps<{
  attempt: Pick<ActivityAttempt, 'state' | 'passed' | 'percentage'>;
  showScore?: boolean;
  pendingPublication?: boolean;
}>();

const badge = computed<{ label: string; variant: AppBadgeVariant }>(() => {
  const { state, passed, percentage } = props.attempt;
  if (state === 'PENDING_REVIEW') return { label: actT('manualReviewBadge'), variant: 'warning' };
  if (props.pendingPublication) return { label: actT('unpublishedBadge'), variant: 'neutral' };
  const score = props.showScore && percentage != null;
  if (!score && passed == null) return { label: actT('resultNotAvailable'), variant: 'neutral' };
  return {
    label: score
      ? formatPercent(Number(percentage), i18n.global.locale.value)
      : actT(passed ? 'passedBadge' : 'failedBadge'),
    variant: passed == null ? 'neutral' : passed ? 'success' : 'danger',
  };
});
</script>

<template>
  <AppBadge :variant="badge.variant">{{ badge.label }}</AppBadge>
</template>
