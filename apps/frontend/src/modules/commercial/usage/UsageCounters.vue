<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { UsageCounter } from '@/shared/types';
import AppCapacityMeter from '@/shared/ui/data/AppCapacityMeter.vue';
import { formatNumber } from '@/shared/formatting/number';
import { planFeatureLabel } from '../catalog/features';

defineProps<{ counters: readonly [string, UsageCounter][] }>();
const { t, locale } = useI18n();
</script>

<template>
  <div class="usage-counters">
    <AppCapacityMeter
      v-for="[code, counter] in counters"
      :key="code"
      :label="planFeatureLabel(code)"
      :value="counter.used"
      :max="counter.limit"
      :value-text="`${formatNumber(counter.used, locale)} / ${formatNumber(counter.limit, locale)}`"
      :warning="counter.exhausted"
      :description="t('usage.remaining', { count: counter.remaining })"
    >
      <p
        v-if="counter.exhausted"
        class="app-secondary-text"
      >
        {{ t('usage.exhausted') }}
      </p>
    </AppCapacityMeter>
  </div>
</template>

<style scoped>
.usage-counters {
  display: grid;
  gap: var(--space-16);
  min-inline-size: 0;
}
</style>
