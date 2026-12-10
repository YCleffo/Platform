<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import type { PlanFeatureEntry } from './features';

defineProps<{ entry: PlanFeatureEntry | null | undefined }>();
const { n, t, te } = useI18n();

function text({ code, value }: PlanFeatureEntry): string {
  if (typeof value === 'number') return n(value);
  const key = `planFeatures.${code}Values.${value}`;
  return te(key) ? t(key) : value;
}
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
    {{ text(entry) }}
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
