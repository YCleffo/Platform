<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { planFeatureValue, type PlanFeatureEntry } from './features';

defineProps<{ entry: PlanFeatureEntry | null | undefined }>();
</script>

<template>
  <AppBadge
    v-if="entry?.kind === 'included'"
    size="s"
    variant="primary"
  >
    {{ $t('plans.included') }}
  </AppBadge>
  <span
    v-else-if="entry"
    class="plan-feature-value"
  >
    {{ planFeatureValue(entry.code, entry.value) }}
  </span>
  <span v-else>{{ $t('plans.notIncluded') }}</span>
</template>

<style scoped>
.plan-feature-value {
  overflow-wrap: anywhere;
  color: var(--text-1);
  font-weight: var(--type-body-medium-emphasis-weight);
  font-variant-numeric: tabular-nums;
}
</style>
