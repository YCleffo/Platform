<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { formatMoney } from '@/shared/formatting/money';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import type { PlanPrice } from '@/shared/types';
import { billingPeriodLabel } from '../billing/billingPresentation';

defineProps<{ prices: readonly PlanPrice[]; featured?: boolean }>();
const { locale, t, te } = useI18n();

function period(price: PlanPrice): string {
  const label = billingPeriodLabel(price.billing_period, te, t);
  return price.billing_period === 'one_time' ? label : `/ ${label}`;
}
</script>

<template>
  <ul
    v-if="prices.length"
    class="plan-prices"
    :class="{ 'plan-prices--featured': featured }"
    :aria-label="$t('plans.prices')"
    role="list"
  >
    <li
      v-for="(price, index) in prices"
      :key="price.id"
      :class="{ 'plan-prices__primary': featured && index === 0 }"
    >
      <template v-if="featured && index === 0">
        <strong>{{ formatMoney(price.amount_minor, price.currency, locale) }}</strong>
        <span>{{ period(price) }}</span>
      </template>
      <AppBadge
        v-else
        variant="neutral"
      >
        {{ formatMoney(price.amount_minor, price.currency, locale) }} {{ period(price) }}
      </AppBadge>
    </li>
  </ul>
</template>

<style scoped>
.plan-prices {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: var(--space-6);
  min-width: 0;
}
.plan-prices > li {
  min-width: 0;
}
.plan-prices--featured {
  gap: var(--space-8);
}
.plan-prices__primary {
  display: flex;
  flex: 1 0 100%;
  flex-wrap: wrap;
  align-items: baseline;
  gap: var(--space-2) var(--space-8);
  color: var(--text-2);
}
.plan-prices__primary strong {
  color: var(--text-1);
  font-size: var(--type-h1-size);
  font-weight: var(--type-h1-weight);
  line-height: var(--type-h1-line);
  letter-spacing: var(--type-h1-tracking);
  font-variant-numeric: tabular-nums;
  overflow-wrap: anywhere;
}
</style>
